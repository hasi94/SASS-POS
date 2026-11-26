<?php

use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Contracts\Access\EmployeeIdentities;
use Flexipos\Hr\Departments\DepartmentRows;
use Flexipos\Hr\Departments\DepartmentRules;
use Flexipos\Hr\Departments\NameKey;
use Flexipos\Hr\Designations\DesignationRows;
use Flexipos\Hr\Documents\DocumentRows;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Profiles\ProfileRows;
use Flexipos\Hr\Profiles\ReportsToChain;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Testing\Engine\EngineConnection;
use Flexipos\Testing\Engine\EngineDatabase;
use Flexipos\Testing\Engine\EngineOnHold;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| T-038 step 26 - the four HR tables and their concurrency guards, against a
| real MySQL/MariaDB connection. EVERY [ENGINE] CLAUSE BELOW IS NOT VERIFIED
| while ENGINE_HOLD is set and gate G-1 is unmet: only the first case runs,
| and it proves the hold. The code to verify the rest is written and ready,
| in the shape CustomersSchemaEngineTest and PricingSchemaEngineTest already
| carry.
|
| REVIEW W-4, NOT VERIFIED UNDER THE HOLD: where the locking read finds zero
| existing rows (the first document of an employee, a reports-to walk whose
| profiles do not exist yet) it takes only gap locks, and a gap lock does not
| stop a second transaction taking the same gap. The document limit (AC-80)
| and the reports-to race (AC-45) are then settled by InnoDB's deadlock
| detection plus the one transaction retry, not by the lock alone. The two
| cases below assert the outcome (one succeeds, one is refused or retried),
| which is what must be true either way; neither has been run against an
| engine.
|
| The database is created and dropped by EXACT name, through EngineDatabase,
| in the same run: never a sweep, never a LIKE (the shared engine holds other
| projects' databases). This file never connects to anything under the hold:
| every case but the first is skipped before its body runs.
|
| THE CONCURRENCY CASES (AC-18, AC-29, AC-33, AC-45, AC-57, AC-80, AC-85)
| all have one shape, because PHP has no second thread to race on: session B
| opens a transaction and does the first half of its work (inserts, or
| updates, WITHOUT committing), then session A runs the SAME gateway method
| the real handler runs, under a one-second lock wait. It must wait on B's
| locks and time out (that is the "two simultaneous operations cannot both
| pass" claim: the second one is held until the first decides). After B
| commits, A's retry sees B's committed row and the application refuses for
| the reason the criterion names. A gateway method is called, not a copy of
| its SQL, so these cases follow the code when it changes.
*/

function hrSchemaEngineTenantName(): string
{
    return 'flexipos_t8test_t038_tenant';
}

/**
 * Migrate the fixture tenant, point the tenant connection name at it (so the
 * HR gateways and the access seed helpers use it), and return its connection
 * name.
 */
function hrSchemaEngineMigrate(): string
{
    $tenantName = hrSchemaEngineTenantName();
    $connectionName = EngineConnection::connectionName($tenantName);
    EngineConnection::connection($tenantName);

    expect(Artisan::call('migrate', [
        '--database' => $connectionName,
        '--path' => (string) config('schema.tenant_migration_path'),
        '--force' => true,
    ]))->toBe(0);

    Config::set('tenancy.connection', $connectionName);

    return $connectionName;
}

/**
 * A second, independent session onto the same database, with its own
 * connection name; purge it at the end of the case.
 */
function hrSchemaEngineSecondConnection(): Connection
{
    $name = 'flexipos_t8test_t038_tenant_session_b';

    Config::set('database.connections.'.$name, EngineConnection::stanza(hrSchemaEngineTenantName()));
    DB::purge($name);

    return DB::connection($name);
}

function hrSchemaEngineGateway(): TenantConnection
{
    return new TenantConnection(app('db'), app('config'));
}

/**
 * @return array<string, mixed>
 */
function hrSchemaEngineDepartmentRow(string $code, string $name, ?string $parentId = null): array
{
    return [
        'id' => Str::upper(Str::ulid()),
        'code' => $code,
        'name' => $name,
        'parent_id' => $parentId,
        'manager_employee_id' => null,
        'branch_id' => null,
        'is_active' => true,
        'created_at' => now()->format('Y-m-d H:i:s.v'),
        'updated_at' => now()->format('Y-m-d H:i:s.v'),
        'deleted_at' => null,
    ];
}

/**
 * @return array<string, mixed>
 */
function hrSchemaEngineProfileRow(string $employeeId, string $branchId, ?string $reportsTo = null): array
{
    return [
        'employee_id' => $employeeId,
        'branch_id' => $branchId,
        'reports_to_employee_id' => $reportsTo,
        'employment_type' => 'permanent',
        'joining_date' => '2024-01-01',
        'created_at' => now()->format('Y-m-d H:i:s.v'),
        'updated_at' => now()->format('Y-m-d H:i:s.v'),
    ];
}

/**
 * @return array<string, mixed>
 */
function hrSchemaEngineDocumentRow(string $employeeId): array
{
    return [
        'id' => Str::upper(Str::ulid()),
        'employee_id' => $employeeId,
        'type' => 'contract',
        'title' => 'Engine document',
        'file_path' => 'engine/hr/employee-documents/'.Str::upper(Str::ulid()),
        'original_name' => 'engine.pdf',
        'mime' => 'application/pdf',
        'size_bytes' => 10,
        'checksum' => str_repeat('a', 64),
        'is_confidential' => false,
        'created_at' => now()->format('Y-m-d H:i:s.v'),
        'updated_at' => now()->format('Y-m-d H:i:s.v'),
    ];
}

it('refuses to reach the engine at all while the hold is set', function () {
    expect(fn () => EngineConnection::connection(hrSchemaEngineTenantName()))->toThrow(EngineOnHold::class);
})->skip(fn (): bool => ! EngineConnection::onHold(), 'the ENGINE_HOLD suspension has been cleared');

it('[ENGINE] AC-1: the live listing holds the four HR tables and nothing of the master', function () {
    $db = EngineDatabase::engine();
    $db->recreate(hrSchemaEngineTenantName());

    try {
        $connection = hrSchemaEngineMigrate();
        $tables = Schema::connection($connection)->getTableListing();
        $short = array_map(static fn (string $table): string => str_contains($table, '.') ? substr($table, (int) strrpos($table, '.') + 1) : $table, $tables);

        foreach (['departments', 'designations', 'employee_profiles', 'employee_documents'] as $table) {
            expect($short)->toContain($table);
        }

        expect($short)->not->toContain('tenants')
            ->and($short)->not->toContain('users');
    } finally {
        $db->drop(hrSchemaEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-4: the information_schema types and collations of the four tables', function () {
    $db = EngineDatabase::engine();
    $tenantName = hrSchemaEngineTenantName();
    $db->recreate($tenantName);

    try {
        $connection = hrSchemaEngineMigrate();

        /** @var array<int, object{table_name: string, column_name: string, column_type: string, collation_name: ?string}> $columns */
        $columns = DB::connection($connection)->select(
            'select table_name as table_name, column_name as column_name, column_type as column_type, collation_name as collation_name
             from information_schema.columns
             where table_schema = ? and table_name in (?, ?, ?, ?)',
            [$tenantName, 'departments', 'designations', 'employee_profiles', 'employee_documents'],
        );

        $seen = [];

        foreach ($columns as $column) {
            $seen[$column->table_name.'.'.$column->column_name] = [strtolower($column->column_type), $column->collation_name === null ? null : strtolower($column->collation_name)];
        }

        // Identifier columns: CHAR(26), ascii_bin, through the one helper.
        foreach (['departments.id', 'departments.parent_id', 'departments.manager_employee_id', 'designations.id', 'designations.department_id', 'employee_profiles.employee_id', 'employee_profiles.reports_to_employee_id', 'employee_documents.id', 'employee_documents.employee_id'] as $key) {
            expect($seen[$key] ?? null)->toBe(['char(26)', 'ascii_bin'], $key);
        }

        $expected = [
            'departments.code' => 'varchar(20)',
            'departments.created_at' => 'datetime(3)',
            'designations.level' => 'tinyint(3) unsigned',
            'employee_profiles.joining_date' => 'date',
            'employee_profiles.notes' => 'text',
            'employee_documents.size_bytes' => 'bigint(20) unsigned',
            'employee_documents.checksum' => 'char(64)',
            'employee_documents.updated_at' => 'datetime(3)',
        ];

        foreach ($expected as $key => $type) {
            // MySQL 8.4 drops the display width of integers; MariaDB keeps it.
            expect(preg_replace('/\((?:3|20)\)/', '', $seen[$key][0] ?? 'absent'))->toBe(preg_replace('/\((?:3|20)\)/', '', $type), $key);
        }

        // JSON is a JSON column on MySQL and a checked LONGTEXT on MariaDB.
        expect($seen['employee_profiles.address'][0] ?? null)->toBeIn(['json', 'longtext'])
            ->and($seen['employee_profiles.emergency_contact'][0] ?? null)->toBeIn(['json', 'longtext']);

        // No native enum anywhere in the four tables.
        foreach ($seen as $key => [$type]) {
            expect($type)->not->toStartWith('enum(', $key);
        }
    } finally {
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-6: the engine and the SQLite stand-in agree on the four tables\' columns, nullability and foreign keys', function () {
    $db = EngineDatabase::engine();
    $db->recreate(hrSchemaEngineTenantName());

    try {
        $engine = hrSchemaEngineMigrate();

        Config::set('database.connections.hr_standin', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]);
        DB::purge('hr_standin');

        expect(Artisan::call('migrate', ['--database' => 'hr_standin', '--path' => (string) config('schema.tenant_migration_path'), '--force' => true]))->toBe(0);

        foreach (['departments', 'designations', 'employee_profiles', 'employee_documents'] as $table) {
            $shape = static function (string $name) use ($table): array {
                $columns = [];

                foreach (Schema::connection($name)->getColumns($table) as $column) {
                    $columns[(string) $column['name']] = (bool) $column['nullable'];
                }

                ksort($columns);

                $keys = [];

                foreach (Schema::connection($name)->getForeignKeys($table) as $key) {
                    $keys[] = implode(',', $key['columns']).'->'.$key['foreign_table'].'('.implode(',', $key['foreign_columns']).')';
                }

                sort($keys);

                return [$columns, $keys];
            };

            expect($shape($engine))->toBe($shape('hr_standin'), $table);
        }
    } finally {
        DB::purge('hr_standin');
        $db->drop(hrSchemaEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-7: a code differing by case or trailing space collides, and a soft-deleted code still blocks', function () {
    $db = EngineDatabase::engine();
    $db->recreate(hrSchemaEngineTenantName());

    try {
        $connection = DB::connection(hrSchemaEngineMigrate());

        $connection->table('departments')->insert(hrSchemaEngineDepartmentRow('ENG-A', 'First'));

        foreach (['eng-a', 'ENG-A '] as $variant) {
            expect(fn () => $connection->table('departments')->insert(hrSchemaEngineDepartmentRow($variant, 'Second')))
                ->toThrow(UniqueConstraintViolationException::class);
        }

        // A different code is accepted (the control), and a soft-deleted row still holds its code.
        $connection->table('departments')->insert(hrSchemaEngineDepartmentRow('ENG-B', 'Other'));
        $connection->table('departments')->where('code', 'ENG-B')->update(['deleted_at' => now()->format('Y-m-d H:i:s.v')]);

        expect(fn () => $connection->table('departments')->insert(hrSchemaEngineDepartmentRow('ENG-B', 'Reused')))
            ->toThrow(UniqueConstraintViolationException::class);

        // The same rule on designations.
        $designation = static fn (string $code): array => ['id' => Str::upper(Str::ulid()), 'code' => $code, 'name' => 'D '.$code, 'level' => 1, 'is_active' => true, 'created_at' => now()->format('Y-m-d H:i:s.v'), 'updated_at' => now()->format('Y-m-d H:i:s.v')];

        $connection->table('designations')->insert($designation('ENG-G'));

        expect(fn () => $connection->table('designations')->insert($designation('eng-g')))->toThrow(UniqueConstraintViolationException::class);
    } finally {
        $db->drop(hrSchemaEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-18, AC-33: a second same-name create waits on the first, then is refused name_in_use', function () {
    $db = EngineDatabase::engine();
    $db->recreate(hrSchemaEngineTenantName());

    try {
        $connectionName = hrSchemaEngineMigrate();
        $a = DB::connection($connectionName);
        $b = hrSchemaEngineSecondConnection();

        try {
            $a->statement('set session innodb_lock_wait_timeout = 1');

            $departments = new DepartmentRows(hrSchemaEngineGateway());
            $designations = new DesignationRows(hrSchemaEngineGateway());

            // B has created "Same" at the top level and a designation "Same" in the no-department group, uncommitted.
            $b->beginTransaction();
            $b->table('departments')->insert(hrSchemaEngineDepartmentRow('SAME-1', 'Same'));
            $b->table('designations')->insert(['id' => Str::upper(Str::ulid()), 'code' => 'SAME-G', 'name' => 'Same', 'department_id' => null, 'level' => 1, 'is_active' => true, 'created_at' => now()->format('Y-m-d H:i:s.v'), 'updated_at' => now()->format('Y-m-d H:i:s.v')]);

            // A asks for the live sibling names, FOR UPDATE, as CreateDepartment and CreateDesignation do: it waits and times out.
            $a->beginTransaction();
            expect(fn () => $departments->siblingNamesForUpdate(null))->toThrow(QueryException::class);
            $a->rollBack();

            $a->beginTransaction();
            expect(fn () => $designations->groupNamesForUpdate(null))->toThrow(QueryException::class);
            $a->rollBack();

            $b->commit();

            // After B commits, A's retry sees "Same" and the name rule refuses it.
            $a->beginTransaction();

            try {
                expect(fn () => NameKey::assertFree(' same ', $departments->siblingNamesForUpdate(null)))->toThrow(HrRefused::class);
                expect(fn () => NameKey::assertFree('SAME', $designations->groupNamesForUpdate(null)))->toThrow(HrRefused::class);
            } finally {
                $a->rollBack();
            }
        } finally {
            DB::purge('flexipos_t8test_t038_tenant_session_b');
        }
    } finally {
        $db->drop(hrSchemaEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-29: two re-parents that would form a cycle cannot both pass the whole-table lock', function () {
    $db = EngineDatabase::engine();
    $db->recreate(hrSchemaEngineTenantName());

    try {
        $connectionName = hrSchemaEngineMigrate();
        $a = DB::connection($connectionName);
        $b = hrSchemaEngineSecondConnection();

        try {
            $a->statement('set session innodb_lock_wait_timeout = 1');

            $x = hrSchemaEngineDepartmentRow('CYC-X', 'X');
            $y = hrSchemaEngineDepartmentRow('CYC-Y', 'Y');

            $a->table('departments')->insert($x);
            $a->table('departments')->insert($y);

            $rows = new DepartmentRows(hrSchemaEngineGateway());

            // B moves X under Y: the whole-table lock first, then the update, uncommitted.
            $b->beginTransaction();
            $b->table('departments')->orderBy('id')->lockForUpdate()->get();
            $b->table('departments')->where('id', $x['id'])->update(['parent_id' => $y['id']]);

            // A moves Y under X: MoveDepartment starts with allForUpdate(), which waits on B and times out.
            $a->beginTransaction();
            expect(fn () => $rows->allForUpdate())->toThrow(QueryException::class);
            $a->rollBack();

            $b->commit();

            // After B commits, A's retry reads X under Y, and the parent rule refuses the loop.
            $a->beginTransaction();

            try {
                $live = [];

                foreach ($rows->allForUpdate() as $row) {
                    $live[(string) $row->id] = ['parent_id' => $row->parent_id === null ? null : (string) $row->parent_id, 'is_active' => (bool) $row->is_active];
                }

                try {
                    DepartmentRules::checkParent((string) $y['id'], (string) $x['id'], $live);

                    $reason = null;
                } catch (HrRefused $refused) {
                    $reason = $refused->reason;
                }

                expect($reason)->toBe(HrRefusal::Cycle);
            } finally {
                $a->rollBack();
            }
        } finally {
            DB::purge('flexipos_t8test_t038_tenant_session_b');
        }
    } finally {
        $db->drop(hrSchemaEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-45: two reports-to changes that would close a loop cannot both pass the chain lock (D-48)', function () {
    // W-4: with no existing profiles on the chain the lock is a gap lock only; the
    // loop is stopped by deadlock detection plus the transaction retry. NOT VERIFIED.
    $db = EngineDatabase::engine();
    $db->recreate(hrSchemaEngineTenantName());

    try {
        $connectionName = hrSchemaEngineMigrate();
        $a = DB::connection($connectionName);
        $b = hrSchemaEngineSecondConnection();

        try {
            $a->statement('set session innodb_lock_wait_timeout = 1');

            $branch = AccessSeed::branch();
            $e1 = AccessSeed::employee('eng-e1');
            $e2 = AccessSeed::employee('eng-e2');

            $a->table('employee_profiles')->insert(hrSchemaEngineProfileRow($e1, $branch));
            $a->table('employee_profiles')->insert(hrSchemaEngineProfileRow($e2, $branch));

            $chain = new ReportsToChain(hrSchemaEngineGateway(), app(EmployeeIdentities::class));

            // B makes e1 report to e2, uncommitted.
            $b->beginTransaction();
            $b->table('employee_profiles')->where('employee_id', $e1)->update(['reports_to_employee_id' => $e2]);

            // A makes e2 report to e1: the walk starts at e1's profile row, which B holds, so A waits and times out.
            $a->beginTransaction();
            expect(fn () => $chain->assertAcceptable($e2, $e1))->toThrow(QueryException::class);
            $a->rollBack();

            $b->commit();

            // After B commits, the same walk finds e1 reporting to e2 and refuses the loop.
            $a->beginTransaction();

            try {
                try {
                    $chain->assertAcceptable($e2, $e1);

                    $reason = null;
                } catch (HrRefused $refused) {
                    $reason = $refused->reason;
                }

                expect($reason)->toBe(HrRefusal::Cycle);
            } finally {
                $a->rollBack();
            }
        } finally {
            DB::purge('flexipos_t8test_t038_tenant_session_b');
        }
    } finally {
        $db->drop(hrSchemaEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-57: two profile creates for one employee produce one row and one refusal', function () {
    $db = EngineDatabase::engine();
    $db->recreate(hrSchemaEngineTenantName());

    try {
        $connectionName = hrSchemaEngineMigrate();
        $a = DB::connection($connectionName);
        $b = hrSchemaEngineSecondConnection();

        try {
            $a->statement('set session innodb_lock_wait_timeout = 1');

            $branch = AccessSeed::branch();
            $employee = AccessSeed::employee('eng-prof');
            $profiles = new ProfileRows(hrSchemaEngineGateway());

            // B has created the profile, uncommitted.
            $b->beginTransaction();
            $b->table('employee_profiles')->insert(hrSchemaEngineProfileRow($employee, $branch));

            // A's create finds no row to pre-check under the lock, then its insert waits on B's primary key and times out.
            $a->beginTransaction();
            expect(fn () => $a->table('employee_profiles')->insert(hrSchemaEngineProfileRow($employee, $branch)))->toThrow(QueryException::class);
            $a->rollBack();

            $b->commit();

            // After the commit the pre-check sees the row (profile_exists), and a second insert would collide on the key.
            $a->beginTransaction();

            try {
                expect($profiles->forUpdate($employee))->not->toBeNull()
                    ->and(fn () => $a->table('employee_profiles')->insert(hrSchemaEngineProfileRow($employee, $branch)))->toThrow(UniqueConstraintViolationException::class);
            } finally {
                $a->rollBack();
            }

            expect($a->table('employee_profiles')->where('employee_id', $employee)->count())->toBe(1);
        } finally {
            DB::purge('flexipos_t8test_t038_tenant_session_b');
        }
    } finally {
        $db->drop(hrSchemaEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-80: two adds at the 99th document cannot both pass the locked count', function () {
    // W-4: at the 99th document there are rows to lock; with zero rows the read takes
    // only a gap lock and the limit is held by deadlock detection plus the retry. NOT VERIFIED.
    $db = EngineDatabase::engine();
    $db->recreate(hrSchemaEngineTenantName());

    try {
        $connectionName = hrSchemaEngineMigrate();
        $a = DB::connection($connectionName);
        $b = hrSchemaEngineSecondConnection();

        try {
            $a->statement('set session innodb_lock_wait_timeout = 1');

            $employee = AccessSeed::employee('eng-docs');

            for ($count = 0; $count < 99; $count++) {
                $a->table('employee_documents')->insert(hrSchemaEngineDocumentRow($employee));
            }

            $documents = new DocumentRows(hrSchemaEngineGateway());

            // B counts 99 over the locked rows and adds the 100th, uncommitted.
            $b->beginTransaction();
            $b->table('employee_documents')->where('employee_id', $employee)->whereNull('deleted_at')->orderBy('id')->lockForUpdate()->pluck('id');
            $b->table('employee_documents')->insert(hrSchemaEngineDocumentRow($employee));

            // A's locked count waits on B's rows and times out: it cannot read 99 and add past the limit.
            $a->beginTransaction();
            expect(fn () => $documents->liveCountForEmployeeForUpdate($employee))->toThrow(QueryException::class);
            $a->rollBack();

            $b->commit();

            // After the commit A counts 100, and the limit refuses the add.
            $a->beginTransaction();

            try {
                expect($documents->liveCountForEmployeeForUpdate($employee))->toBe(100);
            } finally {
                $a->rollBack();
            }
        } finally {
            DB::purge('flexipos_t8test_t038_tenant_session_b');
        }
    } finally {
        $db->drop(hrSchemaEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-85: a head assignment and the head\'s delete cannot both pass (D-48)', function () {
    $db = EngineDatabase::engine();
    $db->recreate(hrSchemaEngineTenantName());

    try {
        $connectionName = hrSchemaEngineMigrate();
        $a = DB::connection($connectionName);
        $b = hrSchemaEngineSecondConnection();

        try {
            $a->statement('set session innodb_lock_wait_timeout = 1');
            $b->statement('set session innodb_lock_wait_timeout = 1');

            $head = AccessSeed::employee('eng-head');
            $identities = app(EmployeeIdentities::class);

            // Direction one: B has soft-deleted the employee, uncommitted. A's holdLive (a shared lock) waits and times out;
            // after the commit it answers false, which is `reference_not_found` for the assignment.
            $b->beginTransaction();
            $b->table('employees')->where('id', $head)->update(['deleted_at' => now()->format('Y-m-d H:i:s.v')]);

            $a->beginTransaction();
            expect(fn () => $identities->holdLive($head))->toThrow(QueryException::class);
            $a->rollBack();

            $b->commit();

            $a->beginTransaction();

            try {
                expect($identities->holdLive($head))->toBeFalse();
            } finally {
                $a->rollBack();
            }

            // Direction two: with a live head, A holds the employee and has assigned the department, uncommitted;
            // B's soft delete waits on A's shared lock and times out, so the delete's guard cannot run past it.
            $other = AccessSeed::employee('eng-head-2');

            $a->beginTransaction();

            try {
                expect($identities->holdLive($other))->toBeTrue();

                $department = hrSchemaEngineDepartmentRow('HEAD-1', 'Headed');
                $department['manager_employee_id'] = $other;
                $a->table('departments')->insert($department);

                $b->beginTransaction();

                try {
                    expect(fn () => $b->table('employees')->where('id', $other)->update(['deleted_at' => now()->format('Y-m-d H:i:s.v')]))->toThrow(QueryException::class);
                } finally {
                    $b->rollBack();
                }
            } finally {
                $a->rollBack();
            }
        } finally {
            DB::purge('flexipos_t8test_t038_tenant_session_b');
        }
    } finally {
        $db->drop(hrSchemaEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');
