<?php

namespace Flexipos\Hr\Tests\Attendance\Schema;

use Flexipos\Hr\Attendance\Rules\LeaveQuantity;
use Flexipos\Kernel\Schema\Support\SourceRules;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

uses(TestCase::class);

/*
|--------------------------------------------------------------------------
| The leave link and the two leave quantities on `attendance_days` (T-045
| plan step 1; AC-1, AC-2, AC-3 contract file, AC-4, AC-5 schema half)
|--------------------------------------------------------------------------
|
| The stand-in halves, on a SQLite connection with foreign keys on. The two
| files are version 118 (expand) and version 119 (contract) on main (94 and 95 on
| their own branch). The prior tree is
| every migration but the two `2026_11_30_0045` files, copied to a scratch
| directory so that the T-045 files are the only difference, and cleaned in a
| `finally`. No lengths are asserted on the stand-in: SQLite reports bare
| types, the widths are read from the files' source and the `information_schema`
| halves are `[ENGINE]` (step 13, held).
*/

function alSchemaConnection(): string
{
    return 'al_schema_stand_in';
}

function alSchemaConfigure(): void
{
    config()->set('database.connections.'.alSchemaConnection(), [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
        'foreign_key_constraints' => true,
    ]);

    DB::purge(alSchemaConnection());
}

function alSchemaDirectory(): string
{
    return base_path((string) config('schema.tenant_migration_path'));
}

/** The two T-045 files, by name. */
function alSchemaExpandFile(): string
{
    return '2026_11_30_004501_add_leave_columns_to_attendance_days_table';
}

function alSchemaContractFile(): string
{
    return '2026_11_30_004502_add_attendance_day_leave_request_foreign_key';
}

/**
 * A scratch copy of the shipped tree without the named migrations.
 *
 * @param  list<string>  $without  migration names, no extension
 */
function alSchemaScratchTree(array $without): string
{
    $scratch = sys_get_temp_dir().'/t045a_tree_'.bin2hex(random_bytes(4));
    mkdir($scratch);

    foreach ((array) glob(alSchemaDirectory().'/*.php') as $file) {
        if (! in_array(basename((string) $file, '.php'), $without, true)) {
            copy((string) $file, $scratch.'/'.basename((string) $file));
        }
    }

    return $scratch;
}

function alSchemaRemoveTree(string $scratch): void
{
    foreach ((array) glob($scratch.'/*') as $file) {
        unlink((string) $file);
    }

    rmdir($scratch);
}

function alSchemaMigrate(string $path): int
{
    return Artisan::call('migrate', [
        '--database' => alSchemaConnection(), '--path' => $path, '--realpath' => true, '--force' => true,
    ]);
}

/** @return list<string> */
function alSchemaColumns(string $table): array
{
    $names = array_column(Schema::connection(alSchemaConnection())->getColumns($table), 'name');
    sort($names);

    return $names;
}

/** @return list<string> */
function alSchemaTables(): array
{
    $names = array_column(Schema::connection(alSchemaConnection())->getTables(), 'name');
    $names = array_values(array_filter($names, static fn (string $name): bool => $name !== 'migrations'));
    sort($names);

    return $names;
}

/**
 * Every table's sorted column list.
 *
 * @return array<string, list<string>>
 */
function alSchemaListing(): array
{
    $listing = [];

    foreach (alSchemaTables() as $table) {
        $listing[$table] = alSchemaColumns($table);
    }

    return $listing;
}

/**
 * The tables whose column lists differ, with what was added and what is missing.
 *
 * @param  array<string, list<string>>  $expected
 * @param  array<string, list<string>>  $actual
 * @return array<string, array{extra: list<string>, missing: list<string>}>
 */
function alSchemaListingDifferences(array $expected, array $actual): array
{
    $differences = [];

    foreach (array_unique([...array_keys($expected), ...array_keys($actual)]) as $table) {
        $extra = array_values(array_diff($actual[$table] ?? [], $expected[$table] ?? []));
        $missing = array_values(array_diff($expected[$table] ?? [], $actual[$table] ?? []));

        if ($extra !== [] || $missing !== []) {
            $differences[$table] = ['extra' => $extra, 'missing' => $missing];
        }
    }

    return $differences;
}

function alSchemaNow(): string
{
    return '2026-11-30 00:00:00.000';
}

function alSchemaId(string $seed): string
{
    return str_pad($seed, 26, 'x');
}

/**
 * Rows in every table the prior tree has that the T-045 files could disturb: employees, a branch, a shift
 * and its assignment, punches, three day rows (an `absent` row over an approved request, a locked row, a row
 * with an overtime record), a leave type, requests, their counted dates and ledger entries.
 *
 * @return array{request: string, approved_date: string, days: array<string, string>}
 */
function alSchemaSeedPriorTree(): array
{
    $db = DB::connection(alSchemaConnection());
    $now = alSchemaNow();

    foreach (['e1', 'e2'] as $seed) {
        $db->table('employees')->insert([
            'id' => alSchemaId($seed), 'code' => strtoupper($seed), 'first_name' => $seed, 'display_name' => $seed,
            'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    $db->table('branches')->insert([
        'id' => alSchemaId('br1'), 'code' => 'BR1', 'name' => 'br1', 'timezone' => 'Asia/Colombo',
        'currency' => 'LKR', 'created_at' => $now, 'updated_at' => $now,
    ]);
    $db->table('shifts')->insert([
        'id' => alSchemaId('sh1'), 'code' => 'S1', 'name' => 'Shift S1', 'start_time' => '09:00:00',
        'end_time' => '17:00:00', 'crosses_midnight' => false, 'break_minutes' => 0, 'grace_minutes' => 10,
        'half_day_hours' => '4.0000', 'full_day_hours' => '8.0000', 'created_at' => $now, 'updated_at' => $now,
    ]);
    $db->table('shift_assignments')->insert([
        'id' => alSchemaId('as1'), 'employee_id' => alSchemaId('e1'), 'shift_id' => alSchemaId('sh1'),
        'effective_from' => '2026-03-02', 'weekdays' => '[1,2,3,4,5]', 'created_at' => $now, 'updated_at' => $now,
    ]);

    foreach (['clock_in' => '2026-12-07 03:30:00.000', 'clock_out' => '2026-12-07 11:30:00.000'] as $type => $at) {
        $db->table('attendance_records')->insert([
            'id' => alSchemaId('rec'.$type), 'employee_id' => alSchemaId('e1'), 'branch_id' => alSchemaId('br1'),
            'type' => $type, 'punched_at' => $at, 'business_date' => '2026-12-07', 'source' => 'web',
            'time_source' => 'server', 'created_at' => $now,
        ]);
    }

    $db->table('leave_types')->insert([
        'id' => alSchemaId('lt1'), 'code' => 'ANNUAL', 'name' => 'Annual', 'is_paid' => true,
        'requires_balance' => false, 'counts_as' => 'working_day', 'allows_half_day' => true,
        'allows_negative_balance' => false, 'created_at' => $now, 'updated_at' => $now,
    ]);
    $db->table('leave_requests')->insert([
        'id' => alSchemaId('rq1'), 'employee_id' => alSchemaId('e1'), 'leave_type_id' => alSchemaId('lt1'),
        'branch_id' => alSchemaId('br1'), 'period_year' => 2026, 'from_date' => '2026-12-08', 'to_date' => '2026-12-08',
        'days' => '1.0000', 'is_half_day' => false, 'status' => 'approved', 'requested_by' => alSchemaId('e1'),
        'created_at' => $now, 'updated_at' => $now,
    ]);
    $db->table('leave_request_days')->insert([
        'leave_request_id' => alSchemaId('rq1'), 'leave_date' => '2026-12-08', 'employee_id' => alSchemaId('e1'),
        'quantity' => '1.0000',
    ]);
    $db->table('leave_ledger_entries')->insert([
        'id' => alSchemaId('lg1'), 'employee_id' => alSchemaId('e1'), 'leave_type_id' => alSchemaId('lt1'),
        'period_year' => 2026, 'kind' => 'take', 'days' => '-1.0000', 'request_id' => alSchemaId('rq1'),
        'created_by' => alSchemaId('e2'), 'created_at' => $now,
    ]);

    $day = static fn (string $seed, string $date, array $extra = []): array => array_merge([
        'id' => alSchemaId($seed), 'employee_id' => alSchemaId('e1'), 'business_date' => $date, 'shift_id' => alSchemaId('sh1'),
        'worked_minutes' => 0, 'break_minutes' => 0, 'late_minutes' => 0, 'early_leave_minutes' => 0,
        'overtime_minutes' => 0, 'status' => 'absent', 'recalculated_at' => $now,
    ], $extra);

    $db->table('attendance_days')->insert($day('dayabsent', '2026-12-08'));
    $db->table('attendance_days')->insert($day('daylocked', '2026-12-09', [
        'is_locked' => true, 'locked_at' => $now, 'locked_ref' => 'PAY-1',
    ]));
    $db->table('attendance_days')->insert($day('dayovertime', '2026-12-07', [
        'worked_minutes' => 600, 'overtime_minutes' => 120, 'status' => 'present',
    ]));
    $db->table('overtime_records')->insert([
        'id' => alSchemaId('ot1'), 'employee_id' => alSchemaId('e1'), 'business_date' => '2026-12-07',
        'attendance_day_id' => alSchemaId('dayovertime'), 'branch_id' => alSchemaId('br1'), 'minutes' => 120,
        'rate_multiplier' => '1.5000', 'type' => 'normal', 'status' => 'pending', 'created_at' => $now, 'updated_at' => $now,
    ]);

    return [
        'request' => alSchemaId('rq1'),
        'approved_date' => '2026-12-08',
        'days' => ['absent' => alSchemaId('dayabsent'), 'locked' => alSchemaId('daylocked'), 'overtime' => alSchemaId('dayovertime')],
    ];
}

/**
 * A hash of every row of every table, over the columns it had before: so a column the files add cannot disturb it.
 *
 * @param  array<string, list<string>>  $columns  the columns each table had before
 * @return array<string, string>
 */
function alSchemaHashes(array $columns): array
{
    $hashes = [];

    foreach ($columns as $table => $names) {
        $rows = array_map(
            static fn (object $row): string => (string) json_encode($row),
            DB::connection(alSchemaConnection())->table($table)->select($names)->get()->all()
        );
        sort($rows);

        $hashes[$table] = count($rows).':'.hash('sha256', implode("\n", $rows));
    }

    return $hashes;
}

it('gives attendance_days exactly the three new columns and changes no other table (AC-1)', function () {
    alSchemaConfigure();
    $scratch = alSchemaScratchTree([alSchemaExpandFile(), alSchemaContractFile()]);

    try {
        expect(alSchemaMigrate($scratch))->toBe(0);
        $prior = alSchemaListing();

        expect(alSchemaMigrate(alSchemaDirectory()))->toBe(0);
        $after = alSchemaListing();
    } finally {
        alSchemaRemoveTree($scratch);
    }

    // Liveness: the listing covers the tables the criterion names, and is not an empty read.
    foreach (['attendance_days', 'attendance_records', 'attendance_record_voids', 'attendance_corrections', 'overtime_records', 'shifts', 'shift_assignments', 'employees', 'employee_profiles', 'branches', 'settings', 'leave_types', 'leave_requests', 'leave_request_days', 'leave_ledger_entries', 'leave_balances'] as $table) {
        expect($prior)->toHaveKey($table);
    }

    // Exactly one table differs, by exactly these three columns; no table is added.
    expect(array_keys($after))->toBe(array_keys($prior))
        ->and(alSchemaListingDifferences($prior, $after))->toBe([
            'attendance_days' => ['extra' => ['leave_paid_quantity', 'leave_request_id', 'leave_unpaid_quantity'], 'missing' => []],
        ]);

    // The exact list and nullability of the day table.
    expect($after['attendance_days'])->toBe([
        'break_minutes', 'business_date', 'early_leave_minutes', 'employee_id', 'first_in', 'id', 'is_locked',
        'last_out', 'late_minutes', 'leave_paid_quantity', 'leave_request_id', 'leave_unpaid_quantity', 'locked_at',
        'locked_ref', 'needs_review', 'overtime_minutes', 'recalculated_at', 'review_reason', 'shift_id', 'status',
        'worked_minutes',
    ]);

    $nullable = array_column(
        array_filter(Schema::connection(alSchemaConnection())->getColumns('attendance_days'), static fn (array $column): bool => $column['nullable']),
        'name'
    );
    sort($nullable);

    expect($nullable)->toBe(['first_in', 'last_out', 'leave_request_id', 'locked_at', 'locked_ref', 'review_reason', 'shift_id']);
});

it('reports one extra and one missing column in the listing check (AC-1 control)', function () {
    alSchemaConfigure();
    $scratch = alSchemaScratchTree([alSchemaExpandFile(), alSchemaContractFile()]);

    try {
        expect(alSchemaMigrate($scratch))->toBe(0);
        $prior = alSchemaListing();
        expect(alSchemaMigrate(alSchemaDirectory()))->toBe(0);
    } finally {
        alSchemaRemoveTree($scratch);
    }

    // The same listing, taken after one extra column on one table and one column dropped from another.
    $connection = DB::connection(alSchemaConnection());
    Schema::connection(alSchemaConnection())->table('shifts', function ($table) {
        $table->string('colour', 10)->nullable();
    });
    $connection->statement('alter table "settings" drop column "updated_at"');

    expect(alSchemaListingDifferences($prior, alSchemaListing()))->toBe([
        'attendance_days' => ['extra' => ['leave_paid_quantity', 'leave_request_id', 'leave_unpaid_quantity'], 'missing' => []],
        'settings' => ['extra' => [], 'missing' => ['updated_at']],
        'shifts' => ['extra' => ['colour'], 'missing' => []],
    ]);
});

it('refuses a day naming an unknown request, accepts a real one, and refuses deleting a request a day names (AC-2)', function () {
    alSchemaConfigure();
    expect(alSchemaMigrate(alSchemaDirectory()))->toBe(0);

    $db = DB::connection(alSchemaConnection());
    $now = alSchemaNow();
    $db->table('employees')->insert(['id' => alSchemaId('e1'), 'code' => 'E1', 'first_name' => 'e1', 'display_name' => 'e1', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
    $db->table('branches')->insert(['id' => alSchemaId('br1'), 'code' => 'BR1', 'name' => 'br1', 'timezone' => 'Asia/Colombo', 'currency' => 'LKR', 'created_at' => $now, 'updated_at' => $now]);
    $db->table('leave_types')->insert(['id' => alSchemaId('lt1'), 'code' => 'ANNUAL', 'name' => 'Annual', 'is_paid' => true, 'requires_balance' => false, 'counts_as' => 'working_day', 'allows_half_day' => true, 'allows_negative_balance' => false, 'created_at' => $now, 'updated_at' => $now]);
    $db->table('leave_requests')->insert([
        'id' => alSchemaId('rq1'), 'employee_id' => alSchemaId('e1'), 'leave_type_id' => alSchemaId('lt1'), 'branch_id' => alSchemaId('br1'),
        'period_year' => 2026, 'from_date' => '2026-12-08', 'to_date' => '2026-12-08', 'days' => '1.0000', 'is_half_day' => false,
        'status' => 'approved', 'requested_by' => alSchemaId('e1'), 'created_at' => $now, 'updated_at' => $now,
    ]);

    $day = static fn (string $seed, string $date, ?string $request): array => [
        'id' => alSchemaId($seed), 'employee_id' => alSchemaId('e1'), 'business_date' => $date, 'worked_minutes' => 0,
        'break_minutes' => 0, 'late_minutes' => 0, 'early_leave_minutes' => 0, 'overtime_minutes' => 0,
        'status' => 'on_leave', 'recalculated_at' => $now, 'leave_request_id' => $request,
        'leave_paid_quantity' => '1.0000', 'leave_unpaid_quantity' => '0.0000',
    ];

    // An unknown request is refused with a foreign-key failure; the twin naming a real one is accepted.
    expect(fn () => $db->table('attendance_days')->insert($day('d1', '2026-12-08', alSchemaId('ghost'))))->toThrow(QueryException::class);
    $db->table('attendance_days')->insert($day('d2', '2026-12-08', alSchemaId('rq1')));

    expect($db->table('attendance_days')->where('leave_request_id', alSchemaId('rq1'))->count())->toBe(1);

    // A day with no link at all is still valid (the column is nullable).
    $db->table('attendance_days')->insert($day('d3', '2026-12-09', null));

    // Deleting a request a day names is refused; the same request unreferenced deletes.
    expect(fn () => $db->table('leave_requests')->where('id', alSchemaId('rq1'))->delete())->toThrow(QueryException::class);

    $db->table('attendance_days')->where('id', alSchemaId('d2'))->delete();

    expect($db->table('leave_requests')->where('id', alSchemaId('rq1'))->delete())->toBe(1);
});

it('declares the quantities DECIMAL(18,4) with a zero default and builds the link through the kernel helper (AC-2)', function () {
    $code = SourceRules::codeOnly((string) file_get_contents(alSchemaDirectory().'/'.alSchemaExpandFile().'.php'));

    foreach (["decimal('leave_paid_quantity', 18, 4)->default(0)", "decimal('leave_unpaid_quantity', 18, 4)->default(0)", "IdentifierColumn::nullable(\$table, 'leave_request_id')", "index('leave_request_id')"] as $needle) {
        expect($code)->toContain($needle);
    }

    // The link is not declared by hand: no string() or char() call names it, so its type, charset and collation come from the helper.
    foreach (["string('leave_request_id'", "char('leave_request_id'"] as $needle) {
        expect($code)->not->toContain($needle);
    }

    // On the stand-in the new columns read as numbers with a zero default, and the link as text.
    alSchemaConfigure();
    expect(alSchemaMigrate(alSchemaDirectory()))->toBe(0);

    $columns = [];

    foreach (Schema::connection(alSchemaConnection())->getColumns('attendance_days') as $column) {
        $columns[$column['name']] = $column;
    }

    expect($columns['leave_paid_quantity']['type_name'])->toBe('numeric')
        ->and($columns['leave_unpaid_quantity']['type_name'])->toBe('numeric')
        ->and(trim((string) $columns['leave_paid_quantity']['default'], "'"))->toBe('0')
        ->and(trim((string) $columns['leave_unpaid_quantity']['default'], "'"))->toBe('0')
        ->and($columns['leave_request_id']['type_name'])->toBe('varchar');
});

it('refuses the key with the table, the column and the count when a dangling link exists, and adds it once the link is cleared (AC-3 contract file)', function () {
    alSchemaConfigure();
    $scratch = alSchemaScratchTree([alSchemaContractFile()]);

    try {
        // Through the expand file only: the column exists, the key does not, so a dangling value can be stored.
        expect(alSchemaMigrate($scratch))->toBe(0);
        $fixture = alSchemaSeedPriorTree();
        $db = DB::connection(alSchemaConnection());
        $db->table('attendance_days')->where('id', $fixture['days']['absent'])->update(['leave_request_id' => alSchemaId('ghost')]);
        $db->table('attendance_days')->where('id', $fixture['days']['locked'])->update(['leave_request_id' => alSchemaId('ghost2')]);

        $message = null;

        try {
            alSchemaMigrate(alSchemaDirectory());
        } catch (RuntimeException $exception) {
            $message = $exception->getMessage();
        }

        // The table, the column and the number only; never an id.
        expect($message)->not->toBeNull()
            ->and((string) $message)->toContain('attendance_days.leave_request_id: 2 row(s)')
            ->and((string) $message)->toContain('Nothing was changed');

        foreach ([alSchemaId('ghost'), alSchemaId('ghost2'), $fixture['days']['absent']] as $needle) {
            expect((string) $message)->not->toContain($needle);
        }

        // Nothing changed: the key is absent, both values are still there, and the file is not recorded as run.
        expect(Schema::connection(alSchemaConnection())->getForeignKeys('attendance_days'))->toHaveCount(2)
            ->and($db->table('attendance_days')->whereNotNull('leave_request_id')->count())->toBe(2)
            ->and($db->table('migrations')->where('migration', alSchemaContractFile())->count())->toBe(0);

        // Control: the same fixture with the dangling values removed succeeds, and now refuses the same insert.
        $db->table('attendance_days')->whereNotNull('leave_request_id')->update(['leave_request_id' => null]);

        expect(alSchemaMigrate(alSchemaDirectory()))->toBe(0)
            ->and(Schema::connection(alSchemaConnection())->getForeignKeys('attendance_days'))->toHaveCount(3)
            ->and(fn () => $db->table('attendance_days')->where('id', $fixture['days']['absent'])->update(['leave_request_id' => alSchemaId('ghost')]))->toThrow(QueryException::class);
    } finally {
        alSchemaRemoveTree($scratch);
    }
});

it('does nothing when the key is already present, and a second run applies nothing (AC-3 contract file)', function () {
    alSchemaConfigure();
    expect(alSchemaMigrate(alSchemaDirectory()))->toBe(0);

    $db = DB::connection(alSchemaConnection());
    $keysOn = static fn (): array => array_values(array_filter(
        Schema::connection(alSchemaConnection())->getForeignKeys('attendance_days'),
        static fn (array $key): bool => $key['columns'] === ['leave_request_id']
    ));

    expect($keysOn())->toHaveCount(1);

    // The runner forgets the contract file ran; the file finds its key and reports no error.
    $db->table('migrations')->where('migration', alSchemaContractFile())->delete();

    expect(alSchemaMigrate(alSchemaDirectory()))->toBe(0)
        ->and($keysOn())->toHaveCount(1)
        ->and($db->table('migrations')->where('migration', alSchemaContractFile())->count())->toBe(1);

    // A second run applies nothing.
    $before = $db->table('migrations')->count();

    expect(alSchemaMigrate(alSchemaDirectory()))->toBe(0)
        ->and($db->table('migrations')->count())->toBe($before)
        ->and($keysOn())->toHaveCount(1);
});

it('keeps every existing row and value, creates and deletes none, and reads old days as no link and zero (AC-4)', function () {
    alSchemaConfigure();
    $scratch = alSchemaScratchTree([alSchemaExpandFile(), alSchemaContractFile()]);

    try {
        expect(alSchemaMigrate($scratch))->toBe(0);
        $fixture = alSchemaSeedPriorTree();
        $columns = alSchemaListing();
        $before = alSchemaHashes($columns);

        // Liveness: the seed reached the tables the criterion names, the day table and its referrer included.
        $db = DB::connection(alSchemaConnection());

        foreach (['attendance_days' => 3, 'overtime_records' => 1, 'leave_requests' => 1, 'leave_request_days' => 1, 'leave_ledger_entries' => 1, 'attendance_records' => 2, 'employees' => 2] as $table => $count) {
            expect($db->table($table)->count())->toBe($count);
        }

        // The whole tree: the overtime table references the day table, which the contract file's key rebuilds on the stand-in.
        expect(alSchemaMigrate(alSchemaDirectory()))->toBe(0);

        expect(alSchemaHashes($columns))->toBe($before);

        // Every old day row reads no link and zero for both quantities, the locked one and the one with overtime included.
        $days = $db->table('attendance_days')->orderBy('business_date')->get();

        expect($days)->toHaveCount(3);

        foreach ($days as $row) {
            expect($row->leave_request_id)->toBeNull()
                ->and(LeaveQuantity::ofUnits(LeaveQuantity::unitsOf($row->leave_paid_quantity)))->toBe('0.0000')
                ->and(LeaveQuantity::ofUnits(LeaveQuantity::unitsOf($row->leave_unpaid_quantity)))->toBe('0.0000');
        }

        // The overtime record still names its day, and the foreign keys still hold afterwards.
        expect($db->table('overtime_records')->where('attendance_day_id', $fixture['days']['overtime'])->count())->toBe(1)
            ->and($db->select('pragma foreign_key_check'))->toBe([]);

        // A second run applies nothing: the runner's count of recorded files and every hash are unchanged.
        $migrations = $db->table('migrations')->count();

        expect(alSchemaMigrate(alSchemaDirectory()))->toBe(0)
            ->and($db->table('migrations')->count())->toBe($migrations)
            ->and(alSchemaHashes($columns))->toBe($before);
    } finally {
        alSchemaRemoveTree($scratch);
    }
});

it('names no tenant, holiday, leave type, reason or note column, and no such token in the two files (AC-5 schema half)', function () {
    alSchemaConfigure();
    expect(alSchemaMigrate(alSchemaDirectory()))->toBe(0);

    $columns = alSchemaColumns('attendance_days');

    expect($columns)->not->toBe([]);

    $tokens = ['tenant_id', 'holiday_id', 'leave_type_id', 'leave_type_code', 'reason', 'note'];

    foreach ($tokens as $token) {
        // The day table has one reason column of its own (`review_reason`, T-041); no column is the bare token.
        expect($columns)->not->toContain($token);
    }

    // Control: the check bites on a name that is present.
    expect($columns)->toContain('review_reason');

    foreach ([alSchemaExpandFile(), alSchemaContractFile()] as $name) {
        $code = SourceRules::codeOnly((string) file_get_contents(alSchemaDirectory().'/'.$name.'.php'));

        expect($code)->not->toBe('');

        foreach ($tokens as $token) {
            expect($code)->not->toContain($token);
        }
    }
});
