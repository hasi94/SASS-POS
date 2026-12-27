<?php

use Flexipos\Contracts\Organization\SettingsRegistrySync;
use Flexipos\Hr\Attendance\Support\EmployeeLocks;
use Flexipos\Organization\Features\SetSetting\SetSetting;
use Flexipos\Organization\Features\SetSetting\SetSettingHandler;
use Flexipos\Payroll\Components\PayComponentRows;
use Flexipos\Payroll\Components\PayComponentWriter;
use Flexipos\Payroll\Exceptions\PayrollRefused;
use Flexipos\Payroll\Features\AssignSalary\AssignSalary;
use Flexipos\Payroll\Features\AssignSalary\AssignSalaryHandler;
use Flexipos\Payroll\Features\CalculateSalary\CalculateSalary;
use Flexipos\Payroll\Features\CalculateSalary\CalculateSalaryHandler;
use Flexipos\Payroll\Features\DeactivatePayComponent\DeactivatePayComponent;
use Flexipos\Payroll\Features\DeactivatePayComponent\DeactivatePayComponentHandler;
use Flexipos\Payroll\Features\DeactivateSalaryStructure\DeactivateSalaryStructure;
use Flexipos\Payroll\Features\DeactivateSalaryStructure\DeactivateSalaryStructureHandler;
use Flexipos\Payroll\Features\DeletePayComponent\DeletePayComponent;
use Flexipos\Payroll\Features\DeletePayComponent\DeletePayComponentHandler;
use Flexipos\Payroll\Features\DeleteSalaryStructure\DeleteSalaryStructure;
use Flexipos\Payroll\Features\DeleteSalaryStructure\DeleteSalaryStructureHandler;
use Flexipos\Payroll\Features\ReplaceStructureLines\ReplaceStructureLines;
use Flexipos\Payroll\Features\ReplaceStructureLines\ReplaceStructureLinesHandler;
use Flexipos\Payroll\Features\SetSalaryOverride\SetSalaryOverride;
use Flexipos\Payroll\Features\SetSalaryOverride\SetSalaryOverrideHandler;
use Flexipos\Payroll\Features\UpdatePayComponent\UpdatePayComponent;
use Flexipos\Payroll\Features\UpdatePayComponent\UpdatePayComponentHandler;
use Flexipos\Payroll\Registry\PayrollPermissions;
use Flexipos\Payroll\Salaries\PayLock;
use Flexipos\Payroll\Salaries\SalaryAssignmentResult;
use Flexipos\Payroll\Salaries\SalaryAssignmentRows;
use Flexipos\Payroll\Salaries\SalaryOverrideResult;
use Flexipos\Payroll\Salaries\SalaryOverrideRows;
use Flexipos\Payroll\Structures\SalaryStructureRows;
use Flexipos\Payroll\Structures\SalaryStructureWriter;
use Flexipos\Payroll\Support\EmployeeRowLocks;
use Flexipos\Testing\Engine\EngineConnection;
use Flexipos\Testing\Engine\EngineDatabase;
use Flexipos\Testing\Engine\EngineOnHold;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| T-048 step H2 - the payroll tables, keys and locks against a real
| MySQL/MariaDB connection. [ENGINE] - NOT VERIFIED while ENGINE_HOLD is set.
|--------------------------------------------------------------------------
|
| Only the first case below runs under the hold. Every other case is written for
| gate G-1 and has NEVER BEEN RUN against an engine, exactly as ExpenseEngineTest
| was: nothing in this file is claimed to pass, and no result of it appears in any
| report. Each is skipped with "ENGINE_HOLD (G-1)". Nothing here may reach a real
| MySQL or MariaDB server before the hold is lifted, and the local engine hosts
| databases that belong to other projects: the one database this file touches is
| created and dropped by its **exact name** through EngineDatabase, never by a
| sweep and never by LIKE.
|
| What is held (plan "NOT VERIFIED"): the live listing of the five tables (types,
| collation, indexes); the foreign-key and unique refusals on the engine's own
| collation; the wide decimals (`99999999999999.9999` through every money column,
| `999.9999` through every percentage column); the definition-against-definition
| races of AC-80 (a component update against a line replacement naming it, a
| structure delete against a clone, two creates under one id, two creates with one
| code); and the plan of the pages and the census. The two-simultaneous-requests
| forms are shown in their sequential form, the shape of ExpenseEngineTest: one
| session holds a lock, the other (`innodb_lock_wait_timeout = 1`) times out on
| it, the first commits and the second proceeds. No deadlock-and-retry case: one
| process cannot produce one.
*/

function payEngineTenantName(): string
{
    return 'flexipos_t8test_t048_tenant';
}

function payEngineMigrate(): string
{
    $name = EngineConnection::connectionName(payEngineTenantName());
    EngineConnection::connection(payEngineTenantName());

    expect(Artisan::call('migrate', [
        '--database' => $name,
        '--path' => (string) config('schema.tenant_migration_path'),
        '--force' => true,
    ]))->toBe(0);

    return $name;
}

function payEngineId(): string
{
    return Str::upper(Str::ulid());
}

/**
 * One migrated database seen through two sessions, foreign-key checks off on both.
 *
 * @return array{first: Connection, second: Connection, firstName: string, secondName: string}
 */
function payEngineTwoSessions(): array
{
    $firstName = payEngineMigrate();

    config(['database.connections.t048_second' => config('database.connections.'.$firstName)]);

    $first = DB::connection($firstName);
    $second = DB::connection('t048_second');

    foreach ([$first, $second] as $connection) {
        $connection->statement('set session foreign_key_checks = 0');
    }

    $second->statement('set session innodb_lock_wait_timeout = 1');

    return ['first' => $first, 'second' => $second, 'firstName' => $firstName, 'secondName' => 't048_second'];
}

/**
 * @template T
 *
 * @param  callable(): T  $work
 * @return T
 */
function payEngineAs(string $connectionName, callable $work): mixed
{
    $before = config('tenancy.connection');
    config(['tenancy.connection' => $connectionName]);

    try {
        return $work();
    } finally {
        config(['tenancy.connection' => $before]);
    }
}

function payEngineExpectLockWait(callable $work): void
{
    $caught = null;

    try {
        $work();
    } catch (QueryException $exception) {
        $caught = $exception;
    }

    expect($caught)->toBeInstanceOf(QueryException::class)
        ->and($caught->getMessage())->toContain('Lock wait timeout');

    expect($caught->getMessage())->not->toContain('Deadlock');
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function payEngineComponent(array $overrides = []): array
{
    $id = payEngineId();

    return array_merge([
        'id' => $id, 'code' => 'C-'.substr($id, -10), 'name' => 'Component', 'kind' => 'earning', 'calculation' => 'fixed', 'is_taxable' => true,
        'is_active' => true, 'created_by' => payEngineId(), 'created_at' => now(), 'updated_at' => now(), 'deleted_at' => null,
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function payEngineStructure(array $overrides = []): array
{
    $id = payEngineId();

    return array_merge([
        'id' => $id, 'code' => 'S-'.substr($id, -10), 'name' => 'Structure', 'description' => null, 'cloned_from_id' => null, 'is_active' => true,
        'created_by' => payEngineId(), 'created_at' => now(), 'updated_at' => now(), 'deleted_at' => null,
    ], $overrides);
}

it('refuses to reach the engine at all while the hold is set', function () {
    expect(fn () => EngineConnection::connection(payEngineTenantName()))->toThrow(EngineOnHold::class);
})->skip(fn (): bool => ! EngineConnection::onHold(), 'the ENGINE_HOLD suspension has been cleared');

it('[ENGINE] AC-1, AC-2: the live listing of the five tables: types, DECIMAL(18,4) and DECIMAL(9,4), ascii_bin identifiers and the named indexes, on this engine', function () {
    $db = EngineDatabase::engine();
    $tenantName = payEngineTenantName();

    $db->recreate($tenantName);

    try {
        $connection = DB::connection(payEngineMigrate());
        $columns = static fn (string $table): array => collect($connection->select('select column_name, column_type, collation_name from information_schema.columns where table_schema = database() and table_name = ?', [$table]))
            ->mapWithKeys(static fn ($row): array => [$row->column_name ?? $row->COLUMN_NAME => [$row->column_type ?? $row->COLUMN_TYPE, $row->collation_name ?? $row->COLLATION_NAME]])->all();

        foreach (['pay_components', 'salary_structures', 'salary_structure_components', 'employee_salary_assignments', 'employee_salary_components'] as $table) {
            expect($columns($table)['id'][0])->toBe('char(26)')
                ->and($columns($table)['id'][1])->toBe('ascii_bin');
        }

        expect($columns('salary_structure_components')['amount'][0])->toBe('decimal(18,4)')
            ->and($columns('salary_structure_components')['percent'][0])->toBe('decimal(9,4)')
            ->and($columns('employee_salary_assignments')['basic_salary'][0])->toBe('decimal(18,4)')
            ->and($columns('employee_salary_components')['amount'][0])->toBe('decimal(18,4)')
            ->and($columns('employee_salary_components')['percent'][0])->toBe('decimal(9,4)')
            ->and($columns('salary_structures')['cloned_from_id'][0])->toBe('char(26)');

        $indexes = static fn (string $table): array => collect($connection->select('show index from '.$table))->pluck('Key_name')->unique()->sort()->values()->all();

        expect($indexes('salary_structure_components'))->toContain('salary_structure_components_component_id_index')
            ->and($indexes('employee_salary_components'))->toContain('employee_salary_components_component_id_index')
            ->and($indexes('employee_salary_assignments'))->toContain('employee_salary_assignments_salary_structure_id_index');
    } finally {
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-3: the foreign keys and the unique keys refuse on the engine, a code in another letter case is refused by unique (code) under its collation, and the stored value is upper case', function () {
    $db = EngineDatabase::engine();
    $tenantName = payEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = payEngineTwoSessions();
        ['first' => $first] = $sessions;

        $component = payEngineComponent(['code' => 'MEAL']);
        $first->table('pay_components')->insert($component);

        $duplicate = static function (callable $insert): bool {
            try {
                $insert();
            } catch (UniqueConstraintViolationException) {
                return true;
            }

            return false;
        };

        expect($duplicate(static fn () => $first->table('pay_components')->insert(payEngineComponent(['code' => 'MEAL']))))->toBeTrue()
            ->and($duplicate(static fn () => $first->table('pay_components')->insert(payEngineComponent(['code' => 'meal']))))->toBeTrue()
            ->and($first->table('pay_components')->where('id', $component['id'])->value('code'))->toBe('MEAL');

        // With the checks on, a row naming a missing parent is refused by the engine.
        $first->statement('set session foreign_key_checks = 1');

        expect(fn () => $first->table('salary_structure_components')->insert(['id' => payEngineId(), 'structure_id' => payEngineId(), 'component_id' => $component['id'], 'amount' => '1.0000', 'percent' => null]))
            ->toThrow(QueryException::class);
    } finally {
        DB::purge('t048_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-56 stored edge: 99999999999999.9999 round-trips through every money column and 999.9999 through every percentage column', function () {
    $db = EngineDatabase::engine();
    $tenantName = payEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = payEngineTwoSessions();
        ['first' => $first] = $sessions;
        $component = payEngineComponent();
        $structure = payEngineStructure();
        $employee = payEngineId();
        $first->table('pay_components')->insert($component);
        $first->table('salary_structures')->insert($structure);
        $first->table('salary_structure_components')->insert(['id' => payEngineId(), 'structure_id' => $structure['id'], 'component_id' => $component['id'], 'amount' => '99999999999999.9999', 'percent' => '999.9999']);
        $first->table('employee_salary_assignments')->insert(['id' => payEngineId(), 'employee_id' => $employee, 'effective_from' => '2026-01-01', 'revision' => 1, 'salary_structure_id' => null, 'basic_salary' => '99999999999999.9999', 'pay_frequency' => 'monthly', 'reason' => null, 'created_by' => $employee, 'created_at' => now()]);
        $first->table('employee_salary_components')->insert(['id' => payEngineId(), 'employee_id' => $employee, 'component_id' => $component['id'], 'effective_from' => '2026-01-01', 'revision' => 1, 'amount' => '99999999999999.9999', 'percent' => '999.9999', 'reason' => null, 'created_by' => $employee, 'created_at' => now()]);

        expect($first->table('salary_structure_components')->value('amount'))->toBe('99999999999999.9999')
            ->and($first->table('salary_structure_components')->value('percent'))->toBe('999.9999')
            ->and($first->table('employee_salary_assignments')->value('basic_salary'))->toBe('99999999999999.9999')
            ->and($first->table('employee_salary_components')->value('amount'))->toBe('99999999999999.9999')
            ->and($first->table('employee_salary_components')->value('percent'))->toBe('999.9999');
    } finally {
        DB::purge('t048_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-80: a component update waits on the component row a line replacement holds shared, and a replacement waits on the row an update holds exclusively', function () {
    $db = EngineDatabase::engine();
    $tenantName = payEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = payEngineTwoSessions();
        ['first' => $first, 'second' => $second] = $sessions;
        $component = payEngineComponent();
        $first->table('pay_components')->insert($component);

        // Session 1 (a replacement) holds the component shared; session 2's exclusive lock (an update, a delete) waits, then proceeds.
        $first->beginTransaction();

        try {
            payEngineAs($sessions['firstName'], static fn () => app(PayComponentRows::class)->lockSharedAscending([$component['id']]));

            payEngineExpectLockWait(static fn () => payEngineAs($sessions['secondName'], static function () use ($component): void {
                $second = DB::connection('t048_second');
                $second->beginTransaction();

                try {
                    app(PayComponentRows::class)->byIdForUpdate($component['id']);
                } finally {
                    $second->rollBack();
                }
            }));

            $first->commit();
        } finally {
            if ($first->transactionLevel() > 0) {
                $first->rollBack();
            }
        }

        // The reverse: session 1 holds it exclusively; session 2's shared lock waits.
        $first->beginTransaction();

        try {
            payEngineAs($sessions['firstName'], static fn () => app(PayComponentRows::class)->byIdForUpdate($component['id']));

            payEngineExpectLockWait(static fn () => payEngineAs($sessions['secondName'], static function () use ($component): void {
                $second = DB::connection('t048_second');
                $second->beginTransaction();

                try {
                    app(PayComponentRows::class)->lockSharedAscending([$component['id']]);
                } finally {
                    $second->rollBack();
                }
            }));

            $first->commit();
        } finally {
            if ($first->transactionLevel() > 0) {
                $first->rollBack();
            }
        }

        // After the commit the second proceeds, and its update (the write under test) changes one row.
        payEngineAs($sessions['secondName'], static fn () => app(PayComponentWriter::class)->update($component['id'], ['name' => 'Renamed'], '2031-01-15 00:00:00.000'));

        expect($first->table('pay_components')->where('id', $component['id'])->value('name'))->toBe('Renamed');
    } finally {
        DB::purge('t048_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-80: a structure delete waits on the row a clone holds shared on its source, two replacements of one structure serialise, and the second look sees what committed while a lock was awaited', function () {
    $db = EngineDatabase::engine();
    $tenantName = payEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = payEngineTwoSessions();
        ['first' => $first] = $sessions;
        $structure = payEngineStructure();
        $first->table('salary_structures')->insert($structure);

        $first->beginTransaction();

        try {
            payEngineAs($sessions['firstName'], static fn () => app(SalaryStructureRows::class)->byIdShared($structure['id']));

            payEngineExpectLockWait(static fn () => payEngineAs($sessions['secondName'], static function () use ($structure): void {
                $second = DB::connection('t048_second');
                $second->beginTransaction();

                try {
                    app(SalaryStructureRows::class)->byIdForUpdate($structure['id']);
                } finally {
                    $second->rollBack();
                }
            }));

            $first->commit();
        } finally {
            if ($first->transactionLevel() > 0) {
                $first->rollBack();
            }
        }

        // Two replacements: the structure's exclusive lock is the one serialising point.
        $first->beginTransaction();

        try {
            payEngineAs($sessions['firstName'], static fn () => app(SalaryStructureRows::class)->byIdForUpdate($structure['id']));

            payEngineExpectLockWait(static fn () => payEngineAs($sessions['secondName'], static function () use ($structure): void {
                $second = DB::connection('t048_second');
                $second->beginTransaction();

                try {
                    app(SalaryStructureRows::class)->byIdForUpdate($structure['id']);
                } finally {
                    $second->rollBack();
                }
            }));

            // The snapshot rule: a plain read taken after the lock was awaited sees a row committed meanwhile.
            payEngineAs($sessions['firstName'], static fn () => app(SalaryStructureWriter::class)->touch($structure['id'], '2031-01-16 00:00:00.000'));
            $first->commit();
        } finally {
            if ($first->transactionLevel() > 0) {
                $first->rollBack();
            }
        }

        $seen = payEngineAs($sessions['secondName'], static fn () => app(SalaryStructureRows::class)->byIdUnlocked($structure['id']));

        expect(str_starts_with((string) $seen->updated_at, '2031-01-16'))->toBeTrue();
    } finally {
        DB::purge('t048_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-72, AC-81: two creates under one id, the second insert collides on the primary key after the first commits and the loser answers the winner; two creates with one code under two ids collide on unique (code)', function () {
    $db = EngineDatabase::engine();
    $tenantName = payEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = payEngineTwoSessions();
        ['first' => $first, 'second' => $second] = $sessions;
        $winner = payEngineComponent(['code' => 'MEAL']);

        $first->beginTransaction();

        try {
            payEngineAs($sessions['firstName'], static fn () => app(PayComponentWriter::class)->insert($winner));

            payEngineExpectLockWait(static fn () => payEngineAs($sessions['secondName'], static fn () => app(PayComponentWriter::class)->insert([...$winner, 'code' => 'OTHER'])));

            $first->commit();
        } finally {
            if ($first->transactionLevel() > 0) {
                $first->rollBack();
            }
        }

        $refused = static function (callable $insert): bool {
            try {
                $insert();
            } catch (UniqueConstraintViolationException) {
                return true;
            }

            return false;
        };

        expect($refused(static fn () => payEngineAs('t048_second', static fn () => app(PayComponentWriter::class)->insert([...$winner, 'code' => 'OTHER']))))->toBeTrue()
            ->and($refused(static fn () => payEngineAs('t048_second', static fn () => app(PayComponentWriter::class)->insert(payEngineComponent(['code' => 'MEAL'])))))->toBeTrue()
            ->and($second->table('pay_components')->count())->toBe(1);
    } finally {
        DB::purge('t048_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-24, AC-59: the pages read through unique (code), and the census counts through the three additive indexes', function () {
    $db = EngineDatabase::engine();
    $tenantName = payEngineTenantName();

    $db->recreate($tenantName);

    try {
        $first = payEngineTwoSessions()['first'];
        $plan = static fn (string $sql, array $bindings = []): string => json_encode($first->select('explain '.$sql, $bindings));

        expect($plan('select * from pay_components where deleted_at is null order by code, id limit 51'))->toContain('pay_components_code_unique')
            ->and($plan('select * from salary_structures where deleted_at is null order by code, id limit 51'))->toContain('salary_structures_code_unique')
            ->and($plan('select count(*) from salary_structure_components where component_id = ?', [payEngineId()]))->toContain('salary_structure_components_component_id_index')
            ->and($plan('select count(*) from employee_salary_components where component_id = ?', [payEngineId()]))->toContain('employee_salary_components_component_id_index')
            ->and($plan('select count(*) from employee_salary_assignments where salary_structure_id = ?', [payEngineId()]))->toContain('employee_salary_assignments_salary_structure_id_index');
    } finally {
        DB::purge('t048_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] W-2: touching a structure with the timestamp it already holds reports no changed row on this engine, and the writer accepts it', function () {
    $db = EngineDatabase::engine();
    $tenantName = payEngineTenantName();

    $db->recreate($tenantName);

    try {
        $sessions = payEngineTwoSessions();
        ['first' => $first] = $sessions;
        $structure = payEngineStructure(['updated_at' => '2031-01-15 00:00:00.000']);
        $first->table('salary_structures')->insert($structure);

        // MySQL and MariaDB count changed rows: the same value reports 0, and the writer must not read that as a failure.
        expect($first->table('salary_structures')->where('id', $structure['id'])->update(['updated_at' => '2031-01-15 00:00:00.000']))->toBe(0);

        payEngineAs($sessions['firstName'], static fn () => app(SalaryStructureWriter::class)->touch($structure['id'], '2031-01-15 00:00:00.000'));

        expect($first->table('salary_structures')->where('id', $structure['id'])->count())->toBe(1);
    } finally {
        DB::purge('t048_second');
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

/*
|--------------------------------------------------------------------------
| T-050 step M6 - the salary writes against a real engine (plan section 7).
| [ENGINE] - NOT VERIFIED while ENGINE_HOLD is set; never run.
|--------------------------------------------------------------------------
|
| Concurrency is one process and two sessions: session 1 runs a handler inside
| an outer transaction, so its locks stay held after the handler's own commit;
| session 2 runs the competing handler and waits out its one second; session 1
| commits and session 2 runs again.
*/

/**
 * An actor holding every payroll key, and employees, written directly (foreign-key checks are off).
 */
function payEngineEmployee(Connection $db, ?string $id = null): string
{
    $id ??= payEngineId();
    $now = now()->format('Y-m-d H:i:s.v');

    $db->table('employees')->insert([
        'id' => $id, 'code' => 'E-'.substr($id, -10), 'user_id' => null, 'first_name' => 'E', 'last_name' => null, 'display_name' => 'E',
        'status' => 'active', 'perm_version' => 1, 'created_at' => $now, 'updated_at' => $now,
    ]);

    return $id;
}

function payEngineActor(Connection $db): string
{
    $actor = payEngineEmployee($db);
    $role = payEngineId();
    $now = now()->format('Y-m-d H:i:s.v');

    $db->table('roles')->insert(['id' => $role, 'key' => 'r-'.substr($role, -10), 'name' => 'r', 'description' => null, 'is_system' => false, 'created_at' => $now, 'updated_at' => $now]);

    foreach (PayrollPermissions::declarations() as $permission) {
        $db->table('permissions')->insertOrIgnore([
            'key' => $permission->key, 'module' => $permission->module, 'group' => $permission->group,
            'description' => $permission->description, 'is_branch_scoped' => $permission->isBranchScoped,
        ]);
        $db->table('role_permissions')->insert(['role_id' => $role, 'permission_key' => $permission->key]);
    }

    $db->table('employee_roles')->insert(['id' => payEngineId(), 'employee_id' => $actor, 'role_id' => $role, 'branch_id' => null, 'granted_by' => null, 'granted_at' => $now]);

    return $actor;
}

/**
 * Run a case on a fresh database, dropped by its exact name afterwards.
 *
 * @param  callable(array{first: Connection, second: Connection, firstName: string, secondName: string}): void  $case
 */
function payEngineCase(callable $case): void
{
    $db = EngineDatabase::engine();
    $tenantName = payEngineTenantName();

    $db->recreate($tenantName);

    try {
        $case(payEngineTwoSessions());
    } finally {
        DB::purge('t048_second');
        $db->drop($tenantName);
    }
}

/**
 * Session 1 runs `$holder` and keeps its locks; session 2's `$waiter` times out on them; session 1 commits and
 * session 2 runs `$waiter` again. The reason is that second run's refusal, or null when it succeeded.
 *
 * @param  array{first: Connection, second: Connection, firstName: string, secondName: string}  $sessions
 * @param  callable(): mixed  $holder
 * @param  callable(): mixed  $waiter
 */
function payEngineRace(array $sessions, callable $holder, callable $waiter): ?string
{
    $sessions['first']->beginTransaction();

    try {
        payEngineAs($sessions['firstName'], $holder);
        payEngineExpectLockWait(static fn () => payEngineAs($sessions['secondName'], $waiter));
        $sessions['first']->commit();
    } finally {
        if ($sessions['first']->transactionLevel() > 0) {
            $sessions['first']->rollBack();
        }
    }

    try {
        payEngineAs($sessions['secondName'], $waiter);
    } catch (PayrollRefused $refusal) {
        return $refusal->reason->value;
    }

    return null;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function payEngineAssign(string $employee, string $actor, array $overrides = []): SalaryAssignmentResult
{
    return app(AssignSalaryHandler::class)->handle(new AssignSalary(array_merge([
        'assignment_id' => payEngineId(), 'employee_id' => $employee, 'effective_from' => '2026-10-01',
        'salary_structure_id' => null, 'basic_salary' => '5000', 'pay_frequency' => 'monthly',
    ], $overrides), $actor));
}

/**
 * @param  array<string, mixed>  $overrides
 */
function payEngineOverride(string $employee, string $component, string $actor, array $overrides = []): SalaryOverrideResult
{
    return app(SetSalaryOverrideHandler::class)->handle(new SetSalaryOverride(array_merge([
        'override_id' => payEngineId(), 'employee_id' => $employee, 'component_id' => $component, 'effective_from' => '2026-10-01', 'amount' => '10',
    ], $overrides), $actor));
}

it('[ENGINE] AC-79: two assignments of one employee serialise on the employee row: two dates, one date, one id', function () {
    payEngineCase(function (array $sessions): void {
        $first = $sessions['first'];
        $actor = payEngineActor($first);

        // A later date first: the earlier one is refused. An earlier date first: both succeed.
        $employee = payEngineEmployee($first);
        expect(payEngineRace($sessions, static fn () => payEngineAssign($employee, $actor, ['effective_from' => '2026-11-01']), static fn () => payEngineAssign($employee, $actor, ['basic_salary' => '6000'])))->toBe('backdated_before_latest');

        $employee = payEngineEmployee($first);
        expect(payEngineRace($sessions, static fn () => payEngineAssign($employee, $actor), static fn () => payEngineAssign($employee, $actor, ['effective_from' => '2026-11-01', 'basic_salary' => '6000'])))->toBeNull()
            ->and($first->table('employee_salary_assignments')->where('employee_id', $employee)->count())->toBe(2);

        $employee = payEngineEmployee($first);
        expect(payEngineRace($sessions, static fn () => payEngineAssign($employee, $actor), static fn () => payEngineAssign($employee, $actor, ['basic_salary' => '6000'])))->toBeNull()
            ->and($first->table('employee_salary_assignments')->where('employee_id', $employee)->orderBy('revision')->pluck('revision')->map(static fn ($r): int => (int) $r)->all())->toBe([1, 2]);

        $employee = payEngineEmployee($first);
        expect(payEngineRace($sessions, static fn () => payEngineAssign($employee, $actor), static fn () => payEngineAssign($employee, $actor)))->toBe('no_change');

        // One id: the loser answers a replay, or a conflict, and never a duplicate-key error.
        foreach (['5000' => null, '6000' => 'idempotency_conflict'] as $basic => $expected) {
            $employee = payEngineEmployee($first);
            $id = payEngineId();

            expect(payEngineRace($sessions, static fn () => payEngineAssign($employee, $actor, ['assignment_id' => $id]), static fn () => payEngineAssign($employee, $actor, ['assignment_id' => $id, 'basic_salary' => (string) $basic])))->toBe($expected)
                ->and($first->table('employee_salary_assignments')->where('employee_id', $employee)->count())->toBe(1);
        }
    });
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-79: two overrides of one (employee, component) key serialise: two dates, one date, one id', function () {
    payEngineCase(function (array $sessions): void {
        $first = $sessions['first'];
        $actor = payEngineActor($first);
        $component = payEngineComponent();
        $first->table('pay_components')->insert($component);
        $componentId = (string) $component['id'];

        $employee = payEngineEmployee($first);
        expect(payEngineRace($sessions, static fn () => payEngineOverride($employee, $componentId, $actor, ['effective_from' => '2026-11-01']), static fn () => payEngineOverride($employee, $componentId, $actor, ['amount' => '20'])))->toBe('backdated_before_latest');

        $employee = payEngineEmployee($first);
        expect(payEngineRace($sessions, static fn () => payEngineOverride($employee, $componentId, $actor), static fn () => payEngineOverride($employee, $componentId, $actor, ['amount' => '20'])))->toBeNull()
            ->and($first->table('employee_salary_components')->where('employee_id', $employee)->orderBy('revision')->pluck('revision')->map(static fn ($r): int => (int) $r)->all())->toBe([1, 2]);

        $employee = payEngineEmployee($first);
        expect(payEngineRace($sessions, static fn () => payEngineOverride($employee, $componentId, $actor), static fn () => payEngineOverride($employee, $componentId, $actor)))->toBe('no_change');

        foreach (['10' => null, '20' => 'idempotency_conflict'] as $amount => $expected) {
            $employee = payEngineEmployee($first);
            $id = payEngineId();

            expect(payEngineRace($sessions, static fn () => payEngineOverride($employee, $componentId, $actor, ['override_id' => $id]), static fn () => payEngineOverride($employee, $componentId, $actor, ['override_id' => $id, 'amount' => (string) $amount])))->toBe($expected)
                ->and($first->table('employee_salary_components')->where('employee_id', $employee)->count())->toBe(1);
        }
    });
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-80: an assignment and a replacement, deletion or deactivation of its structure serialise in both orders', function () {
    payEngineCase(function (array $sessions): void {
        $first = $sessions['first'];
        $actor = payEngineActor($first);

        $replace = static fn (string $id) => app(ReplaceStructureLinesHandler::class)->handle(new ReplaceStructureLines(['structure_id' => $id, 'lines' => []], $actor));
        $delete = static fn (string $id) => app(DeleteSalaryStructureHandler::class)->handle(new DeleteSalaryStructure($id, $actor));
        $deactivate = static fn (string $id) => app(DeactivateSalaryStructureHandler::class)->handle(new DeactivateSalaryStructure($id, $actor));

        // [the change, what it answers after an assignment won, what the assignment answers after the change won]
        foreach ([[$replace, 'in_use', null], [$delete, 'in_use', 'structure_not_found'], [$deactivate, null, 'structure_inactive']] as [$change, $afterAssign, $afterChange]) {
            foreach ([true, false] as $assignFirst) {
                $structure = payEngineStructure();
                $first->table('salary_structures')->insert($structure);
                $id = (string) $structure['id'];
                $employee = payEngineEmployee($first);
                $assign = static fn () => payEngineAssign($employee, $actor, ['salary_structure_id' => $id]);
                $apply = static fn () => $change($id);

                expect($assignFirst ? payEngineRace($sessions, $assign, $apply) : payEngineRace($sessions, $apply, $assign))->toBe($assignFirst ? $afterAssign : $afterChange);
            }
        }
    });
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-80: an override and a method change, deletion or deactivation of its component serialise in both orders', function () {
    payEngineCase(function (array $sessions): void {
        $first = $sessions['first'];
        $actor = payEngineActor($first);

        $method = static fn (string $id) => app(UpdatePayComponentHandler::class)->handle(new UpdatePayComponent($id, ['calculation' => 'percent_of_basic'], $actor));
        $delete = static fn (string $id) => app(DeletePayComponentHandler::class)->handle(new DeletePayComponent($id, $actor));
        $deactivate = static fn (string $id) => app(DeactivatePayComponentHandler::class)->handle(new DeactivatePayComponent($id, $actor));

        foreach ([[$method, 'field_immutable', 'value_mismatch'], [$delete, 'in_use', 'component_not_found'], [$deactivate, null, 'component_inactive']] as [$change, $afterOverride, $afterChange]) {
            foreach ([true, false] as $overrideFirst) {
                $component = payEngineComponent();
                $first->table('pay_components')->insert($component);
                $id = (string) $component['id'];
                $employee = payEngineEmployee($first);
                $override = static fn () => payEngineOverride($employee, $id, $actor);
                $apply = static fn () => $change($id);

                expect($overrideFirst ? payEngineRace($sessions, $override, $apply) : payEngineRace($sessions, $apply, $override))->toBe($overrideFirst ? $afterOverride : $afterChange);
            }
        }
    });
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] Ruling 6: a revision taken by a session without the employee lock is retried once; a second collision is the sanitized unique violation', function () {
    payEngineCase(function (array $sessions): void {
        ['first' => $first, 'second' => $second] = $sessions;
        $actor = payEngineActor($first);

        // The pay-lock question is asked between the latest-row read and the insert: the other session writes there.
        $interloper = static fn (int $times): PayLock => new class($second, $times) implements PayLock
        {
            public function __construct(private readonly Connection $other, private int $times) {}

            public function isLocked(string $employeeId, string $date): bool
            {
                if ($this->times > 0) {
                    $this->times--;
                    $revision = 1 + (int) $this->other->table('employee_salary_assignments')->where('employee_id', $employeeId)->max('revision');
                    $this->other->table('employee_salary_assignments')->insert([
                        'id' => Str::upper(Str::ulid()), 'employee_id' => $employeeId, 'effective_from' => $date, 'revision' => $revision,
                        'salary_structure_id' => null, 'basic_salary' => '1.0000', 'pay_frequency' => 'monthly', 'reason' => null,
                        'created_by' => Str::upper(Str::ulid()), 'created_at' => now()->format('Y-m-d H:i:s.v'),
                    ]);
                }

                return false;
            }
        };

        $employee = payEngineEmployee($first);
        app()->instance(PayLock::class, $interloper(1));

        expect(payEngineAs($sessions['firstName'], static fn () => payEngineAssign($employee, $actor))->view->revision)->toBe(2);

        $employee = payEngineEmployee($first);
        app()->instance(PayLock::class, $interloper(2));

        expect(static fn () => payEngineAs($sessions['firstName'], static fn () => payEngineAssign($employee, $actor)))->toThrow(UniqueConstraintViolationException::class);
    });
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] Ruling 2: an HR lock of two employees and a payroll lock of the same two, named in opposite orders, serialise without a deadlock', function () {
    payEngineCase(function (array $sessions): void {
        $first = $sessions['first'];
        $low = payEngineEmployee($first, '0'.substr(payEngineId(), 1));
        $high = payEngineEmployee($first, '1'.substr(payEngineId(), 1));
        $leave = static fn () => DB::connection((string) config('tenancy.connection'))->transaction(static fn () => app(EmployeeLocks::class)->lockEach([$high, $low]));
        $pay = static fn () => DB::connection((string) config('tenancy.connection'))->transaction(static fn () => app(EmployeeRowLocks::class)->lock($low, [$high]));

        expect(payEngineRace($sessions, $leave, $pay))->toBeNull()
            ->and(payEngineRace($sessions, $pay, $leave))->toBeNull();
    });
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-59: the latest-row, in-force and page statements read through the two unique keys on this engine', function () {
    payEngineCase(function (array $sessions): void {
        $first = $sessions['first'];
        // A few hundred rows over several employees, so the optimiser has a choice to make (foreign keys are off).
        $employees = array_map(static fn (): string => payEngineId(), range(1, 6));
        $components = [];

        foreach (range(1, 3) as $unused) {
            $row = payEngineComponent();
            $first->table('pay_components')->insert($row);
            $components[] = (string) $row['id'];
        }

        $at = now()->format('Y-m-d H:i:s.v');

        foreach ($employees as $each) {
            foreach (range(0, 59) as $month) {
                $row = [
                    'id' => payEngineId(), 'employee_id' => $each, 'effective_from' => sprintf('%d-%02d-01', 2022 + intdiv($month, 12), 1 + $month % 12),
                    'revision' => 1, 'reason' => null, 'created_by' => $each, 'created_at' => $at,
                ];
                $first->table('employee_salary_assignments')->insert([...$row, 'salary_structure_id' => null, 'basic_salary' => '1.0000', 'pay_frequency' => 'monthly']);
                $first->table('employee_salary_components')->insert([...$row, 'id' => payEngineId(), 'component_id' => $components[$month % 3], 'amount' => '1.0000', 'percent' => null]);
            }
        }

        $first->statement('analyze table employee_salary_assignments, employee_salary_components');
        $employee = $employees[0];
        $component = $components[0];

        /** @return list<array<string, mixed>> every plan row of every statement the read issues */
        $plans = static function (callable $read) use ($first, $sessions): array {
            $first->flushQueryLog();
            $first->enableQueryLog();
            payEngineAs($sessions['firstName'], $read);
            $log = $first->getQueryLog();
            $first->disableQueryLog();

            expect($log)->not->toBe([]);

            $rows = [];

            foreach ($log as $entry) {
                foreach ($first->select('explain '.$entry['query'], $entry['bindings']) as $row) {
                    $rows[] = (array) $row;
                }
            }

            return $rows;
        };

        // The history table's own rows, `n` being its alias in the sub-queries: the index used is in `key` (not
        // `possible_keys`), and it is the unique key or the index on the same leading columns.
        $check = static function (array $rows, string $table, array $keys): void {
            $history = array_values(array_filter($rows, static fn (array $row): bool => in_array($row['table'], [$table, 'n'], true)));

            expect($history)->not->toBe([]);

            foreach ($history as $row) {
                expect($row['key'])->toBeIn($keys, (string) json_encode($row))
                    ->and($row['type'])->not->toBe('ALL');
            }
        };

        foreach ([
            static fn () => app(SalaryAssignmentRows::class)->latestUnlocked($employee),
            static fn () => app(SalaryAssignmentRows::class)->inForceUnlocked($employee, '2026-10-01'),
            static fn () => app(SalaryAssignmentRows::class)->pageUnlocked($employee, null, null, 51, null),
        ] as $read) {
            $check($plans($read), 'employee_salary_assignments', ['esa_employee_date_revision_unique', 'employee_salary_assignments_employee_id_effective_from_index']);
        }

        foreach ([
            static fn () => app(SalaryOverrideRows::class)->latestOfKeyUnlocked($employee, $component),
            static fn () => app(SalaryOverrideRows::class)->inForceWithComponentsUnlocked($employee, '2026-10-01'),
            static fn () => app(SalaryOverrideRows::class)->pageUnlocked($employee, null, null, null, 51, null),
        ] as $read) {
            $check($plans($read), 'employee_salary_components', ['esc_employee_component_date_revision_unique', 'esc_employee_component_date_index']);
        }
    });
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-56, AC-59: a stored basic of 99999999999999.9999 is refused naming basic at two places and returned at four, and dates compare and return as Y-m-d', function () {
    payEngineCase(function (array $sessions): void {
        $first = $sessions['first'];
        $actor = payEngineActor($first);
        $employee = payEngineEmployee($first);

        foreach (['2026-01-31' => '1.0000', '2026-02-01' => '99999999999999.9999'] as $from => $basic) {
            $first->table('employee_salary_assignments')->insert([
                'id' => payEngineId(), 'employee_id' => $employee, 'effective_from' => $from, 'revision' => 1, 'salary_structure_id' => null,
                'basic_salary' => $basic, 'pay_frequency' => 'monthly', 'reason' => null, 'created_by' => $actor, 'created_at' => now()->format('Y-m-d H:i:s.v'),
            ]);
        }

        payEngineAs($sessions['firstName'], static function () use ($employee, $actor): void {
            app(SettingsRegistrySync::class)->sync();
            $places = static fn (int $value) => app(SetSettingHandler::class)->handle(new SetSetting(['key' => 'payroll.rounding_places', 'scope_type' => 'company', 'scope_id' => null, 'value' => $value], $actor));
            $calculate = static fn (string $date) => app(CalculateSalaryHandler::class)->handle(new CalculateSalary(['employee_id' => $employee, 'date' => $date], $actor));

            $places(2);
            $refused = null;

            try {
                $calculate('2026-02-01');
            } catch (PayrollRefused $refusal) {
                $refused = [$refusal->reason->value, $refusal->field];
            }

            expect($refused)->toBe(['amount_too_large', 'basic'])
                ->and($calculate('2026-01-31')->basic)->toBe('1.0000');

            $places(4);

            expect($calculate('2026-02-01')->basic)->toBe('99999999999999.9999');
            expect(app(SalaryAssignmentRows::class)->inForceUnlocked($employee, '2026-01-31'))->toHaveProperty('effective_from', '2026-01-31');
        });
    });
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');
