<?php

use Flexipos\Payroll\Components\PayComponentRows;
use Flexipos\Payroll\Components\PayComponentWriter;
use Flexipos\Payroll\Structures\SalaryStructureRows;
use Flexipos\Payroll\Structures\SalaryStructureWriter;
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
