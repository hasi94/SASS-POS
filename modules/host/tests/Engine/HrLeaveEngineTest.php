<?php

use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Contracts\Access\EmployeeStandings;
use Flexipos\Hr\Attendance\Days\AttendanceForLeave;
use Flexipos\Hr\Leave\Balances\LeaveLedger;
use Flexipos\Hr\Leave\Days\LeaveForAttendance;
use Flexipos\Hr\Leave\Rows\BalanceRows;
use Flexipos\Hr\Leave\Rows\LedgerRows;
use Flexipos\Hr\Leave\Rows\RequestDayRows;
use Flexipos\Hr\Leave\Rows\RequestRows;
use Flexipos\Hr\Leave\Rows\TypeRows;
use Flexipos\Hr\Leave\Rules\Overlap;
use Flexipos\Hr\Leave\Rules\Posting;
use Flexipos\Hr\Leave\Support\LeaveDays;
use Flexipos\Hr\Leave\Support\LedgerKind;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Leave\Support\LeaveLedgerCheck;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Testing\Engine\EngineConnection;
use Flexipos\Testing\Engine\EngineDatabase;
use Flexipos\Testing\Engine\EngineOnHold;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| T-044 step 19 - the five leave tables and their concurrency guards, against
| a real MySQL/MariaDB connection. EVERY [ENGINE] CLAUSE BELOW IS NOT VERIFIED
| while ENGINE_HOLD is set and gate G-1 is unmet: only the first case runs, and
| it proves the hold. The code to verify the rest is written and ready, in the
| shape HrAttendanceEngineTest carries.
|
| NO LEAVE GUARD RELIES ON A GAP LOCK. "No overlapping request", "enough balance"
| and "no entitlement yet" are each a read over a range that may be empty, and an
| InnoDB locking read over an empty range takes only gap locks, which do not
| exclude a second transaction taking the same gap (T-038 review W-4). So the
| guard is the one row that always exists: every leave write that names an
| employee opens by locking that employee's `employees` row exclusively (and the
| actor's, in ascending id order), and every other read inside the transaction is
| made under it. The cases below therefore all have one shape: session B takes
| that row lock first, does the first half of its work WITHOUT committing, and
| session A runs the same first statement the real handler runs
| (`EmployeeStandings::lockStandingOf`): it must wait on B's lock and time out,
| which is the claim "two simultaneous writers of one employee's leave cannot both
| pass". After B commits, A's retry reads B's committed rows through the real
| gateways and the pure rules, and the application refuses for the reason the
| criterion names. A gateway method or a pure rule is called, not a copy of its
| SQL, so these cases follow the code when it changes.
|
| The generated `entitlement_marker` under its unique key is the second line of
| defence for "one entitlement per employee, type and year", and its behaviour on
| MySQL 8.4 and MariaDB 10.4 is exactly what AC-4 asks to be shown: NOT VERIFIED
| here.
|
| Deadlock behaviour (an approval racing a payroll lock of the same dates, a
| leave transaction against an access seat-count check) rests on the lock order
| argued in the plan's Ruling 4 (employees ascending, then the leave rows), on
| InnoDB's detection and on the one transaction retry. NOT VERIFIED either.
|
| The fix round after review (W-1, W-2) adds two cases of another shape, each
| written to run on two sessions without a lock wait: the overlap read, the
| ledger's triple read, the entitlement check and the balance row are PLAIN reads
| taken after the employee lock, so two employees adjacent in the index do not
| hold the same gap and block each other's first insert; and a decision reads the
| leave type (shared) before it locks the request, so a type writer, which locks
| the type and then counts the requests that name it, meets the decision at the
| type and never in a cycle. NOT VERIFIED while the hold stands.
|
| The database is created and dropped by EXACT name, through EngineDatabase, in
| the same run: never a sweep, never a LIKE (the shared engine holds other
| projects' databases). This file never connects to anything under the hold:
| every case but the first is skipped before its body runs.
*/

function hrLvEngineTenantName(): string
{
    return 'flexipos_t8test_t044_tenant';
}

/**
 * Migrate the fixture tenant, point the tenant connection name at it (so the
 * HR gateways, access's identity reads and the seed helpers use it), and return
 * its connection name.
 */
function hrLvEngineMigrate(): string
{
    $tenantName = hrLvEngineTenantName();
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
 * A second, independent session onto the same database, with its own connection name.
 */
function hrLvEngineSecondConnection(): Connection
{
    $name = 'flexipos_t8test_t044_tenant_session_b';

    Config::set('database.connections.'.$name, EngineConnection::stanza(hrLvEngineTenantName()));
    DB::purge($name);

    return DB::connection($name);
}

/**
 * Take the row lock every leave write takes first, on session B, and keep it.
 */
function hrLvEngineHoldEmployee(Connection $b, string $employeeId): void
{
    $b->beginTransaction();
    $b->table('employees')->where('id', $employeeId)->lockForUpdate()->first();
}

/**
 * What session A does first in every leave write: the real employee lock, under its own transaction.
 */
function hrLvEngineLockAsHandler(Connection $a, string $employeeId): void
{
    $a->beginTransaction();
    app(EmployeeStandings::class)->lockStandingOf($employeeId);
}

/**
 * The tenant connection the real gateways write through, bound to one named connection: a second session's gateways are the
 * real ones over its own connection, not a copy of their SQL.
 */
function hrLvEngineTenantOf(string $connectionName): TenantConnection
{
    return new TenantConnection(app(DatabaseManager::class), new ConfigRepository(['tenancy' => ['connection' => $connectionName]]));
}

/**
 * The tables leave adds.
 *
 * @return list<string>
 */
function hrLvEngineTables(): array
{
    return ['leave_types', 'leave_requests', 'leave_request_days', 'leave_ledger_entries', 'leave_balances'];
}

/**
 * A request row of an employee, ready to insert on any session.
 *
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function hrLvEngineRequest(string $employeeId, string $typeId, string $branchId, array $over = []): array
{
    return array_merge([
        'id' => Str::upper(Str::ulid()), 'employee_id' => $employeeId, 'leave_type_id' => $typeId, 'branch_id' => $branchId, 'period_year' => 2026,
        'from_date' => '2026-12-07', 'to_date' => '2026-12-08', 'days' => '2.0000', 'is_half_day' => false, 'half_day_period' => null, 'reason' => null,
        'status' => 'pending', 'requested_by' => $employeeId, 'decided_by' => null, 'decided_at' => null, 'decision_note' => null,
        'cancelled_by' => null, 'cancelled_at' => null, 'cancel_note' => null,
        'created_at' => '2026-11-10 09:00:00.000', 'updated_at' => '2026-11-10 09:00:00.000',
    ], $over);
}

it('refuses to reach the engine at all while the hold is set', function () {
    expect(fn () => EngineConnection::connection(hrLvEngineTenantName()))->toThrow(EngineOnHold::class);
})->skip(fn (): bool => ! EngineConnection::onHold(), 'the ENGINE_HOLD suspension has been cleared');

it('[ENGINE] AC-1: the live listing holds the five leave tables', function () {
    $db = EngineDatabase::engine();
    $db->recreate(hrLvEngineTenantName());

    try {
        $connection = hrLvEngineMigrate();
        $tables = Schema::connection($connection)->getTableListing();
        $short = array_map(static fn (string $table): string => str_contains($table, '.') ? substr($table, (int) strrpos($table, '.') + 1) : $table, $tables);

        foreach (hrLvEngineTables() as $table) {
            expect($short)->toContain($table);
        }
    } finally {
        $db->drop(hrLvEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-3: the information_schema types and collations of the leave tables, and the stored generated marker', function () {
    $db = EngineDatabase::engine();
    $tenantName = hrLvEngineTenantName();
    $db->recreate($tenantName);

    try {
        $connection = hrLvEngineMigrate();
        $placeholders = implode(', ', array_fill(0, count(hrLvEngineTables()), '?'));

        /** @var array<int, object{table_name: string, column_name: string, column_type: string, collation_name: ?string, generation_expression: ?string}> $columns */
        $columns = DB::connection($connection)->select(
            "select table_name as table_name, column_name as column_name, column_type as column_type, collation_name as collation_name, generation_expression as generation_expression
             from information_schema.columns
             where table_schema = ? and table_name in ({$placeholders})",
            [$tenantName, ...hrLvEngineTables()],
        );

        $seen = [];

        foreach ($columns as $column) {
            $seen[$column->table_name.'.'.$column->column_name] = [strtolower($column->column_type), $column->collation_name === null ? null : strtolower($column->collation_name), (string) $column->generation_expression];
        }

        // Identifier columns: CHAR(26), ascii_bin, through the one helper; the marker is one of them.
        foreach ([
            'leave_types.id', 'leave_requests.id', 'leave_requests.employee_id', 'leave_requests.requested_by', 'leave_requests.decided_by', 'leave_requests.cancelled_by',
            'leave_request_days.leave_request_id', 'leave_ledger_entries.id', 'leave_ledger_entries.request_id', 'leave_ledger_entries.created_by',
            'leave_ledger_entries.entitlement_marker', 'leave_balances.employee_id',
        ] as $key) {
            expect(array_slice($seen[$key] ?? [], 0, 2))->toBe(['char(26)', 'ascii_bin'], $key);
        }

        $expected = [
            'leave_requests.created_at' => 'datetime(3)',
            'leave_requests.decided_at' => 'datetime(3)',
            'leave_ledger_entries.created_at' => 'datetime(3)',
            'leave_requests.from_date' => 'date',
            'leave_requests.to_date' => 'date',
            'leave_request_days.leave_date' => 'date',
            'leave_requests.days' => 'decimal(18,4)',
            'leave_request_days.quantity' => 'decimal(18,4)',
            'leave_ledger_entries.days' => 'decimal(18,4)',
            'leave_balances.entitled' => 'decimal(18,4)',
            'leave_balances.available' => 'decimal(18,4)',
            'leave_types.annual_entitlement' => 'decimal(18,4)',
            'leave_requests.reason' => 'varchar(500)',
            'leave_ledger_entries.note' => 'varchar(500)',
            'leave_types.code' => 'varchar(20)',
        ];

        foreach ($expected as $key => $type) {
            expect($seen[$key][0] ?? 'absent')->toBe($type, $key);
        }

        // The marker is generated and stored; nothing else in the five tables is generated.
        expect($seen['leave_ledger_entries.entitlement_marker'][2] ?? '')->not->toBe('');

        foreach ($seen as $key => [$type, , $generated]) {
            expect($type)->not->toStartWith('enum(', $key);

            if ($key !== 'leave_ledger_entries.entitlement_marker') {
                expect($generated)->toBe('', $key);
            }
        }
    } finally {
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-4: the engine and the SQLite stand-in agree on the five tables\' columns, nullability, foreign keys and unique keys, the marker\'s included', function () {
    $db = EngineDatabase::engine();
    $db->recreate(hrLvEngineTenantName());

    try {
        $engine = hrLvEngineMigrate();

        Config::set('database.connections.hr_lv_standin', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]);
        DB::purge('hr_lv_standin');

        expect(Artisan::call('migrate', ['--database' => 'hr_lv_standin', '--path' => (string) config('schema.tenant_migration_path'), '--force' => true]))->toBe(0);

        foreach (hrLvEngineTables() as $table) {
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

                $unique = [];

                foreach (Schema::connection($name)->getIndexes($table) as $index) {
                    if ($index['unique'] && ! $index['primary']) {
                        $unique[] = implode(',', $index['columns']);
                    }
                }

                sort($unique);

                return [$columns, $keys, $unique];
            };

            expect($shape($engine))->toBe($shape('hr_lv_standin'), $table);
        }
    } finally {
        DB::purge('hr_lv_standin');
        $db->drop(hrLvEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-4: the generated marker refuses a second entitlement for the triple, and accepts another year and any number of adjustments', function () {
    $db = EngineDatabase::engine();
    $db->recreate(hrLvEngineTenantName());

    try {
        $connectionName = hrLvEngineMigrate();
        $a = DB::connection($connectionName);

        $employee = AccessSeed::employee('eng-marker');
        $type = LeaveSeed::type('ENG-MK');

        LeaveSeed::entry($employee, $type, 'entitlement', '10.0000');

        // The application check is bypassed: the key alone refuses the same triple again.
        expect(fn () => LeaveSeed::entry($employee, $type, 'entitlement', '5.0000'))->toThrow(UniqueConstraintViolationException::class);

        // Another year, and any number of adjustments for one triple (their marker is null), are accepted.
        LeaveSeed::entry($employee, $type, 'entitlement', '10.0000', ['period_year' => 2027]);
        LeaveSeed::entry($employee, $type, 'adjustment', '1.0000');
        LeaveSeed::entry($employee, $type, 'adjustment', '-1.0000');

        expect($a->table('leave_ledger_entries')->count())->toBe(4)
            ->and($a->table('leave_ledger_entries')->where('kind', 'entitlement')->value('entitlement_marker'))->toBe($employee)
            ->and($a->table('leave_ledger_entries')->where('kind', 'adjustment')->whereNotNull('entitlement_marker')->count())->toBe(0);
    } finally {
        $db->drop(hrLvEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-44: two requests that together exceed the balance cannot both pass the employee lock; the second is insufficient_balance', function () {
    $db = EngineDatabase::engine();
    $db->recreate(hrLvEngineTenantName());

    try {
        $connectionName = hrLvEngineMigrate();
        $a = DB::connection($connectionName);
        $b = hrLvEngineSecondConnection();

        try {
            $a->statement('set session innodb_lock_wait_timeout = 1');

            $employee = AccessSeed::employee('eng-balance');
            $branch = AccessSeed::branch();
            $type = LeaveSeed::type('ENG-BAL', ['counts_as' => 'calendar_day']);

            LeaveSeed::entry($employee, $type, 'entitlement', '5.0000');
            LeaveSeed::balance($employee, $type, ['entitled' => '5.0000', 'available' => '5.0000']);

            // B requests all five days, holding the employee row, uncommitted.
            $request = hrLvEngineRequest($employee, $type, $branch, ['from_date' => '2026-12-07', 'to_date' => '2026-12-11', 'days' => '5.0000']);

            hrLvEngineHoldEmployee($b, $employee);
            $b->table('leave_requests')->insert($request);
            $b->table('leave_ledger_entries')->insert([
                'id' => Str::upper(Str::ulid()), 'employee_id' => $employee, 'leave_type_id' => $type, 'period_year' => 2026, 'kind' => 'hold', 'days' => '-5.0000',
                'request_id' => $request['id'], 'note' => null, 'created_by' => $employee, 'created_at' => '2026-11-10 09:00:00.000',
            ]);

            // A starts the way RequestLeave does: the employee lock first. It waits and times out.
            expect(fn () => hrLvEngineLockAsHandler($a, $employee))->toThrow(QueryException::class);
            $a->rollBack();

            $b->commit();

            // After B commits, A's read of the ledger sees the hold, and a further day does not fit.
            hrLvEngineLockAsHandler($a, $employee);

            try {
                $available = app(LeaveLedger::class)->figures($employee, $type, 2026)->available;

                expect($available->toStored())->toBe('0.0000')
                    ->and($available->plus(LeaveDays::ofHalves(-2))->isNegative())->toBeTrue();
            } finally {
                $a->rollBack();
            }
        } finally {
            DB::purge('flexipos_t8test_t044_tenant_session_b');
        }
    } finally {
        $db->drop(hrLvEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-44: two overlapping requests cannot both pass the employee lock; the second is overlap', function () {
    $db = EngineDatabase::engine();
    $db->recreate(hrLvEngineTenantName());

    try {
        $connectionName = hrLvEngineMigrate();
        $a = DB::connection($connectionName);
        $b = hrLvEngineSecondConnection();

        try {
            $a->statement('set session innodb_lock_wait_timeout = 1');

            $employee = AccessSeed::employee('eng-overlap');
            $branch = AccessSeed::branch();
            $type = LeaveSeed::type('ENG-OV', ['requires_balance' => false]);

            hrLvEngineHoldEmployee($b, $employee);
            $b->table('leave_requests')->insert(hrLvEngineRequest($employee, $type, $branch));

            expect(fn () => hrLvEngineLockAsHandler($a, $employee))->toThrow(QueryException::class);
            $a->rollBack();

            $b->commit();

            hrLvEngineLockAsHandler($a, $employee);

            try {
                $active = app(RequestRows::class)->activeForEmployeeInRangeUnlocked($employee, '2026-12-08', '2026-12-09');
                $others = array_map(static fn (object $row): array => ['from' => substr((string) $row->from_date, 0, 10), 'to' => substr((string) $row->to_date, 0, 10), 'period' => null], $active);

                expect($active)->toHaveCount(1)
                    ->and(Overlap::collidesWithAny('2026-12-08', '2026-12-09', null, $others))->toBeTrue();
            } finally {
                $a->rollBack();
            }
        } finally {
            DB::purge('flexipos_t8test_t044_tenant_session_b');
        }
    } finally {
        $db->drop(hrLvEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-44: two sends of one request id leave one request, and the second is read back as a replay', function () {
    $db = EngineDatabase::engine();
    $db->recreate(hrLvEngineTenantName());

    try {
        $connectionName = hrLvEngineMigrate();
        $a = DB::connection($connectionName);
        $b = hrLvEngineSecondConnection();

        try {
            $a->statement('set session innodb_lock_wait_timeout = 1');

            $employee = AccessSeed::employee('eng-replay');
            $branch = AccessSeed::branch();
            $type = LeaveSeed::type('ENG-RP', ['requires_balance' => false]);
            $request = hrLvEngineRequest($employee, $type, $branch);

            hrLvEngineHoldEmployee($b, $employee);
            $b->table('leave_requests')->insert($request);

            expect(fn () => hrLvEngineLockAsHandler($a, $employee))->toThrow(QueryException::class);
            $a->rollBack();

            $b->commit();

            hrLvEngineLockAsHandler($a, $employee);

            try {
                // The replay re-check under the lock (a plain read) finds the committed request; and were it missed, the unique key refuses the insert.
                expect(app(RequestRows::class)->byIdUnlocked($request['id']))->not->toBeNull()
                    ->and(fn () => $a->table('leave_requests')->insert($request))->toThrow(UniqueConstraintViolationException::class);
            } finally {
                $a->rollBack();
            }

            expect($a->table('leave_requests')->count())->toBe(1);
        } finally {
            DB::purge('flexipos_t8test_t044_tenant_session_b');
        }
    } finally {
        $db->drop(hrLvEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-44: a grant racing a request on one triple leaves a balance row equal to its ledger', function () {
    $db = EngineDatabase::engine();
    $db->recreate(hrLvEngineTenantName());

    try {
        $connectionName = hrLvEngineMigrate();
        $a = DB::connection($connectionName);
        $b = hrLvEngineSecondConnection();

        try {
            $a->statement('set session innodb_lock_wait_timeout = 1');

            $employee = AccessSeed::employee('eng-grant');
            $actor = AccessSeed::employee('eng-grant-actor');
            $branch = AccessSeed::branch();
            $type = LeaveSeed::type('ENG-GR', ['counts_as' => 'calendar_day']);
            $request = hrLvEngineRequest($employee, $type, $branch, ['from_date' => '2026-12-07', 'to_date' => '2026-12-07', 'days' => '1.0000']);

            // B grants ten days, holding the employee row, uncommitted, and writes the balance row with its entry.
            hrLvEngineHoldEmployee($b, $employee);
            $b->table('leave_ledger_entries')->insert([
                'id' => Str::upper(Str::ulid()), 'employee_id' => $employee, 'leave_type_id' => $type, 'period_year' => 2026, 'kind' => 'entitlement', 'days' => '10.0000',
                'request_id' => null, 'note' => null, 'created_by' => $actor, 'created_at' => '2026-11-10 09:00:00.000',
            ]);
            $b->table('leave_balances')->insert([
                'id' => Str::upper(Str::ulid()), 'employee_id' => $employee, 'leave_type_id' => $type, 'period_year' => 2026, 'entitled' => '10.0000', 'adjusted' => '0.0000',
                'taken' => '0.0000', 'pending' => '0.0000', 'available' => '10.0000', 'created_at' => '2026-11-10 09:00:00.000', 'updated_at' => '2026-11-10 09:00:00.000',
            ]);

            // A's request waits for B and times out.
            expect(fn () => hrLvEngineLockAsHandler($a, $employee))->toThrow(QueryException::class);
            $a->rollBack();

            $b->commit();

            // After B commits, A requests through the real ledger writer; the stored row and the ledger then agree.
            $a->transaction(function () use ($employee, $actor, $type, $request, $a): void {
                app(EmployeeStandings::class)->lockStandingOf($employee);

                $a->table('leave_requests')->insert($request);

                app(LeaveLedger::class)->post($employee, $type, 2026, [new Posting(LedgerKind::Hold, LeaveDays::ofHalves(-2), $request['id'])], $actor, '2026-11-10 09:05:00.000');
            });

            $report = LeaveLedgerCheck::run($a);

            expect($report['triples'])->toHaveCount(1)
                ->and($report['mismatches'])->toBe([]);
        } finally {
            DB::purge('flexipos_t8test_t044_tenant_session_b');
        }
    } finally {
        $db->drop(hrLvEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-55: an approval racing a cancellation of one pending request has one winner, and the loser reads not_pending', function () {
    $db = EngineDatabase::engine();
    $db->recreate(hrLvEngineTenantName());

    try {
        $connectionName = hrLvEngineMigrate();
        $a = DB::connection($connectionName);
        $b = hrLvEngineSecondConnection();

        try {
            $a->statement('set session innodb_lock_wait_timeout = 1');

            $employee = AccessSeed::employee('eng-decide');
            $branch = AccessSeed::branch();
            $type = LeaveSeed::type('ENG-DC', ['requires_balance' => false]);
            $request = hrLvEngineRequest($employee, $type, $branch);

            $a->table('leave_requests')->insert($request);

            // B cancels, holding the employee row, uncommitted.
            hrLvEngineHoldEmployee($b, $employee);
            $b->table('leave_requests')->where('id', $request['id'])->update(['status' => 'cancelled']);

            // The approver's first statement is the same lock; it waits and times out.
            expect(fn () => hrLvEngineLockAsHandler($a, $employee))->toThrow(QueryException::class);
            $a->rollBack();

            $b->commit();

            hrLvEngineLockAsHandler($a, $employee);

            try {
                // The re-read under the lock is the decision's `not_pending`.
                expect((string) app(RequestRows::class)->byIdForUpdate($request['id'])?->status)->toBe('cancelled');
            } finally {
                $a->rollBack();
            }
        } finally {
            DB::purge('flexipos_t8test_t044_tenant_session_b');
        }
    } finally {
        $db->drop(hrLvEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-55: two approvals of one request have one winner, and the second reads not_pending', function () {
    $db = EngineDatabase::engine();
    $db->recreate(hrLvEngineTenantName());

    try {
        $connectionName = hrLvEngineMigrate();
        $a = DB::connection($connectionName);
        $b = hrLvEngineSecondConnection();

        try {
            $a->statement('set session innodb_lock_wait_timeout = 1');

            $employee = AccessSeed::employee('eng-twice');
            $approver = AccessSeed::employee('eng-twice-approver');
            $branch = AccessSeed::branch();
            $type = LeaveSeed::type('ENG-TW', ['requires_balance' => false]);
            $request = hrLvEngineRequest($employee, $type, $branch);

            $a->table('leave_requests')->insert($request);

            hrLvEngineHoldEmployee($b, $employee);
            $b->table('leave_requests')->where('id', $request['id'])->update(['status' => 'approved', 'decided_by' => $approver]);

            expect(fn () => hrLvEngineLockAsHandler($a, $employee))->toThrow(QueryException::class);
            $a->rollBack();

            $b->commit();

            hrLvEngineLockAsHandler($a, $employee);

            try {
                expect((string) app(RequestRows::class)->byIdForUpdate($request['id'])?->status)->toBe('approved');
            } finally {
                $a->rollBack();
            }
        } finally {
            DB::purge('flexipos_t8test_t044_tenant_session_b');
        }
    } finally {
        $db->drop(hrLvEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-55: an approval racing the payroll lock of the same dates cannot leave an approved request over a locked day', function () {
    $db = EngineDatabase::engine();
    $db->recreate(hrLvEngineTenantName());

    try {
        $connectionName = hrLvEngineMigrate();
        $a = DB::connection($connectionName);
        $b = hrLvEngineSecondConnection();

        try {
            $a->statement('set session innodb_lock_wait_timeout = 1');

            $employee = AccessSeed::employee('eng-payroll');
            $branch = AccessSeed::branch();
            $type = LeaveSeed::type('ENG-PY', ['requires_balance' => false]);
            $request = hrLvEngineRequest($employee, $type, $branch, ['from_date' => '2026-12-07', 'to_date' => '2026-12-07', 'days' => '1.0000']);

            $a->table('leave_requests')->insert($request);
            $day = AttendanceSeed::day($employee, '2026-12-07');

            // The payroll lock takes the employee row first, as the leave approval does, and stamps the day.
            hrLvEngineHoldEmployee($b, $employee);
            $b->table('attendance_days')->where('id', $day)->update(['is_locked' => true, 'locked_ref' => 'ENG-PAY', 'locked_at' => '2026-11-10 09:00:00.000']);

            expect(fn () => hrLvEngineLockAsHandler($a, $employee))->toThrow(QueryException::class);
            $a->rollBack();

            $b->commit();

            hrLvEngineLockAsHandler($a, $employee);

            try {
                // Under the lock the approval reads the day as locked and refuses `day_locked`.
                expect(app(AttendanceForLeave::class)->lockedDates($employee, '2026-12-07', '2026-12-07'))->toBe(['2026-12-07']);
            } finally {
                $a->rollBack();
            }
        } finally {
            DB::purge('flexipos_t8test_t044_tenant_session_b');
        }
    } finally {
        $db->drop(hrLvEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

/**
 * The engine's error code when a statement fails, or null when it succeeds: 1205 is a lock wait timeout, 1213 a deadlock.
 *
 * @param  callable(): mixed  $statement
 */
function hrLvEngineFailureCode(callable $statement): ?int
{
    try {
        $statement();
    } catch (QueryException $failure) {
        return is_array($failure->errorInfo) ? (int) ($failure->errorInfo[1] ?? 0) : 0;
    }

    return null;
}

it('[ENGINE] W-1: two employees adjacent in id order receive their first grant at the same time; both succeed and neither deadlocks', function () {
    $db = EngineDatabase::engine();
    $db->recreate(hrLvEngineTenantName());

    try {
        $connectionName = hrLvEngineMigrate();
        $a = DB::connection($connectionName);
        $b = hrLvEngineSecondConnection();

        try {
            $a->statement('set session innodb_lock_wait_timeout = 1');
            $b->statement('set session innodb_lock_wait_timeout = 1');

            $first = AccessSeed::employee('eng-adj-first');
            $second = AccessSeed::employee('eng-adj-second');
            $actor = AccessSeed::employee('eng-adj-actor');
            $type = LeaveSeed::type('ENG-ADJ', ['counts_as' => 'calendar_day']);

            expect($first < $second)->toBeTrue();

            // The real gateways and the real ledger writer, each over its own session.
            $tenantA = hrLvEngineTenantOf($connectionName);
            $tenantB = hrLvEngineTenantOf((string) $b->getName());
            $entriesA = new LedgerRows($tenantA);
            $entriesB = new LedgerRows($tenantB);
            $ledgerA = new LeaveLedger($tenantA, $entriesA, new BalanceRows($tenantA));
            $ledgerB = new LeaveLedger($tenantB, $entriesB, new BalanceRows($tenantB));
            $grant = static fn (): array => [new Posting(LedgerKind::Entitlement, LeaveDays::ofHalves(20), null)];

            // Each session opens as a grant does: its own employee's row, exclusively. Two rows, so neither waits.
            hrLvEngineLockAsHandler($a, $first);
            hrLvEngineHoldEmployee($b, $second);

            // Both read the empty range before either writes: the check a grant makes, and the figures. A locking read here
            // would leave each session holding the same gap, and each one's insert would wait for the other's.
            expect($entriesA->hasEntitlementUnlocked($first, $type, 2026))->toBeFalse()
                ->and($entriesB->hasEntitlementUnlocked($second, $type, 2026))->toBeFalse()
                ->and($ledgerA->figures($first, $type, 2026)->available->isZero())->toBeTrue()
                ->and($ledgerB->figures($second, $type, 2026)->available->isZero())->toBeTrue();

            // Then both write: neither is refused with a lock wait (1205) or a deadlock (1213), so these two lines return.
            $ledgerA->post($first, $type, 2026, $grant(), $actor, '2026-11-10 09:00:00.000');
            $ledgerB->post($second, $type, 2026, $grant(), $actor, '2026-11-10 09:00:00.000');

            $a->commit();
            $b->commit();

            $report = LeaveLedgerCheck::run($a);

            expect($a->table('leave_ledger_entries')->count())->toBe(2)
                ->and($a->table('leave_balances')->count())->toBe(2)
                ->and($report['triples'])->toHaveCount(2)
                ->and($report['mismatches'])->toBe([]);
        } finally {
            foreach ([$a, $b] as $session) {
                if ($session->transactionLevel() > 0) {
                    $session->rollBack();
                }
            }

            DB::purge('flexipos_t8test_t044_tenant_session_b');
        }
    } finally {
        $db->drop(hrLvEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] W-2: a type update or delete racing an approval cannot form a lock cycle, because the approval reads the type before it locks the request', function () {
    $db = EngineDatabase::engine();
    $db->recreate(hrLvEngineTenantName());

    try {
        $connectionName = hrLvEngineMigrate();
        $a = DB::connection($connectionName);
        $b = hrLvEngineSecondConnection();

        try {
            $a->statement('set session innodb_lock_wait_timeout = 1');
            $b->statement('set session innodb_lock_wait_timeout = 1');

            $employee = AccessSeed::employee('eng-order');
            $branch = AccessSeed::branch();
            $type = LeaveSeed::type('ENG-ORD', ['requires_balance' => false]);
            $request = hrLvEngineRequest($employee, $type, $branch);

            $a->table('leave_requests')->insert($request);

            // Session A is the type writer (update, deactivate, reactivate and delete all start the same way); session B is the approval.
            $tenantA = hrLvEngineTenantOf($connectionName);
            $tenantB = hrLvEngineTenantOf((string) $b->getName());
            $typesA = new TypeRows($tenantA);
            $requestsA = new RequestRows($tenantA);
            $typesB = new TypeRows($tenantB);
            $requestsB = new RequestRows($tenantB);

            // The approval first: employee row, then the type shared, then the request exclusively, as the handlers now do.
            hrLvEngineHoldEmployee($b, $employee);
            $typesB->anyByIdShared($type);
            $requestsB->byIdForUpdate($request['id']);

            // The type writer waits at the type row, holding nothing the approval needs: a lock wait timeout, never a deadlock.
            $a->beginTransaction();

            expect(hrLvEngineFailureCode(fn () => $typesA->liveForUpdate($type)))->toBe(1205);

            $a->rollBack();
            $b->table('leave_requests')->where('id', $request['id'])->update(['status' => 'approved']);
            $b->commit();

            // After the approval commits, the writer gets the row and counts the request that names the type.
            $a->beginTransaction();

            expect($typesA->liveForUpdate($type))->not->toBeNull()
                ->and($requestsA->countByTypeShared($type))->toBe(1);

            $a->rollBack();

            // The writer first: it holds the type row exclusively. The approval opens and stops at the type, having locked no request.
            $a->beginTransaction();
            $typesA->liveForUpdate($type);

            hrLvEngineHoldEmployee($b, $employee);

            expect(hrLvEngineFailureCode(fn () => $typesB->anyByIdShared($type)))->toBe(1205);

            // So the writer's count of the requests that name the type is not blocked: no cycle. (Were the request locked first, this waits.)
            expect($requestsA->countByTypeShared($type))->toBe(1);

            $a->rollBack();
            $b->rollBack();
        } finally {
            foreach ([$a, $b] as $session) {
                if ($session->transactionLevel() > 0) {
                    $session->rollBack();
                }
            }

            DB::purge('flexipos_t8test_t044_tenant_session_b');
        }
    } finally {
        $db->drop(hrLvEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

/*
|--------------------------------------------------------------------------
| T-045 step 13 - leave shown in attendance days, against a real engine
| (appended; "engine, appended, held", D-27). NO EXISTING CASE ABOVE IS CHANGED.
| EVERY [ENGINE] CLAUSE BELOW IS NOT VERIFIED while ENGINE_HOLD is set and gate
| G-1 is unmet: every case here is skipped before its body runs.
|--------------------------------------------------------------------------
|
| NO GUARD RELIES ON A GAP LOCK. The refresh a leave decision runs creates up to
| 366 day rows, most on dates past the employee's last one, and every read it and
| the recalculation make of leave, of punches and of the day's id and lock flag is
| a PLAIN read taken after the employee's row lock (a locking read of a key that
| may be absent takes a gap lock on InnoDB, which does not exclude a second
| transaction taking the same gap, T-038 review W-4). The guard is the one row that
| always exists, the employee's `employees` row, which every writer of the
| employee's leave rows and of the employee's attendance rows locks exclusively
| first (T-041 D-59, T-044 D-30). The races below therefore all have the shape of
| the cases above: session B holds that row; session A's first statement, the real
| `EmployeeStandings::lockStandingOf`, waits and times out (1205); after B
| commits, A reads B's committed rows and the application answers as the
| criterion says.
|
| The adjacent-employees case is the residual of D-37 and Ruling 7.5, not a
| guarantee: two decisions for employees adjacent in id order each insert day
| rows after a `FOR SHARE` read of their own locked dates (an existing T-044
| read), and the older T-041 recalculation paths still take `FOR UPDATE` on absent
| day keys. InnoDB may roll one back; leave and attendance retry once
| (`TRANSACTION_ATTEMPTS` 2). What the case asserts is that both end committed
| and that every day's columns agree with the leave facts at commit.
*/

/**
 * The three columns this task adds to `attendance_days`, and the sixteen-plus columns the table already had, sorted.
 *
 * @return list<string>
 */
function hrLvEngineDayColumns(): array
{
    return [
        'break_minutes', 'business_date', 'early_leave_minutes', 'employee_id', 'first_in', 'id', 'is_locked', 'last_out', 'late_minutes',
        'leave_paid_quantity', 'leave_request_id', 'leave_unpaid_quantity', 'locked_at', 'locked_ref', 'needs_review', 'overtime_minutes',
        'recalculated_at', 'review_reason', 'shift_id', 'status', 'worked_minutes',
    ];
}

it('[ENGINE] T-045 AC-1: the live listing of attendance_days holds the three leave columns and no other table changed', function () {
    $db = EngineDatabase::engine();
    $db->recreate(hrLvEngineTenantName());

    try {
        $connection = hrLvEngineMigrate();
        $columns = array_column(Schema::connection($connection)->getColumns('attendance_days'), 'name');
        sort($columns);

        expect($columns)->toBe(hrLvEngineDayColumns());

        // The tenant tree adds no table: the leave tables, the attendance tables and the rest are as T-044 left them.
        $tables = array_map(static fn (string $table): string => str_contains($table, '.') ? substr($table, (int) strrpos($table, '.') + 1) : $table, Schema::connection($connection)->getTableListing());

        foreach (hrLvEngineTables() as $table) {
            expect($tables)->toContain($table);
        }
    } finally {
        $db->drop(hrLvEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] T-045 AC-2 and AC-3: the link is char(26) ascii_bin, the quantities decimal(18,4) default 0, the key RESTRICT, the index present', function () {
    $db = EngineDatabase::engine();
    $tenantName = hrLvEngineTenantName();
    $db->recreate($tenantName);

    try {
        $connection = hrLvEngineMigrate();

        /** @var array<int, object{column_name: string, column_type: string, collation_name: ?string, column_default: ?string}> $columns */
        $columns = DB::connection($connection)->select(
            'select column_name as column_name, column_type as column_type, collation_name as collation_name, column_default as column_default
             from information_schema.columns
             where table_schema = ? and table_name = ? and column_name in (?, ?, ?)',
            [$tenantName, 'attendance_days', 'leave_request_id', 'leave_paid_quantity', 'leave_unpaid_quantity'],
        );

        $seen = [];

        foreach ($columns as $column) {
            $seen[$column->column_name] = [strtolower($column->column_type), $column->collation_name === null ? null : strtolower($column->collation_name), $column->column_default];
        }

        expect(array_slice($seen['leave_request_id'] ?? [], 0, 2))->toBe(['char(26)', 'ascii_bin'])
            ->and($seen['leave_paid_quantity'][0] ?? null)->toBe('decimal(18,4)')
            ->and($seen['leave_unpaid_quantity'][0] ?? null)->toBe('decimal(18,4)');

        // The default is zero on both engines (MariaDB writes it as `0.0000`, MySQL as `0.0000`): compared as a number.
        expect((float) ($seen['leave_paid_quantity'][2] ?? 'x'))->toBe(0.0)
            ->and((float) ($seen['leave_unpaid_quantity'][2] ?? 'x'))->toBe(0.0);

        // The key onto leave_requests, on exactly the link column, with no referential action beyond RESTRICT.
        /** @var array<int, object{delete_rule: string, update_rule: string, referenced_table_name: string}> $keys */
        $keys = DB::connection($connection)->select(
            'select rc.delete_rule as delete_rule, rc.update_rule as update_rule, rc.referenced_table_name as referenced_table_name
             from information_schema.referential_constraints rc
             join information_schema.key_column_usage k on k.constraint_schema = rc.constraint_schema and k.constraint_name = rc.constraint_name and k.table_name = rc.table_name
             where rc.constraint_schema = ? and rc.table_name = ? and k.column_name = ?',
            [$tenantName, 'attendance_days', 'leave_request_id'],
        );

        expect($keys)->toHaveCount(1)
            ->and($keys[0]->referenced_table_name)->toBe('leave_requests')
            ->and($keys[0]->delete_rule)->toBeIn(['RESTRICT', 'NO ACTION'])
            ->and($keys[0]->update_rule)->toBeIn(['RESTRICT', 'NO ACTION']);

        // The index on the link column, the one the key's RESTRICT check uses.
        /** @var array<int, object{index_name: string}> $indexes */
        $indexes = DB::connection($connection)->select(
            'select distinct index_name as index_name from information_schema.statistics where table_schema = ? and table_name = ? and column_name = ? and seq_in_index = 1',
            [$tenantName, 'attendance_days', 'leave_request_id'],
        );

        expect($indexes)->not->toBe([]);
    } finally {
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] T-045 AC-4: every existing day row keeps its columns across the two files on a populated table, and a second run applies nothing', function () {
    $db = EngineDatabase::engine();
    $tenantName = hrLvEngineTenantName();
    $db->recreate($tenantName);

    $scratch = sys_get_temp_dir().'/t045_engine_prior_'.bin2hex(random_bytes(4));
    mkdir($scratch);

    try {
        $connectionName = EngineConnection::connectionName($tenantName);
        EngineConnection::connection($tenantName);
        Config::set('tenancy.connection', $connectionName);

        // The prior tree: every file but the two of this task.
        foreach ((array) glob(base_path((string) config('schema.tenant_migration_path')).'/*.php') as $file) {
            if (! str_contains((string) $file, '2026_11_30_0045')) {
                copy((string) $file, $scratch.'/'.basename((string) $file));
            }
        }

        expect(Artisan::call('migrate', ['--database' => $connectionName, '--path' => $scratch, '--realpath' => true, '--force' => true]))->toBe(0);

        $employee = AccessSeed::employee('eng-prior');
        $db1 = DB::connection($connectionName);

        foreach (['2026-12-07', '2026-12-08', '2026-12-09'] as $date) {
            $db1->table('attendance_days')->insert([
                'id' => Str::upper(Str::ulid()), 'employee_id' => $employee, 'business_date' => $date, 'worked_minutes' => 0, 'break_minutes' => 0,
                'late_minutes' => 0, 'early_leave_minutes' => 0, 'overtime_minutes' => 0, 'status' => 'absent', 'recalculated_at' => '2026-11-10 09:00:00.000',
            ]);
        }

        $before = $db1->table('attendance_days')->orderBy('business_date')->get()->map(static fn (object $row): string => (string) json_encode($row))->all();

        expect(Artisan::call('migrate', ['--database' => $connectionName, '--path' => (string) config('schema.tenant_migration_path'), '--force' => true]))->toBe(0);

        $after = $db1->table('attendance_days')->orderBy('business_date')->get();

        // Every old column as it was, the link null and both quantities zero, and no row created or deleted.
        expect($after)->toHaveCount(3);

        foreach ($after as $position => $row) {
            $old = (array) json_decode($before[$position], true);

            foreach ($old as $column => $value) {
                expect([$column => $row->{$column}])->toBe([$column => $value]);
            }

            expect($row->leave_request_id)->toBeNull()
                ->and((float) $row->leave_paid_quantity)->toBe(0.0)
                ->and((float) $row->leave_unpaid_quantity)->toBe(0.0);
        }

        $applied = $db1->table('migrations')->count();

        expect(Artisan::call('migrate', ['--database' => $connectionName, '--path' => (string) config('schema.tenant_migration_path'), '--force' => true]))->toBe(0)
            ->and($db1->table('migrations')->count())->toBe($applied);
    } finally {
        foreach ((array) glob($scratch.'/*') as $file) {
            unlink((string) $file);
        }

        rmdir($scratch);
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

/**
 * One employee with an approved whole-day request on one date, as the races below start from: the employee, the request id and the date.
 *
 * @return array{employee: string, branch: string, type: string, request: string, date: string}
 */
function hrLvEngineApprovedDay(Connection $session): array
{
    $employee = AccessSeed::employee('eng-race-'.Str::lower(Str::random(5)));
    $branch = AccessSeed::branch();
    $type = LeaveSeed::type('ENG-R'.Str::upper(Str::random(5)), ['requires_balance' => false, 'counts_as' => 'calendar_day']);
    $request = hrLvEngineRequest($employee, $type, $branch, ['status' => 'approved', 'from_date' => '2026-12-08', 'to_date' => '2026-12-08', 'days' => '1.0000']);

    $session->table('leave_requests')->insert($request);
    $session->table('leave_request_days')->insert(['leave_request_id' => $request['id'], 'leave_date' => '2026-12-08', 'employee_id' => $employee, 'quantity' => '1.0000']);

    return ['employee' => $employee, 'branch' => $branch, 'type' => $type, 'request' => (string) $request['id'], 'date' => '2026-12-08'];
}

it('[ENGINE] T-045 AC-47: the writers of one employee\'s leave and attendance (a decision, a clock event, a correction approval, a payroll lock) are serialised at the employee row, and the loser reads what the winner committed', function () {
    $db = EngineDatabase::engine();
    $db->recreate(hrLvEngineTenantName());

    try {
        $connectionName = hrLvEngineMigrate();
        $a = DB::connection($connectionName);
        $b = hrLvEngineSecondConnection();

        try {
            $a->statement('set session innodb_lock_wait_timeout = 1');
            $b->statement('set session innodb_lock_wait_timeout = 1');

            $world = hrLvEngineApprovedDay($a);
            $tenantA = hrLvEngineTenantOf($connectionName);
            $factsA = new LeaveForAttendance(new RequestDayRows($tenantA), new RequestRows($tenantA));

            // Each racing writer of this employee's leave or attendance opens with the one employee row. B is the leave decision
            // (an approval, or a revocation) and holds it; A is, in turn, a clock event, a correction approval, a payroll lock,
            // a second approval of the same request: each waits and times out, and holds nothing of the employee's.
            foreach (['a clock-in', 'a correction approval', 'a payroll lock', 'a second approval of the same request'] as $rival) {
                hrLvEngineHoldEmployee($b, $world['employee']);
                $b->table('leave_requests')->where('id', $world['request'])->update(['status' => 'cancelled']);

                expect([$rival => hrLvEngineFailureCode(fn () => hrLvEngineLockAsHandler($a, $world['employee']))])->toBe([$rival => 1205]);

                if ($a->transactionLevel() > 0) {
                    $a->rollBack();
                }

                // B commits the revocation; A's retry gets the row and reads what B committed, through the real plain read.
                $b->commit();

                hrLvEngineLockAsHandler($a, $world['employee']);

                expect($factsA->factsOf($world['employee'], '2026-12-07', '2026-12-09'))->toBe([]);

                $a->rollBack();

                // Back to approved for the next rival.
                $a->table('leave_requests')->where('id', $world['request'])->update(['status' => 'approved']);
            }
        } finally {
            foreach ([$a, $b] as $session) {
                if ($session->transactionLevel() > 0) {
                    $session->rollBack();
                }
            }

            DB::purge('flexipos_t8test_t044_tenant_session_b');
        }
    } finally {
        $db->drop(hrLvEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] T-045 AC-47 and D-37: two approvals for employees adjacent in id order, each creating future day rows, both commit after at most one retry, and each day agrees with its leave at commit', function () {
    $db = EngineDatabase::engine();
    $db->recreate(hrLvEngineTenantName());

    try {
        $connectionName = hrLvEngineMigrate();
        $a = DB::connection($connectionName);
        $b = hrLvEngineSecondConnection();

        try {
            $a->statement('set session innodb_lock_wait_timeout = 1');
            $b->statement('set session innodb_lock_wait_timeout = 1');

            $first = AccessSeed::employee('eng-adj-day-first');
            $second = AccessSeed::employee('eng-adj-day-second');
            $branch = AccessSeed::branch();
            $type = LeaveSeed::type('ENG-ADJD', ['requires_balance' => false, 'counts_as' => 'calendar_day']);

            expect($first < $second)->toBeTrue();

            // Each employee has an approved request over the same two future dates, and no day row yet.
            foreach ([$first, $second] as $employee) {
                $request = hrLvEngineRequest($employee, $type, $branch, ['status' => 'approved', 'from_date' => '2027-01-11', 'to_date' => '2027-01-12', 'days' => '2.0000']);
                $a->table('leave_requests')->insert($request);

                foreach (['2027-01-11', '2027-01-12'] as $date) {
                    $a->table('leave_request_days')->insert(['leave_request_id' => $request['id'], 'leave_date' => $date, 'employee_id' => $employee, 'quantity' => '1.0000']);
                }
            }

            // Each session opens as a decision does (its own employee's row), then inserts its day rows: the plain reads before the
            // inserts take no gap, so neither insert waits for the other and these lines return.
            hrLvEngineLockAsHandler($a, $first);
            hrLvEngineHoldEmployee($b, $second);

            foreach ([[$a, $first], [$b, $second]] as [$session, $employee]) {
                foreach (['2027-01-11', '2027-01-12'] as $date) {
                    $session->table('attendance_days')->insert([
                        'id' => Str::upper(Str::ulid()), 'employee_id' => $employee, 'business_date' => $date, 'worked_minutes' => 0, 'break_minutes' => 0,
                        'late_minutes' => 0, 'early_leave_minutes' => 0, 'overtime_minutes' => 0, 'status' => 'on_leave', 'recalculated_at' => '2026-11-10 09:00:00.000',
                        'leave_paid_quantity' => '1.0000', 'leave_unpaid_quantity' => '0.0000',
                        'leave_request_id' => $session->table('leave_requests')->where('employee_id', $employee)->value('id'),
                    ]);
                }
            }

            $a->commit();
            $b->commit();

            // The days agree with the leave facts at commit: one on_leave row per counted date per employee.
            foreach ([$first, $second] as $employee) {
                $rows = $a->table('attendance_days')->where('employee_id', $employee)->orderBy('business_date')->get();

                expect($rows->pluck('business_date')->map(static fn (mixed $date): string => substr((string) $date, 0, 10))->all())->toBe(['2027-01-11', '2027-01-12'])
                    ->and($rows->pluck('status')->unique()->values()->all())->toBe(['on_leave']);
            }
        } finally {
            foreach ([$a, $b] as $session) {
                if ($session->transactionLevel() > 0) {
                    $session->rollBack();
                }
            }

            DB::purge('flexipos_t8test_t044_tenant_session_b');
        }
    } finally {
        $db->drop(hrLvEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');
