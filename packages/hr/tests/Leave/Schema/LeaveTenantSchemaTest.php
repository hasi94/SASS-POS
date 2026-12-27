<?php

namespace Flexipos\Hr\Tests\Leave\Schema;

use Flexipos\Kernel\Schema\Support\MigrationTree;
use Flexipos\Kernel\Schema\Support\SourceRules;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

uses(TestCase::class);

/*
|--------------------------------------------------------------------------
| The five leave tables, applied to a SQLite stand-in (T-044 plan step 1, the
| `AttendanceTenantSchemaTest` shape)
|--------------------------------------------------------------------------
|
| The stand-in halves of AC-1, AC-2 (source), AC-3, AC-4 and AC-67. No lengths
| are asserted here: SQLite reports bare types. `LeaveWidthsTest` handles
| widths statically, and the `information_schema` halves are `[ENGINE]`
| (step 19).
|
| What the stand-in shows of the generated marker column is measured in the
| marker cases below and reported as measured; nothing here says how MySQL or
| MariaDB behave.
*/

/** @return list<string> */
function leaveSchemaTables(): array
{
    return ['leave_types', 'leave_requests', 'leave_request_days', 'leave_ledger_entries', 'leave_balances'];
}

function leaveSchemaConnection(): string
{
    return 'leave_schema_stand_in';
}

function leaveSchemaConfigure(): void
{
    config()->set('database.connections.'.leaveSchemaConnection(), [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
        'foreign_key_constraints' => true,
    ]);

    DB::purge(leaveSchemaConnection());
}

function leaveSchemaApplyTenantTree(): void
{
    leaveSchemaConfigure();

    expect(Artisan::call('migrate', [
        '--database' => leaveSchemaConnection(),
        '--path' => (string) config('schema.tenant_migration_path'),
        '--force' => true,
    ]))->toBe(0);
}

/** @return list<string> */
function leaveSchemaColumns(string $table): array
{
    $names = array_column(Schema::connection(leaveSchemaConnection())->getColumns($table), 'name');
    sort($names);

    return $names;
}

/** @return list<string> */
function leaveSchemaNullable(string $table): array
{
    $names = array_column(
        array_filter(Schema::connection(leaveSchemaConnection())->getColumns($table), static fn (array $column): bool => $column['nullable']),
        'name'
    );
    sort($names);

    return $names;
}

function leaveSchemaNow(): string
{
    return '2026-11-30 00:00:00.000';
}

function leaveSchemaId(string $seed): string
{
    return str_pad($seed, 26, 'x');
}

function leaveSchemaEmployee(string $seed): string
{
    DB::connection(leaveSchemaConnection())->table('employees')->insert([
        'id' => leaveSchemaId($seed), 'code' => strtoupper($seed), 'first_name' => $seed, 'display_name' => $seed,
        'status' => 'active', 'created_at' => leaveSchemaNow(), 'updated_at' => leaveSchemaNow(),
    ]);

    return leaveSchemaId($seed);
}

function leaveSchemaBranch(string $seed): string
{
    DB::connection(leaveSchemaConnection())->table('branches')->insert([
        'id' => leaveSchemaId($seed), 'code' => strtoupper($seed), 'name' => $seed, 'timezone' => 'Asia/Colombo',
        'currency' => 'LKR', 'created_at' => leaveSchemaNow(), 'updated_at' => leaveSchemaNow(),
    ]);

    return leaveSchemaId($seed);
}

/** @param  array<string, mixed>  $overrides */
function leaveSchemaType(string $seed, string $code, array $overrides = []): string
{
    DB::connection(leaveSchemaConnection())->table('leave_types')->insert(array_merge([
        'id' => leaveSchemaId($seed), 'code' => $code, 'name' => 'Type '.$code, 'is_paid' => true,
        'requires_balance' => true, 'counts_as' => 'working_day', 'allows_half_day' => true,
        'allows_negative_balance' => false, 'created_at' => leaveSchemaNow(), 'updated_at' => leaveSchemaNow(),
    ], $overrides));

    return leaveSchemaId($seed);
}

/** @param  array<string, mixed>  $overrides */
function leaveSchemaRequest(string $seed, string $employeeId, string $typeId, string $branchId, array $overrides = []): string
{
    DB::connection(leaveSchemaConnection())->table('leave_requests')->insert(array_merge([
        'id' => leaveSchemaId($seed), 'employee_id' => $employeeId, 'leave_type_id' => $typeId,
        'branch_id' => $branchId, 'period_year' => 2026, 'from_date' => '2026-12-01', 'to_date' => '2026-12-02',
        'days' => '2.0000', 'is_half_day' => false, 'status' => 'pending', 'requested_by' => $employeeId,
        'created_at' => leaveSchemaNow(), 'updated_at' => leaveSchemaNow(),
    ], $overrides));

    return leaveSchemaId($seed);
}

/** @param  array<string, mixed>  $overrides */
function leaveSchemaDayRow(string $requestId, string $employeeId, string $date, array $overrides = []): void
{
    DB::connection(leaveSchemaConnection())->table('leave_request_days')->insert(array_merge([
        'leave_request_id' => $requestId, 'leave_date' => $date, 'employee_id' => $employeeId, 'quantity' => '1.0000',
    ], $overrides));
}

/** @param  array<string, mixed>  $overrides */
function leaveSchemaEntry(string $seed, string $employeeId, string $typeId, string $createdBy, array $overrides = []): string
{
    DB::connection(leaveSchemaConnection())->table('leave_ledger_entries')->insert(array_merge([
        'id' => leaveSchemaId($seed), 'employee_id' => $employeeId, 'leave_type_id' => $typeId, 'period_year' => 2026,
        'kind' => 'adjustment', 'days' => '1.0000', 'created_by' => $createdBy, 'created_at' => leaveSchemaNow(),
    ], $overrides));

    return leaveSchemaId($seed);
}

/** @param  array<string, mixed>  $overrides */
function leaveSchemaBalance(string $seed, string $employeeId, string $typeId, array $overrides = []): string
{
    DB::connection(leaveSchemaConnection())->table('leave_balances')->insert(array_merge([
        'id' => leaveSchemaId($seed), 'employee_id' => $employeeId, 'leave_type_id' => $typeId, 'period_year' => 2026,
        'entitled' => '0.0000', 'adjusted' => '0.0000', 'taken' => '0.0000', 'pending' => '0.0000',
        'available' => '0.0000', 'created_at' => leaveSchemaNow(), 'updated_at' => leaveSchemaNow(),
    ], $overrides));

    return leaveSchemaId($seed);
}

it('creates exactly the five leave tables with exactly the documented columns (AC-1)', function () {
    leaveSchemaApplyTenantTree();

    expect(leaveSchemaColumns('leave_types'))->toBe([
        'allows_half_day', 'allows_negative_balance', 'annual_entitlement', 'code', 'counts_as', 'created_at',
        'deleted_at', 'id', 'is_active', 'is_paid', 'max_consecutive_days', 'name', 'requires_balance', 'updated_at',
    ])->and(leaveSchemaNullable('leave_types'))->toBe(['deleted_at', 'max_consecutive_days']);

    expect(leaveSchemaColumns('leave_requests'))->toBe([
        'branch_id', 'cancel_note', 'cancelled_at', 'cancelled_by', 'created_at', 'days', 'decided_at', 'decided_by',
        'decision_note', 'employee_id', 'from_date', 'half_day_period', 'id', 'is_half_day', 'leave_type_id',
        'period_year', 'reason', 'requested_by', 'status', 'to_date', 'updated_at',
    ])->and(leaveSchemaNullable('leave_requests'))->toBe([
        'cancel_note', 'cancelled_at', 'cancelled_by', 'decided_at', 'decided_by', 'decision_note', 'half_day_period',
        'reason',
    ]);

    expect(leaveSchemaColumns('leave_request_days'))->toBe([
        'employee_id', 'leave_date', 'leave_request_id', 'quantity',
    ])->and(leaveSchemaNullable('leave_request_days'))->toBe([]);

    expect(leaveSchemaColumns('leave_ledger_entries'))->toBe([
        'created_at', 'created_by', 'days', 'employee_id', 'entitlement_marker', 'id', 'kind', 'leave_type_id', 'note',
        'period_year', 'request_id',
    ])->and(leaveSchemaNullable('leave_ledger_entries'))->toBe(['entitlement_marker', 'note', 'request_id']);

    expect(leaveSchemaColumns('leave_balances'))->toBe([
        'adjusted', 'available', 'created_at', 'employee_id', 'entitled', 'id', 'leave_type_id', 'pending',
        'period_year', 'taken', 'updated_at',
    ])->and(leaveSchemaNullable('leave_balances'))->toBe([]);
});

it('fails the listing check on one extra and on one missing column (AC-1 control)', function () {
    leaveSchemaApplyTenantTree();

    $documented = [
        'allows_half_day', 'allows_negative_balance', 'annual_entitlement', 'code', 'counts_as', 'created_at',
        'deleted_at', 'id', 'is_active', 'is_paid', 'max_consecutive_days', 'name', 'requires_balance', 'updated_at',
    ];

    Schema::connection(leaveSchemaConnection())->table('leave_types', function ($table) {
        $table->string('colour', 10)->nullable();
    });

    expect(leaveSchemaColumns('leave_types'))->toContain('colour')
        ->and(leaveSchemaColumns('leave_types'))->not->toBe($documented);

    Schema::connection(leaveSchemaConnection())->table('leave_types', function ($table) {
        $table->dropColumn(['colour', 'name']);
    });

    expect(leaveSchemaColumns('leave_types'))->not->toContain('name')
        ->and(leaveSchemaColumns('leave_types'))->not->toBe($documented);
});

it('builds none of the deferred columns, and no tenant_id anywhere (AC-2 source half)', function () {
    leaveSchemaApplyTenantTree();

    $absent = [
        'tenant_id', 'accrual', 'carry_forward_max', 'requires_document', 'min_notice_days', 'gender_restriction',
        'workflow_definition_id', 'workflow_instance_id', 'document_path', 'covering_employee_id', 'number',
        'carried_forward', 'accrued', 'last_accrued_at', 'holiday_id',
    ];
    $all = [];

    foreach (leaveSchemaTables() as $table) {
        $all = array_merge($all, leaveSchemaColumns($table));
    }

    expect($all)->not->toBe([])->and(array_values(array_intersect($absent, $all)))->toBe([]);

    // Control: the check bites on a name that is present.
    expect(array_values(array_intersect(['entitlement_marker'], $all)))->toBe(['entitlement_marker']);

    // `leave_request_id` is absent from every attendance table but the day table, which T-045 gave the link.
    foreach (['shifts', 'shift_assignments', 'attendance_records', 'attendance_record_voids', 'attendance_corrections', 'overtime_records'] as $table) {
        expect(array_values(array_intersect(['leave_request_id'], leaveSchemaColumns($table))))->toBe([]);
    }

    expect(array_values(array_intersect(['leave_request_id'], leaveSchemaColumns('leave_request_days'))))->toBe(['leave_request_id']);

    // The same holds of every new migration file read as source.
    $files = glob(base_path((string) config('schema.tenant_migration_path')).'/2026_11_30_00440[1-5]_*.php');
    expect($files)->toHaveCount(5);

    foreach ($files as $file) {
        $code = SourceRules::codeOnly((string) file_get_contents($file));

        foreach ($absent as $name) {
            expect($code)->not->toContain($name);
        }
    }
});

it('leaves the tables that existed with their own columns (AC-1)', function () {
    leaveSchemaApplyTenantTree();

    expect(leaveSchemaColumns('employees'))->toBe([
        'code', 'created_at', 'created_by', 'deleted_at', 'display_name', 'first_name', 'id', 'last_name',
        'perm_version', 'pin_failed_attempts', 'pin_hash', 'pin_locked_until', 'pin_set_at', 'status',
        'updated_at', 'updated_by', 'user_id',
    ])->and(leaveSchemaColumns('attendance_days'))->toBe([
        'break_minutes', 'business_date', 'early_leave_minutes', 'employee_id', 'first_in', 'id', 'is_locked',
        'last_out', 'late_minutes', 'leave_paid_quantity', 'leave_request_id', 'leave_unpaid_quantity', 'locked_at',
        'locked_ref', 'needs_review', 'overtime_minutes',
        'recalculated_at', 'review_reason', 'shift_id', 'status', 'worked_minutes',
    ])->and(leaveSchemaColumns('branches'))->not->toContain('leave_type_id')
        ->and(leaveSchemaColumns('employee_profiles'))->not->toContain('leave_type_id')
        ->and(leaveSchemaColumns('settings'))->not->toContain('leave_type_id');
});

it('holds exactly the fourteen documented foreign keys, all RESTRICT (AC-4)', function () {
    leaveSchemaApplyTenantTree();

    $keys = [];

    foreach (leaveSchemaTables() as $table) {
        foreach (DB::connection(leaveSchemaConnection())->select('pragma foreign_key_list("'.$table.'")') as $key) {
            $key = (array) $key;
            $keys[] = $table.'.'.$key['from'].' -> '.$key['table'].'.'.$key['to'].' ['.$key['on_delete'].']';
        }
    }

    sort($keys);

    expect($keys)->toHaveCount(14)->toBe([
        'leave_balances.employee_id -> employees.id [NO ACTION]',
        'leave_balances.leave_type_id -> leave_types.id [NO ACTION]',
        'leave_ledger_entries.created_by -> employees.id [NO ACTION]',
        'leave_ledger_entries.employee_id -> employees.id [NO ACTION]',
        'leave_ledger_entries.leave_type_id -> leave_types.id [NO ACTION]',
        'leave_ledger_entries.request_id -> leave_requests.id [NO ACTION]',
        'leave_request_days.employee_id -> employees.id [NO ACTION]',
        'leave_request_days.leave_request_id -> leave_requests.id [NO ACTION]',
        'leave_requests.branch_id -> branches.id [NO ACTION]',
        'leave_requests.cancelled_by -> employees.id [NO ACTION]',
        'leave_requests.decided_by -> employees.id [NO ACTION]',
        'leave_requests.employee_id -> employees.id [NO ACTION]',
        'leave_requests.leave_type_id -> leave_types.id [NO ACTION]',
        'leave_requests.requested_by -> employees.id [NO ACTION]',
    ]);
});

it('bites on every one of the fourteen keys: a missing target is refused, a real one accepted (AC-4)', function () {
    leaveSchemaApplyTenantTree();

    $e1 = leaveSchemaEmployee('emp1');
    $e2 = leaveSchemaEmployee('emp2');
    $branch = leaveSchemaBranch('br1');
    $type = leaveSchemaType('ty1', 'T1');
    $request = leaveSchemaRequest('rq1', $e1, $type, $branch);
    $ghost = leaveSchemaId('ghost');

    // [description => [refused closure, accepted closure]]. Every refused call names a target that does not
    // exist; the accepted twin names a real one, so the cause is the key and nothing else.
    $cases = [
        'leave_requests.employee_id' => [
            fn () => leaveSchemaRequest('r2', $ghost, $type, $branch),
            fn () => leaveSchemaRequest('r3', $e2, $type, $branch),
        ],
        'leave_requests.leave_type_id' => [
            fn () => leaveSchemaRequest('r4', $e1, $ghost, $branch),
            fn () => leaveSchemaRequest('r5', $e1, $type, $branch),
        ],
        'leave_requests.branch_id' => [
            fn () => leaveSchemaRequest('r6', $e1, $type, $ghost),
            fn () => leaveSchemaRequest('r7', $e1, $type, $branch),
        ],
        'leave_requests.requested_by' => [
            fn () => leaveSchemaRequest('r8', $e1, $type, $branch, ['requested_by' => $ghost]),
            fn () => leaveSchemaRequest('r9', $e1, $type, $branch, ['requested_by' => $e2]),
        ],
        'leave_requests.decided_by' => [
            fn () => leaveSchemaRequest('ra', $e1, $type, $branch, ['decided_by' => $ghost]),
            fn () => leaveSchemaRequest('rb', $e1, $type, $branch, ['decided_by' => $e2]),
        ],
        'leave_requests.cancelled_by' => [
            fn () => leaveSchemaRequest('rc', $e1, $type, $branch, ['cancelled_by' => $ghost]),
            fn () => leaveSchemaRequest('rd', $e1, $type, $branch, ['cancelled_by' => $e2]),
        ],
        'leave_request_days.leave_request_id' => [
            fn () => leaveSchemaDayRow($ghost, $e1, '2026-12-01'),
            fn () => leaveSchemaDayRow($request, $e1, '2026-12-01'),
        ],
        'leave_request_days.employee_id' => [
            fn () => leaveSchemaDayRow($request, $ghost, '2026-12-02'),
            fn () => leaveSchemaDayRow($request, $e1, '2026-12-02'),
        ],
        'leave_ledger_entries.employee_id' => [
            fn () => leaveSchemaEntry('l1', $ghost, $type, $e1),
            fn () => leaveSchemaEntry('l2', $e2, $type, $e1),
        ],
        'leave_ledger_entries.leave_type_id' => [
            fn () => leaveSchemaEntry('l3', $e1, $ghost, $e1),
            fn () => leaveSchemaEntry('l4', $e1, $type, $e1),
        ],
        'leave_ledger_entries.request_id' => [
            fn () => leaveSchemaEntry('l5', $e1, $type, $e1, ['kind' => 'hold', 'request_id' => $ghost]),
            fn () => leaveSchemaEntry('l6', $e1, $type, $e1, ['kind' => 'hold', 'request_id' => $request]),
        ],
        'leave_ledger_entries.created_by' => [
            fn () => leaveSchemaEntry('l7', $e1, $type, $ghost),
            fn () => leaveSchemaEntry('l8', $e1, $type, $e2),
        ],
        'leave_balances.employee_id' => [
            fn () => leaveSchemaBalance('b1', $ghost, $type),
            fn () => leaveSchemaBalance('b2', $e1, $type),
        ],
        'leave_balances.leave_type_id' => [
            fn () => leaveSchemaBalance('b3', $e2, $ghost),
            fn () => leaveSchemaBalance('b4', $e2, $type),
        ],
    ];

    expect($cases)->toHaveCount(14);

    foreach ($cases as $name => [$refused, $accepted]) {
        try {
            $refused();
            $outcome = 'accepted';
        } catch (QueryException) {
            $outcome = 'refused';
        }

        expect([$name => $outcome])->toBe([$name => 'refused']);

        $accepted();
    }
});

it('refuses deleting a referenced employee, leave type, branch or request row directly (AC-4)', function () {
    leaveSchemaApplyTenantTree();

    $connection = DB::connection(leaveSchemaConnection());
    $employee = leaveSchemaEmployee('emp1');
    $branch = leaveSchemaBranch('br1');
    $type = leaveSchemaType('ty1', 'T1');
    $request = leaveSchemaRequest('rq1', $employee, $type, $branch);
    leaveSchemaDayRow($request, $employee, '2026-12-01');

    foreach ([['employees', $employee], ['leave_types', $type], ['branches', $branch], ['leave_requests', $request]] as [$table, $id]) {
        expect(fn () => $connection->table($table)->where('id', $id)->delete())->toThrow(QueryException::class);
    }

    // Control: an unreferenced leave type deletes.
    $free = leaveSchemaType('ty2', 'T2');
    $connection->table('leave_types')->where('id', $free)->delete();

    expect($connection->table('leave_types')->count())->toBe(1);
});

it('holds the unique keys: each refuses a second identical row and accepts a different one (AC-4)', function () {
    leaveSchemaApplyTenantTree();

    $e1 = leaveSchemaEmployee('emp1');
    $e2 = leaveSchemaEmployee('emp2');
    $branch = leaveSchemaBranch('br1');
    $type = leaveSchemaType('ty1', 'T1');

    // leave_types.code, soft-deleted holders included.
    leaveSchemaType('ty2', 'T2', ['deleted_at' => leaveSchemaNow()]);

    expect(fn () => leaveSchemaType('ty3', 'T1'))->toThrow(QueryException::class)
        ->and(fn () => leaveSchemaType('ty4', 'T2'))->toThrow(QueryException::class);
    leaveSchemaType('ty5', 'T3');

    // leave_balances (employee_id, leave_type_id, period_year).
    leaveSchemaBalance('b1', $e1, $type);

    expect(fn () => leaveSchemaBalance('b2', $e1, $type))->toThrow(QueryException::class);
    leaveSchemaBalance('b3', $e1, $type, ['period_year' => 2027]);
    leaveSchemaBalance('b4', $e2, $type);

    // leave_request_days (leave_request_id, leave_date).
    $request = leaveSchemaRequest('rq1', $e1, $type, $branch);
    leaveSchemaDayRow($request, $e1, '2026-12-01');

    expect(fn () => leaveSchemaDayRow($request, $e1, '2026-12-01'))->toThrow(QueryException::class);
    leaveSchemaDayRow($request, $e1, '2026-12-02');

    // leave_ledger_entries (request_id, kind): one entry of each kind per request.
    leaveSchemaEntry('l1', $e1, $type, $e1, ['kind' => 'hold', 'request_id' => $request, 'days' => '-2.0000']);

    expect(fn () => leaveSchemaEntry('l2', $e1, $type, $e1, ['kind' => 'hold', 'request_id' => $request, 'days' => '-2.0000']))
        ->toThrow(QueryException::class);
    leaveSchemaEntry('l3', $e1, $type, $e1, ['kind' => 'release', 'request_id' => $request, 'days' => '2.0000']);

    // Null `request_id` never collides: any number of adjustments for one triple.
    leaveSchemaEntry('l4', $e1, $type, $e1);
    leaveSchemaEntry('l5', $e1, $type, $e1);
    leaveSchemaEntry('l6', $e1, $type, $e1, ['days' => '-0.5000']);

    expect(DB::connection(leaveSchemaConnection())->table('leave_ledger_entries')->where('kind', 'adjustment')->count())->toBe(3);
});

it('refuses a second entitlement for the triple by the marker key, with the application check bypassed (AC-4)', function () {
    leaveSchemaApplyTenantTree();

    $e1 = leaveSchemaEmployee('emp1');
    $e2 = leaveSchemaEmployee('emp2');
    $type = leaveSchemaType('ty1', 'T1');
    $other = leaveSchemaType('ty2', 'T2');

    leaveSchemaEntry('l1', $e1, $type, $e2, ['kind' => 'entitlement', 'days' => '20.0000']);

    // Same employee, type and year: refused by the key (a direct insert, no application check anywhere).
    expect(fn () => leaveSchemaEntry('l2', $e1, $type, $e2, ['kind' => 'entitlement', 'days' => '5.0000']))
        ->toThrow(QueryException::class);

    // Another year, another type and another employee are each accepted.
    leaveSchemaEntry('l3', $e1, $type, $e2, ['kind' => 'entitlement', 'period_year' => 2027]);
    leaveSchemaEntry('l4', $e1, $other, $e2, ['kind' => 'entitlement']);
    leaveSchemaEntry('l5', $e2, $type, $e1, ['kind' => 'entitlement']);

    // Any number of adjustments for the entitled triple are accepted (the marker is null for them).
    leaveSchemaEntry('l6', $e1, $type, $e2, ['kind' => 'adjustment']);
    leaveSchemaEntry('l7', $e1, $type, $e2, ['kind' => 'adjustment']);

    expect(DB::connection(leaveSchemaConnection())->table('leave_ledger_entries')->count())->toBe(6);
});

it('measures the generated marker on the stand-in: the employee id on an entitlement, null on every other kind (AC-4)', function () {
    leaveSchemaApplyTenantTree();

    $e1 = leaveSchemaEmployee('emp1');
    $type = leaveSchemaType('ty1', 'T1');

    leaveSchemaEntry('l1', $e1, $type, $e1, ['kind' => 'entitlement', 'days' => '10.0000']);
    leaveSchemaEntry('l2', $e1, $type, $e1, ['kind' => 'adjustment']);
    leaveSchemaEntry('l3', $e1, $type, $e1, ['kind' => 'take', 'days' => '-1.0000']);

    $markers = DB::connection(leaveSchemaConnection())->table('leave_ledger_entries')
        ->orderBy('id')->pluck('entitlement_marker', 'kind')->all();

    expect($markers)->toBe(['entitlement' => $e1, 'adjustment' => null, 'take' => null]);

    // The stand-in refuses a write to a generated column: nothing may ever name the marker in an insert.
    expect(fn () => leaveSchemaEntry('l4', $e1, $type, $e1, ['kind' => 'adjustment', 'entitlement_marker' => $e1]))
        ->toThrow(QueryException::class);
});

it('indexes the documented lookup columns (AC-1)', function () {
    leaveSchemaApplyTenantTree();

    $indexes = static function (string $table): array {
        $columns = array_map(
            static fn (array $index): string => implode(',', $index['columns']).($index['unique'] ? ' unique' : ''),
            Schema::connection(leaveSchemaConnection())->getIndexes($table)
        );
        sort($columns);

        return $columns;
    };

    expect($indexes('leave_types'))->toBe(['code unique', 'id unique'])
        ->and($indexes('leave_requests'))->toBe([
            'branch_id,status', 'employee_id,from_date', 'id unique', 'status,from_date',
        ])
        ->and($indexes('leave_request_days'))->toBe(['employee_id,leave_date', 'leave_request_id,leave_date unique'])
        ->and($indexes('leave_ledger_entries'))->toBe([
            'employee_id,created_at', 'employee_id,leave_type_id,period_year', 'entitlement_marker,leave_type_id,period_year unique',
            'id unique', 'request_id,kind unique',
        ])
        ->and($indexes('leave_balances'))->toBe(['employee_id,leave_type_id,period_year unique', 'id unique']);
});

it('creates no row in any leave table (AC-67)', function () {
    leaveSchemaApplyTenantTree();

    foreach (leaveSchemaTables() as $table) {
        expect(DB::connection(leaveSchemaConnection())->table($table)->count())->toBe(0);
    }
});

it('leaves the rows and columns of the tables that existed untouched across the five files (AC-1, AC-67)', function () {
    leaveSchemaConfigure();

    $directory = base_path((string) config('schema.tenant_migration_path'));
    $before = array_values(array_filter(
        (array) glob($directory.'/*.php'),
        static fn (string $file): bool => ! str_contains($file, '2026_11_30_0044') && ! str_contains($file, '2026_11_30_0045')
    ));

    // The prior tree, in a scratch directory, so the five leave files really are the only difference.
    $scratch = sys_get_temp_dir().'/t044a_prior_'.bin2hex(random_bytes(4));
    mkdir($scratch);

    foreach ($before as $file) {
        copy($file, $scratch.'/'.basename($file));
    }

    try {
        expect(Artisan::call('migrate', [
            '--database' => leaveSchemaConnection(), '--path' => $scratch, '--realpath' => true, '--force' => true,
        ]))->toBe(0);

        $branch = leaveSchemaBranch('br1');
        leaveSchemaEmployee('emp1');
        $hash = static function (string $table): string {
            $rows = array_map(
                static fn (object $row): string => (string) json_encode($row),
                DB::connection(leaveSchemaConnection())->table($table)->get()->all()
            );
            sort($rows);

            return hash('sha256', implode("\n", $rows));
        };
        $tables = [
            'employees', 'branches', 'shifts', 'shift_assignments', 'attendance_records', 'attendance_days',
            'overtime_records', 'employee_profiles', 'settings',
        ];
        $columnsBefore = [];
        $hashBefore = [];

        foreach ($tables as $table) {
            $columnsBefore[$table] = leaveSchemaColumns($table);
            $hashBefore[$table] = $hash($table);
        }

        foreach (leaveSchemaTables() as $table) {
            expect(Schema::connection(leaveSchemaConnection())->hasTable($table))->toBeFalse();
        }

        expect(Artisan::call('migrate', [
            '--database' => leaveSchemaConnection(), '--path' => $directory, '--realpath' => true, '--force' => true,
        ]))->toBe(0);

        // T-045 gave the day table three columns, in the files the prior tree leaves out: they are the one
        // difference there, and the rows (none) are unchanged.
        $dayColumns = ['leave_paid_quantity', 'leave_request_id', 'leave_unpaid_quantity'];

        foreach ($tables as $table) {
            $after = $table === 'attendance_days'
                ? array_values(array_diff(leaveSchemaColumns($table), $dayColumns))
                : leaveSchemaColumns($table);

            expect([$table => $after])->toBe([$table => $columnsBefore[$table]])
                ->and([$table => $hash($table)])->toBe([$table => $hashBefore[$table]]);
        }

        foreach (leaveSchemaTables() as $table) {
            expect(Schema::connection(leaveSchemaConnection())->hasTable($table))->toBeTrue()
                ->and(DB::connection(leaveSchemaConnection())->table($table)->count())->toBe(0);
        }

        expect(DB::connection(leaveSchemaConnection())->table('branches')->where('id', $branch)->exists())->toBeTrue();
    } finally {
        foreach ((array) glob($scratch.'/*') as $file) {
            unlink($file);
        }

        rmdir($scratch);
    }
});

it('runs cleanly twice as a no-op and completes a partial tenant in order (AC-67)', function () {
    leaveSchemaApplyTenantTree();

    $before = Schema::connection(leaveSchemaConnection())->getTableListing();

    // A second run applies nothing: the table listing is identical.
    expect(Artisan::call('migrate', [
        '--database' => leaveSchemaConnection(),
        '--path' => (string) config('schema.tenant_migration_path'),
        '--force' => true,
    ]))->toBe(0)
        ->and(Schema::connection(leaveSchemaConnection())->getTableListing())->toBe($before);

    // A tenant that received only the first two files completes the remainder, children first on the way out.
    foreach (['leave_balances', 'leave_ledger_entries', 'leave_request_days'] as $table) {
        DB::connection(leaveSchemaConnection())->statement('drop table '.$table);
    }

    DB::connection(leaveSchemaConnection())->table('migrations')->whereIn('migration', [
        '2026_11_30_004403_create_leave_request_days_table',
        '2026_11_30_004404_create_leave_ledger_entries_table',
        '2026_11_30_004405_create_leave_balances_table',
    ])->delete();

    expect(Artisan::call('migrate', [
        '--database' => leaveSchemaConnection(),
        '--path' => (string) config('schema.tenant_migration_path'),
        '--force' => true,
    ]))->toBe(0)
        ->and(Schema::connection(leaveSchemaConnection())->getTableListing())->toBe($before);
});

it('declares every leave migration expand with no down() and no tenant_id column (AC-2, AC-3)', function () {
    $files = glob(base_path((string) config('schema.tenant_migration_path')).'/2026_11_30_00440[1-5]_*.php');

    // Five files scanned, so an empty result is evidence and not an empty glob.
    expect($files)->toHaveCount(5);

    foreach ($files as $file) {
        $source = (string) file_get_contents($file);

        expect($source)->toContain('@phase expand')
            ->and($source)->not->toContain('function down(')
            ->and(SourceRules::codeOnly($source))->not->toContain('tenant_id');
    }
});

it('reports no SourceRules violation across the leave migrations (AC-3)', function () {
    $violations = [];
    $files = glob(base_path((string) config('schema.tenant_migration_path')).'/2026_11_30_00440[1-5]_*.php');

    expect($files)->toHaveCount(5);

    foreach ($files as $file) {
        $violations = array_merge($violations, SourceRules::inspect((string) file_get_contents($file), MigrationTree::Tenant));
    }

    expect($violations)->toBe([]);
});

it('creates each table in its own file and only creates tables (AC-3)', function () {
    $files = glob(base_path((string) config('schema.tenant_migration_path')).'/2026_11_30_00440[1-5]_*.php');
    $created = [];

    expect($files)->toHaveCount(5);

    foreach ($files as $file) {
        $tables = SourceRules::tablesCreatedIn((string) file_get_contents($file));
        expect($tables)->toHaveCount(1)->and(SourceRules::isDestructive((string) file_get_contents($file)))->toBeFalse();
        $created = array_merge($created, $tables);
    }

    sort($created);
    $expected = leaveSchemaTables();
    sort($expected);

    expect($created)->toBe($expected);
});
