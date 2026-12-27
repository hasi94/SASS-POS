<?php

namespace Flexipos\Hr\Tests\Attendance\Schema;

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
| The seven attendance tables, applied to a SQLite stand-in (T-041 plan step
| 1, the T-038 `HrTenantSchemaTest` shape)
|--------------------------------------------------------------------------
|
| The stand-in halves of AC-1, AC-2 (source), AC-3, AC-4 and AC-76. No lengths
| are asserted here: SQLite reports bare types. `AttendanceWidthsTest` handles
| widths statically, and the `information_schema` halves are `[ENGINE]`
| (step 22).
*/

/** @return list<string> */
function attSchemaTables(): array
{
    return [
        'shifts', 'shift_assignments', 'attendance_records', 'attendance_record_voids',
        'attendance_corrections', 'attendance_days', 'overtime_records',
    ];
}

function attSchemaConnection(): string
{
    return 'att_schema_stand_in';
}

function attSchemaConfigure(): void
{
    config()->set('database.connections.'.attSchemaConnection(), [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
        'foreign_key_constraints' => true,
    ]);

    DB::purge(attSchemaConnection());
}

function attSchemaApplyTenantTree(): void
{
    attSchemaConfigure();

    expect(Artisan::call('migrate', [
        '--database' => attSchemaConnection(),
        '--path' => (string) config('schema.tenant_migration_path'),
        '--force' => true,
    ]))->toBe(0);
}

/** @return list<string> */
function attSchemaColumns(string $table): array
{
    $names = array_column(Schema::connection(attSchemaConnection())->getColumns($table), 'name');
    sort($names);

    return $names;
}

/** @return list<string> */
function attSchemaNullable(string $table): array
{
    $names = array_column(
        array_filter(Schema::connection(attSchemaConnection())->getColumns($table), static fn (array $column): bool => $column['nullable']),
        'name'
    );
    sort($names);

    return $names;
}

function attSchemaNow(): string
{
    return '2026-11-29 00:00:00.000';
}

function attSchemaId(string $seed): string
{
    return str_pad($seed, 26, 'x');
}

function attSchemaEmployee(string $seed): string
{
    DB::connection(attSchemaConnection())->table('employees')->insert([
        'id' => attSchemaId($seed), 'code' => strtoupper($seed), 'first_name' => $seed, 'display_name' => $seed,
        'status' => 'active', 'created_at' => attSchemaNow(), 'updated_at' => attSchemaNow(),
    ]);

    return attSchemaId($seed);
}

function attSchemaBranch(string $seed): string
{
    DB::connection(attSchemaConnection())->table('branches')->insert([
        'id' => attSchemaId($seed), 'code' => strtoupper($seed), 'name' => $seed, 'timezone' => 'Asia/Colombo',
        'currency' => 'LKR', 'created_at' => attSchemaNow(), 'updated_at' => attSchemaNow(),
    ]);

    return attSchemaId($seed);
}

function attSchemaTerminal(string $seed, string $branchId): string
{
    DB::connection(attSchemaConnection())->table('locations')->insert([
        'id' => attSchemaId('l'.$seed), 'branch_id' => $branchId, 'code' => strtoupper('l'.$seed), 'name' => 'Loc',
        'type' => 'store', 'created_at' => attSchemaNow(), 'updated_at' => attSchemaNow(),
    ]);
    DB::connection(attSchemaConnection())->table('terminals')->insert([
        'id' => attSchemaId($seed), 'branch_id' => $branchId, 'location_id' => attSchemaId('l'.$seed),
        'code' => strtoupper($seed), 'name' => 'Till', 'status' => 'active',
        'created_at' => attSchemaNow(), 'updated_at' => attSchemaNow(),
    ]);

    return attSchemaId($seed);
}

/** @param  array<string, mixed>  $overrides */
function attSchemaShift(string $seed, string $code, array $overrides = []): string
{
    DB::connection(attSchemaConnection())->table('shifts')->insert(array_merge([
        'id' => attSchemaId($seed), 'code' => $code, 'name' => 'Shift '.$code, 'start_time' => '09:00:00',
        'end_time' => '17:00:00', 'crosses_midnight' => false, 'break_minutes' => 60, 'grace_minutes' => 10,
        'half_day_hours' => '4.0000', 'full_day_hours' => '8.0000', 'created_at' => attSchemaNow(),
        'updated_at' => attSchemaNow(),
    ], $overrides));

    return attSchemaId($seed);
}

/** @param  array<string, mixed>  $overrides */
function attSchemaAssignment(string $seed, string $employeeId, string $shiftId, array $overrides = []): string
{
    DB::connection(attSchemaConnection())->table('shift_assignments')->insert(array_merge([
        'id' => attSchemaId($seed), 'employee_id' => $employeeId, 'shift_id' => $shiftId,
        'effective_from' => '2026-03-02', 'weekdays' => '[1,2,3,4,5]',
        'created_at' => attSchemaNow(), 'updated_at' => attSchemaNow(),
    ], $overrides));

    return attSchemaId($seed);
}

/** @param  array<string, mixed>  $overrides */
function attSchemaRecord(string $seed, string $employeeId, string $branchId, array $overrides = []): string
{
    DB::connection(attSchemaConnection())->table('attendance_records')->insert(array_merge([
        'id' => attSchemaId($seed), 'employee_id' => $employeeId, 'branch_id' => $branchId, 'type' => 'clock_in',
        'punched_at' => '2026-03-02 03:30:00.000', 'business_date' => '2026-03-02', 'source' => 'web',
        'time_source' => 'server', 'created_at' => attSchemaNow(),
    ], $overrides));

    return attSchemaId($seed);
}

/** @param  array<string, mixed>  $overrides */
function attSchemaCorrection(string $seed, string $employeeId, string $branchId, string $requestedBy, array $overrides = []): string
{
    DB::connection(attSchemaConnection())->table('attendance_corrections')->insert(array_merge([
        'id' => attSchemaId($seed), 'employee_id' => $employeeId, 'branch_id' => $branchId,
        'business_date' => '2026-03-02', 'reason' => 'Forgot to clock out', 'changes' => '[]', 'status' => 'pending',
        'requested_by' => $requestedBy, 'requested_at' => attSchemaNow(), 'created_at' => attSchemaNow(),
        'updated_at' => attSchemaNow(),
    ], $overrides));

    return attSchemaId($seed);
}

/** @param  array<string, mixed>  $overrides */
function attSchemaVoid(string $recordId, string $correctionId, string $voidedBy, array $overrides = []): void
{
    DB::connection(attSchemaConnection())->table('attendance_record_voids')->insert(array_merge([
        'record_id' => $recordId, 'correction_id' => $correctionId, 'voided_by' => $voidedBy,
        'voided_at' => attSchemaNow(),
    ], $overrides));
}

/** @param  array<string, mixed>  $overrides */
function attSchemaDay(string $seed, string $employeeId, string $date, array $overrides = []): string
{
    DB::connection(attSchemaConnection())->table('attendance_days')->insert(array_merge([
        'id' => attSchemaId($seed), 'employee_id' => $employeeId, 'business_date' => $date, 'worked_minutes' => 480,
        'break_minutes' => 0, 'late_minutes' => 0, 'early_leave_minutes' => 0, 'overtime_minutes' => 0,
        'status' => 'present', 'recalculated_at' => attSchemaNow(),
    ], $overrides));

    return attSchemaId($seed);
}

/** @param  array<string, mixed>  $overrides */
function attSchemaOvertime(string $seed, string $employeeId, string $branchId, array $overrides = []): string
{
    DB::connection(attSchemaConnection())->table('overtime_records')->insert(array_merge([
        'id' => attSchemaId($seed), 'employee_id' => $employeeId, 'business_date' => '2026-03-02',
        'branch_id' => $branchId, 'minutes' => 30, 'rate_multiplier' => '1.5000', 'type' => 'normal',
        'status' => 'pending', 'created_at' => attSchemaNow(), 'updated_at' => attSchemaNow(),
    ], $overrides));

    return attSchemaId($seed);
}

it('creates exactly the seven attendance tables with exactly the documented columns (AC-1)', function () {
    attSchemaApplyTenantTree();

    expect(attSchemaColumns('shifts'))->toBe([
        'branch_id', 'break_minutes', 'code', 'created_at', 'crosses_midnight', 'deleted_at', 'end_time',
        'full_day_hours', 'grace_minutes', 'half_day_hours', 'id', 'is_active', 'name', 'overtime_after_minutes',
        'start_time', 'updated_at',
    ])->and(attSchemaNullable('shifts'))->toBe(['branch_id', 'deleted_at', 'overtime_after_minutes']);

    expect(attSchemaColumns('shift_assignments'))->toBe([
        'branch_id', 'created_at', 'effective_from', 'effective_to', 'employee_id', 'id', 'shift_id', 'updated_at',
        'weekdays',
    ])->and(attSchemaNullable('shift_assignments'))->toBe(['branch_id', 'effective_to']);

    expect(attSchemaColumns('attendance_records'))->toBe([
        'branch_id', 'business_date', 'created_at', 'employee_id', 'entered_by', 'id', 'is_manual', 'note',
        'punched_at', 'source', 'terminal_id', 'time_source', 'type',
    ])->and(attSchemaNullable('attendance_records'))->toBe(['entered_by', 'note', 'terminal_id']);

    expect(attSchemaColumns('attendance_record_voids'))->toBe([
        'correction_id', 'record_id', 'voided_at', 'voided_by',
    ])->and(attSchemaNullable('attendance_record_voids'))->toBe([]);

    expect(attSchemaColumns('attendance_corrections'))->toBe([
        'branch_id', 'business_date', 'changes', 'created_at', 'decided_at', 'decided_by', 'decision_note',
        'employee_id', 'id', 'reason', 'requested_at', 'requested_by', 'status', 'updated_at',
    ])->and(attSchemaNullable('attendance_corrections'))->toBe(['decided_at', 'decided_by', 'decision_note']);

    expect(attSchemaColumns('attendance_days'))->toBe([
        'break_minutes', 'business_date', 'early_leave_minutes', 'employee_id', 'first_in', 'id', 'is_locked',
        'last_out', 'late_minutes', 'leave_paid_quantity', 'leave_request_id', 'leave_unpaid_quantity', 'locked_at',
        'locked_ref', 'needs_review', 'overtime_minutes',
        'recalculated_at', 'review_reason', 'shift_id', 'status', 'worked_minutes',
    ])->and(attSchemaNullable('attendance_days'))->toBe([
        'first_in', 'last_out', 'leave_request_id', 'locked_at', 'locked_ref', 'review_reason', 'shift_id',
    ]);

    expect(attSchemaColumns('overtime_records'))->toBe([
        'approved_at', 'approved_by', 'attendance_day_id', 'branch_id', 'business_date', 'created_at',
        'decision_note', 'employee_id', 'id', 'minutes', 'note', 'rate_multiplier', 'rejected_at', 'rejected_by',
        'status', 'type', 'updated_at',
    ])->and(attSchemaNullable('overtime_records'))->toBe([
        'approved_at', 'approved_by', 'attendance_day_id', 'decision_note', 'note', 'rejected_at', 'rejected_by',
    ]);
});

it('names a column that is absent, so the exact lists above cannot pass by accident (AC-1 control)', function () {
    attSchemaApplyTenantTree();

    Schema::connection(attSchemaConnection())->table('shifts', function ($table) {
        $table->string('colour', 10)->nullable();
    });

    expect(attSchemaColumns('shifts'))->toContain('colour')
        ->and(attSchemaColumns('shifts'))->not->toBe([
            'branch_id', 'break_minutes', 'code', 'created_at', 'crosses_midnight', 'deleted_at', 'end_time',
            'full_day_hours', 'grace_minutes', 'half_day_hours', 'id', 'is_active', 'name', 'overtime_after_minutes',
            'start_time', 'updated_at',
        ]);
});

it('builds none of the deferred columns, and no tenant_id anywhere (AC-2 source half)', function () {
    attSchemaApplyTenantTree();

    $absent = [
        'geo', 'photo_path', 'device_ref', 'holiday_id', 'workflow_instance_id', 'payslip_id',
        'tenant_id',
    ];
    $all = [];

    foreach (attSchemaTables() as $table) {
        $all = array_merge($all, attSchemaColumns($table));
    }

    expect($all)->not->toBe([])->and(array_values(array_intersect($absent, $all)))->toBe([]);

    // Control: the check bites on a name that is present.
    expect(array_values(array_intersect(['punched_at'], $all)))->toBe(['punched_at']);

    // The same holds of every new migration file read as source.
    $files = glob(base_path((string) config('schema.tenant_migration_path')).'/2026_11_29_00410[1-8]_*.php');
    expect($files)->toHaveCount(8);

    foreach ($files as $file) {
        $code = SourceRules::codeOnly((string) file_get_contents($file));

        foreach ($absent as $name) {
            expect($code)->not->toContain($name);
        }
    }
});

it('leaves employees, employee_profiles, branches, terminals and settings with their own columns (AC-1)', function () {
    attSchemaApplyTenantTree();

    expect(attSchemaColumns('employees'))->toBe([
        'code', 'created_at', 'created_by', 'deleted_at', 'display_name', 'first_name', 'id', 'last_name',
        'perm_version', 'pin_failed_attempts', 'pin_hash', 'pin_locked_until', 'pin_set_at', 'status',
        'updated_at', 'updated_by', 'user_id',
    ])->and(attSchemaColumns('terminals'))->toBe([
        'activation_code_hash', 'activation_expires_at', 'branch_id', 'code', 'created_at', 'current_device_id',
        'deleted_at', 'id', 'last_seen_at', 'location_id', 'name', 'status', 'updated_at',
    ])->and(attSchemaColumns('branches'))->not->toContain('shift_id')
        ->and(attSchemaColumns('employee_profiles'))->not->toContain('shift_id')
        ->and(attSchemaColumns('settings'))->not->toContain('shift_id');
});

it('holds exactly the twenty-three documented foreign keys, all RESTRICT (AC-4)', function () {
    attSchemaApplyTenantTree();

    $keys = [];

    foreach (attSchemaTables() as $table) {
        foreach (DB::connection(attSchemaConnection())->select('pragma foreign_key_list("'.$table.'")') as $key) {
            $key = (array) $key;
            $keys[] = $table.'.'.$key['from'].' -> '.$key['table'].'.'.$key['to'].' ['.$key['on_delete'].']';
        }
    }

    sort($keys);

    // T-045 step 1 added the twenty-third: the day's leave request key (contract file, version 119 on main, 95 on its own branch).
    expect($keys)->toHaveCount(23)->toBe([
        'attendance_corrections.branch_id -> branches.id [NO ACTION]',
        'attendance_corrections.decided_by -> employees.id [NO ACTION]',
        'attendance_corrections.employee_id -> employees.id [NO ACTION]',
        'attendance_corrections.requested_by -> employees.id [NO ACTION]',
        'attendance_days.employee_id -> employees.id [NO ACTION]',
        'attendance_days.leave_request_id -> leave_requests.id [NO ACTION]',
        'attendance_days.shift_id -> shifts.id [NO ACTION]',
        'attendance_record_voids.correction_id -> attendance_corrections.id [NO ACTION]',
        'attendance_record_voids.record_id -> attendance_records.id [NO ACTION]',
        'attendance_record_voids.voided_by -> employees.id [NO ACTION]',
        'attendance_records.branch_id -> branches.id [NO ACTION]',
        'attendance_records.employee_id -> employees.id [NO ACTION]',
        'attendance_records.entered_by -> employees.id [NO ACTION]',
        'attendance_records.terminal_id -> terminals.id [NO ACTION]',
        'overtime_records.approved_by -> employees.id [NO ACTION]',
        'overtime_records.attendance_day_id -> attendance_days.id [NO ACTION]',
        'overtime_records.branch_id -> branches.id [NO ACTION]',
        'overtime_records.employee_id -> employees.id [NO ACTION]',
        'overtime_records.rejected_by -> employees.id [NO ACTION]',
        'shift_assignments.branch_id -> branches.id [NO ACTION]',
        'shift_assignments.employee_id -> employees.id [NO ACTION]',
        'shift_assignments.shift_id -> shifts.id [NO ACTION]',
        'shifts.branch_id -> branches.id [NO ACTION]',
    ]);
});

it('bites on every one of the twenty-two keys: a missing target is refused, a real one accepted (AC-4)', function () {
    attSchemaApplyTenantTree();

    $e1 = attSchemaEmployee('emp1');
    $e2 = attSchemaEmployee('emp2');
    $branch = attSchemaBranch('br1');
    $terminal = attSchemaTerminal('tm1', $branch);
    $shift = attSchemaShift('sh1', 'S1');
    $record = attSchemaRecord('rec1', $e1, $branch);
    $correction = attSchemaCorrection('cor1', $e1, $branch, $e1);
    $day = attSchemaDay('day1', $e1, '2026-03-02');
    $ghost = attSchemaId('ghost');

    // [description => [refused closure, accepted closure]]. Every refused call names a target that does not
    // exist; the accepted twin names a real one, so the cause is the key and nothing else.
    $cases = [
        'shifts.branch_id' => [
            fn () => attSchemaShift('s2', 'S2', ['branch_id' => $ghost]),
            fn () => attSchemaShift('s3', 'S3', ['branch_id' => $branch]),
        ],
        'shift_assignments.employee_id' => [
            fn () => attSchemaAssignment('a1', $ghost, $shift),
            fn () => attSchemaAssignment('a2', $e1, $shift),
        ],
        'shift_assignments.shift_id' => [
            fn () => attSchemaAssignment('a3', $e1, $ghost),
            fn () => attSchemaAssignment('a4', $e1, $shift),
        ],
        'shift_assignments.branch_id' => [
            fn () => attSchemaAssignment('a5', $e1, $shift, ['branch_id' => $ghost]),
            fn () => attSchemaAssignment('a6', $e1, $shift, ['branch_id' => $branch]),
        ],
        'attendance_records.employee_id' => [
            fn () => attSchemaRecord('r2', $ghost, $branch),
            fn () => attSchemaRecord('r3', $e2, $branch),
        ],
        'attendance_records.branch_id' => [
            fn () => attSchemaRecord('r4', $e1, $ghost, ['type' => 'break_start']),
            fn () => attSchemaRecord('r5', $e1, $branch, ['type' => 'break_start']),
        ],
        'attendance_records.terminal_id' => [
            fn () => attSchemaRecord('r6', $e1, $branch, ['type' => 'break_end', 'terminal_id' => $ghost]),
            fn () => attSchemaRecord('r7', $e1, $branch, ['type' => 'break_end', 'terminal_id' => $terminal]),
        ],
        'attendance_records.entered_by' => [
            fn () => attSchemaRecord('r8', $e1, $branch, ['type' => 'clock_out', 'entered_by' => $ghost]),
            fn () => attSchemaRecord('r9', $e1, $branch, ['type' => 'clock_out', 'entered_by' => $e2]),
        ],
        'attendance_corrections.employee_id' => [
            fn () => attSchemaCorrection('c2', $ghost, $branch, $e1),
            fn () => attSchemaCorrection('c3', $e2, $branch, $e1),
        ],
        'attendance_corrections.branch_id' => [
            fn () => attSchemaCorrection('c4', $e1, $ghost, $e1),
            fn () => attSchemaCorrection('c5', $e1, $branch, $e1),
        ],
        'attendance_corrections.requested_by' => [
            fn () => attSchemaCorrection('c6', $e1, $branch, $ghost),
            fn () => attSchemaCorrection('c7', $e1, $branch, $e2),
        ],
        'attendance_corrections.decided_by' => [
            fn () => attSchemaCorrection('c8', $e1, $branch, $e1, ['decided_by' => $ghost]),
            fn () => attSchemaCorrection('c9', $e1, $branch, $e1, ['decided_by' => $e2]),
        ],
        'attendance_record_voids.record_id' => [
            fn () => attSchemaVoid($ghost, $correction, $e2),
            fn () => attSchemaVoid($record, $correction, $e2),
        ],
        'attendance_record_voids.correction_id' => [
            fn () => attSchemaVoid(attSchemaRecord('r10', $e1, $branch, ['type' => 'clock_in', 'punched_at' => '2026-03-02 04:00:00.000']), $ghost, $e2),
            fn () => attSchemaVoid(attSchemaId('r10'), $correction, $e2),
        ],
        'attendance_record_voids.voided_by' => [
            fn () => attSchemaVoid(attSchemaRecord('r11', $e1, $branch, ['type' => 'clock_in', 'punched_at' => '2026-03-02 05:00:00.000']), $correction, $ghost),
            fn () => attSchemaVoid(attSchemaId('r11'), $correction, $e2),
        ],
        'attendance_days.employee_id' => [
            fn () => attSchemaDay('d2', $ghost, '2026-03-03'),
            fn () => attSchemaDay('d3', $e2, '2026-03-03'),
        ],
        'attendance_days.shift_id' => [
            fn () => attSchemaDay('d4', $e1, '2026-03-04', ['shift_id' => $ghost]),
            fn () => attSchemaDay('d5', $e1, '2026-03-04', ['shift_id' => $shift]),
        ],
        'overtime_records.employee_id' => [
            fn () => attSchemaOvertime('o1', $ghost, $branch),
            fn () => attSchemaOvertime('o2', $e1, $branch),
        ],
        'overtime_records.branch_id' => [
            fn () => attSchemaOvertime('o3', $e1, $ghost, ['business_date' => '2026-03-03']),
            fn () => attSchemaOvertime('o4', $e1, $branch, ['business_date' => '2026-03-03']),
        ],
        'overtime_records.attendance_day_id' => [
            fn () => attSchemaOvertime('o5', $e1, $branch, ['business_date' => '2026-03-04', 'attendance_day_id' => $ghost]),
            fn () => attSchemaOvertime('o6', $e1, $branch, ['business_date' => '2026-03-04', 'attendance_day_id' => $day]),
        ],
        'overtime_records.approved_by' => [
            fn () => attSchemaOvertime('o7', $e1, $branch, ['business_date' => '2026-03-05', 'approved_by' => $ghost]),
            fn () => attSchemaOvertime('o8', $e1, $branch, ['business_date' => '2026-03-05', 'approved_by' => $e2]),
        ],
        'overtime_records.rejected_by' => [
            fn () => attSchemaOvertime('o9', $e1, $branch, ['business_date' => '2026-03-06', 'rejected_by' => $ghost]),
            fn () => attSchemaOvertime('oa', $e1, $branch, ['business_date' => '2026-03-06', 'rejected_by' => $e2]),
        ],
    ];

    expect($cases)->toHaveCount(22);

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

it('refuses deleting a referenced employee, shift, branch or terminal row directly (AC-4)', function () {
    attSchemaApplyTenantTree();

    $connection = DB::connection(attSchemaConnection());
    $employee = attSchemaEmployee('emp1');
    $branch = attSchemaBranch('br1');
    $terminal = attSchemaTerminal('tm1', $branch);
    $shift = attSchemaShift('sh1', 'S1');
    attSchemaAssignment('a1', $employee, $shift);
    attSchemaRecord('r1', $employee, $branch, ['terminal_id' => $terminal, 'entered_by' => $employee]);

    foreach ([['employees', $employee], ['shifts', $shift], ['branches', $branch], ['terminals', $terminal]] as [$table, $id]) {
        expect(fn () => $connection->table($table)->where('id', $id)->delete())->toThrow(QueryException::class);
    }

    // Control: an unreferenced shift deletes.
    $free = attSchemaShift('sh2', 'S2');
    $connection->table('shifts')->where('id', $free)->delete();

    expect($connection->table('shifts')->count())->toBe(1);
});

it('holds the unique keys: each refuses a second identical row and accepts a different one (AC-4)', function () {
    attSchemaApplyTenantTree();

    $e1 = attSchemaEmployee('emp1');
    $branch = attSchemaBranch('br1');
    $shift = attSchemaShift('sh1', 'S1');

    // shifts.code, soft-deleted holders included.
    attSchemaShift('sh2', 'S2', ['deleted_at' => attSchemaNow()]);

    expect(fn () => attSchemaShift('sh3', 'S1'))->toThrow(QueryException::class)
        ->and(fn () => attSchemaShift('sh4', 'S2'))->toThrow(QueryException::class);
    attSchemaShift('sh5', 'S3');

    // attendance_records (employee_id, type, punched_at).
    attSchemaRecord('r1', $e1, $branch);

    expect(fn () => attSchemaRecord('r2', $e1, $branch))->toThrow(QueryException::class);
    attSchemaRecord('r3', $e1, $branch, ['type' => 'clock_out']);
    attSchemaRecord('r4', $e1, $branch, ['punched_at' => '2026-03-02 03:30:00.001']);

    // attendance_days (employee_id, business_date).
    attSchemaDay('d1', $e1, '2026-03-02');

    expect(fn () => attSchemaDay('d2', $e1, '2026-03-02'))->toThrow(QueryException::class);
    attSchemaDay('d3', $e1, '2026-03-03');

    // overtime_records (employee_id, business_date, type).
    attSchemaOvertime('o1', $e1, $branch);

    expect(fn () => attSchemaOvertime('o2', $e1, $branch))->toThrow(QueryException::class);
    attSchemaOvertime('o3', $e1, $branch, ['type' => 'holiday']);
    attSchemaOvertime('o4', $e1, $branch, ['business_date' => '2026-03-03']);

    // attendance_record_voids: a punch is voided at most once (record_id is the primary key).
    $correction = attSchemaCorrection('c1', $e1, $branch, $e1);
    attSchemaVoid(attSchemaId('r1'), $correction, $e1);

    expect(fn () => attSchemaVoid(attSchemaId('r1'), $correction, $e1))->toThrow(QueryException::class);
    attSchemaVoid(attSchemaId('r3'), $correction, $e1);

    expect($shift)->toBe(attSchemaId('sh1'))
        ->and(DB::connection(attSchemaConnection())->table('attendance_record_voids')->count())->toBe(2);
});

it('indexes the documented lookup columns (AC-1)', function () {
    attSchemaApplyTenantTree();

    $indexes = static function (string $table): array {
        $columns = array_map(
            static fn (array $index): string => implode(',', $index['columns']).($index['unique'] ? ' unique' : ''),
            Schema::connection(attSchemaConnection())->getIndexes($table)
        );
        sort($columns);

        return $columns;
    };

    expect($indexes('shifts'))->toBe(['code unique', 'id unique'])
        ->and($indexes('shift_assignments'))->toBe(['employee_id,effective_from', 'id unique'])
        ->and($indexes('attendance_records'))->toBe([
            'business_date,branch_id', 'employee_id,business_date', 'employee_id,punched_at', 'employee_id,type,punched_at unique', 'id unique',
        ])
        ->and($indexes('attendance_corrections'))->toBe(['employee_id,business_date', 'id unique', 'status'])
        ->and($indexes('attendance_days'))->toBe([
            'business_date,status', 'employee_id,business_date unique', 'id unique', 'leave_request_id', 'locked_ref',
        ])
        ->and($indexes('overtime_records'))->toBe(['employee_id,business_date,type unique', 'id unique']);
});

it('creates no row in any attendance table (AC-76)', function () {
    attSchemaApplyTenantTree();

    foreach (attSchemaTables() as $table) {
        expect(DB::connection(attSchemaConnection())->table($table)->count())->toBe(0);
    }
});

it('leaves the rows and columns of the tables that existed untouched across the seven files (AC-1, AC-76)', function () {
    attSchemaConfigure();

    $directory = base_path((string) config('schema.tenant_migration_path'));
    $before = array_values(array_filter(
        (array) glob($directory.'/*.php'),
        static fn (string $file): bool => ! str_contains($file, '2026_11_29_0041') && ! str_contains($file, '2026_11_30_0045')
    ));

    // The prior tree, in a scratch directory, so the seven attendance files really are the only difference.
    $scratch = sys_get_temp_dir().'/t041a_prior_'.bin2hex(random_bytes(4));
    mkdir($scratch);

    foreach ($before as $file) {
        copy($file, $scratch.'/'.basename($file));
    }

    try {
        expect(Artisan::call('migrate', [
            '--database' => attSchemaConnection(), '--path' => $scratch, '--realpath' => true, '--force' => true,
        ]))->toBe(0);

        $branch = attSchemaBranch('br1');
        attSchemaEmployee('emp1');
        $hash = static function (string $table): string {
            $rows = array_map(
                static fn (object $row): string => (string) json_encode($row),
                DB::connection(attSchemaConnection())->table($table)->get()->all()
            );
            sort($rows);

            return hash('sha256', implode("\n", $rows));
        };
        $tables = ['employees', 'branches', 'employee_profiles', 'terminals', 'settings'];
        $columnsBefore = [];
        $hashBefore = [];

        foreach ($tables as $table) {
            $columnsBefore[$table] = attSchemaColumns($table);
            $hashBefore[$table] = $hash($table);
        }

        expect(Artisan::call('migrate', [
            '--database' => attSchemaConnection(), '--path' => $directory, '--realpath' => true, '--force' => true,
        ]))->toBe(0);

        foreach ($tables as $table) {
            expect([$table => attSchemaColumns($table)])->toBe([$table => $columnsBefore[$table]])
                ->and([$table => $hash($table)])->toBe([$table => $hashBefore[$table]]);
        }

        foreach (attSchemaTables() as $table) {
            expect(Schema::connection(attSchemaConnection())->hasTable($table))->toBeTrue()
                ->and(DB::connection(attSchemaConnection())->table($table)->count())->toBe(0);
        }

        expect(DB::connection(attSchemaConnection())->table('branches')->where('id', $branch)->exists())->toBeTrue();
    } finally {
        foreach ((array) glob($scratch.'/*') as $file) {
            unlink($file);
        }

        rmdir($scratch);
    }
});

it('runs cleanly twice as a no-op and completes a partial tenant in order (AC-76)', function () {
    attSchemaApplyTenantTree();

    $before = Schema::connection(attSchemaConnection())->getTableListing();

    // A second run applies nothing: the runner's own report says so.
    expect(Artisan::call('migrate', [
        '--database' => attSchemaConnection(),
        '--path' => (string) config('schema.tenant_migration_path'),
        '--force' => true,
    ]))->toBe(0)
        ->and(Schema::connection(attSchemaConnection())->getTableListing())->toBe($before);

    // A tenant that received only the first four files completes the remainder.
    foreach (['overtime_records', 'attendance_days', 'attendance_record_voids', 'attendance_corrections'] as $table) {
        DB::connection(attSchemaConnection())->statement('drop table '.$table);
    }

    DB::connection(attSchemaConnection())->table('migrations')->whereIn('migration', [
        '2026_11_29_004104_create_attendance_corrections_table',
        '2026_11_29_004105_create_attendance_record_voids_table',
        '2026_11_29_004106_create_attendance_days_table',
        '2026_11_29_004107_create_overtime_records_table',
    ])->delete();

    expect(Artisan::call('migrate', [
        '--database' => attSchemaConnection(),
        '--path' => (string) config('schema.tenant_migration_path'),
        '--force' => true,
    ]))->toBe(0)
        ->and(Schema::connection(attSchemaConnection())->getTableListing())->toBe($before);
});

it('declares every attendance migration expand with no down() and no tenant_id column (AC-2, AC-3)', function () {
    $files = glob(base_path((string) config('schema.tenant_migration_path')).'/2026_11_29_00410[1-8]_*.php');

    // Eight files scanned (the seven tables and the index file), so an empty result is evidence and not an empty glob.
    expect($files)->toHaveCount(8);

    foreach ($files as $file) {
        $source = (string) file_get_contents($file);

        expect($source)->toContain('@phase expand')
            ->and($source)->not->toContain('function down(')
            ->and(SourceRules::codeOnly($source))->not->toContain('tenant_id');
    }
});

it('reports no SourceRules violation across the attendance migrations (AC-3)', function () {
    $violations = [];
    $files = glob(base_path((string) config('schema.tenant_migration_path')).'/2026_11_29_00410[1-8]_*.php');

    expect($files)->toHaveCount(8);

    foreach ($files as $file) {
        $violations = array_merge($violations, SourceRules::inspect((string) file_get_contents($file), MigrationTree::Tenant));
    }

    expect($violations)->toBe([]);
});

it('creates each migration in its own file and only creates tables (AC-3)', function () {
    $files = glob(base_path((string) config('schema.tenant_migration_path')).'/2026_11_29_00410[1-7]_*.php');
    $created = [];

    foreach ($files as $file) {
        $tables = SourceRules::tablesCreatedIn((string) file_get_contents($file));
        expect($tables)->toHaveCount(1)->and(SourceRules::isDestructive((string) file_get_contents($file)))->toBeFalse();
        $created = array_merge($created, $tables);
    }

    sort($created);
    $expected = attSchemaTables();
    sort($expected);

    expect($created)->toBe($expected);
});
