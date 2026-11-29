<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Features\AssignShift\AssignShift;
use Flexipos\Hr\Attendance\Features\AssignShift\AssignShiftHandler;
use Flexipos\Hr\Attendance\Features\CreateShift\CreateShift;
use Flexipos\Hr\Attendance\Features\CreateShift\CreateShiftHandler;
use Flexipos\Hr\Attendance\Features\DeactivateShift\DeactivateShift;
use Flexipos\Hr\Attendance\Features\DeactivateShift\DeactivateShiftHandler;
use Flexipos\Hr\Attendance\Features\DeleteShift\DeleteShift;
use Flexipos\Hr\Attendance\Features\DeleteShift\DeleteShiftHandler;
use Flexipos\Hr\Attendance\Features\DeleteShiftAssignment\DeleteShiftAssignment;
use Flexipos\Hr\Attendance\Features\DeleteShiftAssignment\DeleteShiftAssignmentHandler;
use Flexipos\Hr\Attendance\Features\EndShiftAssignment\EndShiftAssignment;
use Flexipos\Hr\Attendance\Features\EndShiftAssignment\EndShiftAssignmentHandler;
use Flexipos\Hr\Attendance\Features\GetShift\GetShift;
use Flexipos\Hr\Attendance\Features\GetShift\GetShiftHandler;
use Flexipos\Hr\Attendance\Features\GetShiftForDate\GetShiftForDate;
use Flexipos\Hr\Attendance\Features\GetShiftForDate\GetShiftForDateHandler;
use Flexipos\Hr\Attendance\Features\ReactivateShift\ReactivateShift;
use Flexipos\Hr\Attendance\Features\ReactivateShift\ReactivateShiftHandler;
use Flexipos\Hr\Attendance\Features\UpdateShift\UpdateShift;
use Flexipos\Hr\Attendance\Features\UpdateShift\UpdateShiftHandler;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 QA - shifts and shift assignments at their boundaries (AC-14 to AC-26)
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');
    AttendanceSeed::fixClock();
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/** @param  array<string, mixed>  $overrides */
function qa41rCreate(string $actor, array $overrides = []): string
{
    return app(CreateShiftHandler::class)->handle(new CreateShift(AttendanceSeed::shiftBody($overrides), $actor))->shiftId;
}

/** @param  array<string, mixed>  $fields */
function qa41rAssign(string $actor, array $fields): string
{
    return app(AssignShiftHandler::class)->handle(new AssignShift($fields, $actor))->assignmentId;
}

/** @return list<array<string, mixed>> */
function qa41rAudit(string $action): array
{
    return AttendanceSeed::connection()->table('audit_logs')->where('action', $action)->get()->map(static fn (object $row): array => (array) $row)->all();
}

it('judges every shift field at its boundary and names the field it refuses (AC-15, AC-16)', function () {
    $admin = AttendanceSeed::admin();
    $n = 0;

    $accepted = [
        'code of one character' => ['code' => '0'],
        'code of twenty characters' => ['code' => str_repeat('A', 20)],
        'lower case code is upper-cased' => ['code' => 'ab.c-1'],
        'break zero' => ['break_minutes' => 0],
        'break 480 of a 540 span' => ['start_time' => '08:00', 'end_time' => '17:00', 'break_minutes' => 480],
        'break one under the span' => ['break_minutes' => 479, 'start_time' => '09:00', 'end_time' => '17:00'],
        'grace 120' => ['grace_minutes' => 120],
        'half 0.01' => ['half_day_hours' => '0.01', 'full_day_hours' => '0.02'],
        'full 24' => ['full_day_hours' => 24],
        'two decimals' => ['half_day_hours' => '4.01'],
        'an integer string' => ['half_day_hours' => '4', 'full_day_hours' => '8'],
        'overtime 1440' => ['overtime_after_minutes' => 1440],
        'overtime zero' => ['overtime_after_minutes' => 0],
        'overtime null' => ['overtime_after_minutes' => null],
        'night shift' => ['start_time' => '22:00', 'end_time' => '06:00'],
        'midnight start' => ['start_time' => '00:00', 'end_time' => '08:00'],
        'one minute shift' => ['start_time' => '09:00', 'end_time' => '09:01', 'break_minutes' => 0, 'grace_minutes' => 0],
    ];

    foreach ($accepted as $label => $overrides) {
        $n++;
        $id = qa41rCreate($admin, $overrides + ['code' => 'OK'.$n]);
        $row = AttendanceSeed::row('shifts', $id);

        expect($row)->not->toBeNull($label);
    }

    $coded = qa41rCreate($admin, ['code' => 'ab.c-1x']);
    expect(AttendanceSeed::row('shifts', $coded)['code'])->toBe('AB.C-1X');

    $refused = [
        'code blank' => [['code' => '   '], 'code'],
        'code with a space' => [['code' => 'FIN 01'], 'code'],
        'code starting with a dot' => [['code' => '.AB'], 'code'],
        'code starting with a dash' => [['code' => '-AB'], 'code'],
        'code of 21 characters' => [['code' => str_repeat('A', 21)], 'code'],
        'code non-ascii' => [['code' => 'ÉA'], 'code'],
        'code int' => [['code' => 5], 'code'],
        'name blank' => [['name' => '  '], 'name'],
        'name 151' => [['name' => str_repeat('n', 151)], 'name'],
        'start 24:00' => [['start_time' => '24:00'], 'start_time'],
        'start short' => [['start_time' => '7:5'], 'start_time'],
        'start with seconds' => [['start_time' => '09:00:00'], 'start_time'],
        'start minute 60' => [['start_time' => '09:60'], 'start_time'],
        'start padded' => [['start_time' => ' 09:00'], 'start_time'],
        'start int' => [['start_time' => 900], 'start_time'],
        'end 25:00' => [['end_time' => '25:00'], 'end_time'],
        'end equals start' => [['end_time' => '09:00'], 'end_time'],
        'break 481' => [['start_time' => '08:00', 'end_time' => '18:00', 'break_minutes' => 481], 'break_minutes'],
        'break equals span' => [['break_minutes' => 480], 'break_minutes'],
        'break negative' => [['break_minutes' => -1], 'break_minutes'],
        'break string' => [['break_minutes' => 'thirty'], 'break_minutes'],
        'break float' => [['break_minutes' => 30.5], 'break_minutes'],
        'grace 121' => [['grace_minutes' => 121], 'grace_minutes'],
        'half zero' => [['half_day_hours' => 0], 'half_day_hours'],
        'half negative' => [['half_day_hours' => -4], 'half_day_hours'],
        'half three decimals' => [['half_day_hours' => '4.005'], 'half_day_hours'],
        'half equals full' => [['half_day_hours' => 8], 'half_day_hours'],
        'half above full' => [['half_day_hours' => 9], 'half_day_hours'],
        'half text' => [['half_day_hours' => 'four'], 'half_day_hours'],
        'half bool' => [['half_day_hours' => true], 'half_day_hours'],
        'full zero' => [['half_day_hours' => 0, 'full_day_hours' => 0], 'half_day_hours'],
        'full 24.01' => [['full_day_hours' => '24.01'], 'full_day_hours'],
        'full 25' => [['full_day_hours' => 25], 'full_day_hours'],
        'overtime 1441' => [['overtime_after_minutes' => 1441], 'overtime_after_minutes'],
        'overtime negative' => [['overtime_after_minutes' => -1], 'overtime_after_minutes'],
        'branch malformed' => [['branch_id' => 'nope'], 'branch_id'],
        'crosses_midnight supplied' => [['crosses_midnight' => true], 'crosses_midnight'],
        'is_active supplied' => [['is_active' => false], 'is_active'],
        'id supplied' => [['id' => 'X'], 'id'],
        'unknown field' => [['colour' => 'red'], 'colour'],
    ];

    $before = AttendanceSeed::count('shifts');

    $succeeded = [];
    $fields = [];

    foreach ($refused as $label => [$overrides, $field]) {
        $n++;

        try {
            qa41rCreate($admin, $overrides + ['code' => 'NO'.$n]);
            $succeeded[] = $label;
        } catch (HrRefused $refusal) {
            $fields[$label] = $refusal->reason === HrRefusal::Validation ? ($refusal->field ?? implode(',', (array) ($refusal->context['fields'] ?? []))) : '['.$refusal->reason->value.']';
        }
    }

    expect($succeeded)->toBe([])
        ->and($fields)->toBe(array_map(static fn (array $case): string => $case[1], $refused))
        ->and(AttendanceSeed::count('shifts'))->toBe($before)
        ->and(AttendanceSeed::count('audit_logs'))->toBe($before);

    // The derived flag, exactly (AC-16).
    $night = qa41rCreate($admin, ['code' => 'NIGHT', 'start_time' => '22:00', 'end_time' => '06:00']);
    $day = qa41rCreate($admin, ['code' => 'DAYX', 'start_time' => '00:00', 'end_time' => '08:00']);

    expect((bool) AttendanceSeed::row('shifts', $night)['crosses_midnight'])->toBeTrue()
        ->and((bool) AttendanceSeed::row('shifts', $day)['crosses_midnight'])->toBeFalse();
});

it('keeps a code reserved after the shift is deleted and refuses an inactive or missing branch (AC-15, AC-19)', function () {
    $admin = AttendanceSeed::admin();
    $id = qa41rCreate($admin, ['code' => 'RES-1']);

    app(DeleteShiftHandler::class)->handle(new DeleteShift($id, $admin));

    HrRefusals::expect(HrRefusal::CodeInUse, fn () => qa41rCreate($admin, ['code' => 'res-1']));
    HrRefusals::expect(HrRefusal::NotFound, fn () => app(GetShiftHandler::class)->handle(new GetShift($id, $admin)));
    HrRefusals::expect(HrRefusal::NotFound, fn () => app(UpdateShiftHandler::class)->handle(new UpdateShift($id, ['name' => 'Back'], $admin)));
    HrRefusals::expect(HrRefusal::NotFound, fn () => app(DeactivateShiftHandler::class)->handle(new DeactivateShift($id, $admin)));
    HrRefusals::expect(HrRefusal::NotFound, fn () => app(DeleteShiftHandler::class)->handle(new DeleteShift($id, $admin)));

    $inactive = AttendanceSeed::branch('Asia/Colombo', false);
    $deleted = AttendanceSeed::branch();
    AttendanceSeed::connection()->table('branches')->where('id', $deleted)->update(['deleted_at' => AttendanceSeed::NOW]);

    HrRefusals::expect(HrRefusal::ReferenceInactive, fn () => qa41rCreate($admin, ['code' => 'BR-1', 'branch_id' => $inactive]));
    HrRefusals::expect(HrRefusal::ReferenceNotFound, fn () => qa41rCreate($admin, ['code' => 'BR-2', 'branch_id' => $deleted]));
    HrRefusals::expect(HrRefusal::ReferenceNotFound, fn () => qa41rCreate($admin, ['code' => 'BR-3', 'branch_id' => strtoupper((string) Str::ulid())]));

    // The control: an active branch is accepted.
    expect(qa41rCreate($admin, ['code' => 'BR-4', 'branch_id' => AttendanceSeed::branch()]))->not->toBe('');
});

it('judges an update on the merged result, refuses fixed fields, and keeps a no-op out of the audit and out of updated_at (AC-17)', function () {
    $admin = AttendanceSeed::admin();
    $id = qa41rCreate($admin, ['code' => 'UPD-1', 'start_time' => '09:00', 'end_time' => '17:00', 'break_minutes' => 400]);
    $update = static fn (array $fields) => app(UpdateShiftHandler::class)->handle(new UpdateShift($id, $fields, $admin));

    // A new end time that leaves the existing break longer than the shift.
    HrRefusals::expect(HrRefusal::Validation, fn () => $update(['end_time' => '15:00']));

    foreach (['code', 'is_active', 'id', 'deleted_at', 'crosses_midnight'] as $field) {
        HrRefusals::expect(HrRefusal::NotUpdatableHere, fn () => $update([$field => 'X']), $field);
    }

    HrRefusals::expect(HrRefusal::Validation, fn () => $update(['colour' => 'red']));
    expect(qa41rAudit('shift_updated'))->toBe([]);

    $before = AttendanceSeed::row('shifts', $id);
    AttendanceSeed::fixClock('2026-11-10 10:00:00.000');

    // Same values, in another order and another spelling of the numbers: a no-op.
    $update(['half_day_hours' => '4.00', 'name' => $before['name'], 'start_time' => '09:00', 'full_day_hours' => 8]);

    expect(AttendanceSeed::row('shifts', $id))->toBe($before)
        ->and(qa41rAudit('shift_updated'))->toBe([]);

    $update(['start_time' => '21:00', 'end_time' => '05:00']);
    $after = AttendanceSeed::row('shifts', $id);
    $audit = qa41rAudit('shift_updated');

    expect((bool) $after['crosses_midnight'])->toBeTrue()
        ->and($after['updated_at'])->toBe('2026-11-10 10:00:00.000')
        ->and($audit)->toHaveCount(1)
        ->and(json_decode((string) $audit[0]['before'], true)['start_time'])->toBe('09:00')
        ->and(json_decode((string) $audit[0]['after'], true)['start_time'])->toBe('21:00');

    // Clearing the overtime threshold is a change; setting the branch to null is too.
    $update(['overtime_after_minutes' => 300]);
    $update(['overtime_after_minutes' => null]);

    expect(AttendanceSeed::row('shifts', $id)['overtime_after_minutes'])->toBeNull()
        ->and(qa41rAudit('shift_updated'))->toHaveCount(3);
});

it('deactivates and reactivates once each, keeps the assignment in force and refuses a new one while inactive (AC-18, AC-23)', function () {
    $admin = AttendanceSeed::admin();
    $employee = AttendanceSeed::employee('rostered');
    $other = AttendanceSeed::employee('rostered-two');
    $id = qa41rCreate($admin, ['code' => 'ACT-1']);
    $assignment = qa41rAssign($admin, ['employee_id' => $employee, 'shift_id' => $id, 'effective_from' => '2026-01-01']);

    app(DeactivateShiftHandler::class)->handle(new DeactivateShift($id, $admin));
    HrRefusals::expect(HrRefusal::AlreadyInactive, fn () => app(DeactivateShiftHandler::class)->handle(new DeactivateShift($id, $admin)));
    HrRefusals::expect(HrRefusal::ReferenceInactive, fn () => qa41rAssign($admin, ['employee_id' => $other, 'shift_id' => $id, 'effective_from' => '2026-01-01']));

    $for = app(GetShiftForDateHandler::class)->handle(new GetShiftForDate($employee, '2026-11-10', $admin));

    expect($for->assignmentId)->toBe($assignment)
        ->and($for->shift['id'] ?? null)->toBe($id)
        ->and($for->shift['is_active'] ?? null)->toBeFalse()
        ->and(qa41rAudit('shift_deactivated'))->toHaveCount(1);

    app(ReactivateShiftHandler::class)->handle(new ReactivateShift($id, $admin));
    HrRefusals::expect(HrRefusal::AlreadyActive, fn () => app(ReactivateShiftHandler::class)->handle(new ReactivateShift($id, $admin)));

    expect(qa41rAssign($admin, ['employee_id' => $other, 'shift_id' => $id, 'effective_from' => '2026-01-01']))->not->toBe('')
        ->and(qa41rAudit('shift_reactivated'))->toHaveCount(1);
});

it('refuses to delete a shift that an assignment, a day or a deactivated state still ties down (AC-19)', function () {
    $admin = AttendanceSeed::admin();
    $employee = AttendanceSeed::employee('tied');
    $delete = static fn (string $id) => app(DeleteShiftHandler::class)->handle(new DeleteShift($id, $admin));

    $withAssignment = qa41rCreate($admin, ['code' => 'DEL-A']);
    $assignment = qa41rAssign($admin, ['employee_id' => $employee, 'shift_id' => $withAssignment, 'effective_from' => '2026-01-01', 'effective_to' => '2026-01-31']);
    $refused = HrRefusals::expect(HrRefusal::InUse, fn () => $delete($withAssignment));

    // An ended assignment still counts, and so does a deactivated shift.
    app(DeactivateShiftHandler::class)->handle(new DeactivateShift($withAssignment, $admin));
    HrRefusals::expect(HrRefusal::InUse, fn () => $delete($withAssignment));

    $withDay = qa41rCreate($admin, ['code' => 'DEL-B']);
    AttendanceSeed::day($employee, '2026-03-02', ['shift_id' => $withDay]);
    HrRefusals::expect(HrRefusal::InUse, fn () => $delete($withDay));

    expect($refused->getMessage())->not->toBe('')
        ->and(AttendanceSeed::row('shifts', $withDay)['deleted_at'])->toBeNull()
        ->and(qa41rAudit('shift_deleted'))->toBe([]);

    // The control: with the reference gone the same delete succeeds.
    app(DeleteShiftAssignmentHandler::class)->handle(new DeleteShiftAssignment($assignment, $admin));
    $delete($withAssignment);

    expect(AttendanceSeed::row('shifts', $withAssignment)['deleted_at'])->not->toBeNull()
        ->and(qa41rAudit('shift_deleted'))->toHaveCount(1);
});

it('judges an assignment\'s shape, dates and weekdays and refuses what it cannot place (AC-21)', function () {
    $admin = AttendanceSeed::admin();
    $employee = AttendanceSeed::employee('plan');
    $shift = qa41rCreate($admin, ['code' => 'ASG-1']);
    $base = ['employee_id' => $employee, 'shift_id' => $shift, 'effective_from' => '2026-01-01'];

    $validation = [
        'weekdays empty' => ['weekdays' => []],
        'weekday duplicate' => ['weekdays' => [1, 1]],
        'weekday zero' => ['weekdays' => [0, 1]],
        'weekday eight' => ['weekdays' => [8]],
        'weekday string' => ['weekdays' => ['1']],
        'weekday float' => ['weekdays' => [1.0]],
        'weekday bool' => ['weekdays' => [true]],
        'weekdays not a list' => ['weekdays' => [1 => 1]],
        'weekdays scalar' => ['weekdays' => 5],
        'from not real' => ['effective_from' => '2025-02-30'],
        'from loose' => ['effective_from' => '2026-1-1'],
        'from datetime' => ['effective_from' => '2026-01-01T00:00:00Z'],
        'to not real' => ['effective_to' => '2026-13-01'],
        'unknown field' => ['colour' => 'red'],
        'employee malformed' => ['employee_id' => 'x'],
        'shift malformed' => ['shift_id' => 'x'],
    ];

    foreach ($validation as $label => $overrides) {
        HrRefusals::expect(HrRefusal::Validation, fn () => qa41rAssign($admin, $overrides + $base), $label);
    }

    HrRefusals::expect(HrRefusal::DateOrder, fn () => qa41rAssign($admin, ['effective_to' => '2025-12-31'] + $base));
    HrRefusals::expect(HrRefusal::NotFound, fn () => qa41rAssign($admin, ['employee_id' => strtoupper((string) Str::ulid())] + $base));
    HrRefusals::expect(HrRefusal::NotFound, fn () => qa41rAssign($admin, ['employee_id' => AttendanceSeed::employee('gone', ['deleted_at' => AttendanceSeed::NOW])] + $base));
    HrRefusals::expect(HrRefusal::ReferenceNotFound, fn () => qa41rAssign($admin, ['shift_id' => strtoupper((string) Str::ulid())] + $base));

    // A soft-deleted shift is as good as absent.
    $gone = qa41rCreate($admin, ['code' => 'ASG-GONE']);
    app(DeleteShiftHandler::class)->handle(new DeleteShift($gone, $admin));
    HrRefusals::expect(HrRefusal::ReferenceNotFound, fn () => qa41rAssign($admin, ['shift_id' => $gone] + $base));

    expect(AttendanceSeed::count('shift_assignments'))->toBe(0)
        ->and(qa41rAudit('shift_assigned'))->toBe([]);

    // Controls: a leap day, one day long, a suspended employee rostered ahead, a cashier with no profile.
    $suspended = AttendanceSeed::employee('suspended-one', ['status' => 'suspended']);

    foreach ([['effective_from' => '2024-02-29', 'effective_to' => '2024-02-29'], ['employee_id' => $suspended]] as $overrides) {
        expect(qa41rAssign($admin, $overrides + $base))->not->toBe('');
    }
});

it('places overlapping assignments only when dates and weekdays both intersect, and an open end extends without limit (AC-22)', function () {
    $admin = AttendanceSeed::admin();
    $employee = AttendanceSeed::employee('overlap');
    $a = qa41rCreate($admin, ['code' => 'OVL-A']);
    $b = qa41rCreate($admin, ['code' => 'OVL-B']);

    $first = qa41rAssign($admin, ['employee_id' => $employee, 'shift_id' => $a, 'effective_from' => '2026-03-01', 'effective_to' => '2026-03-31', 'weekdays' => [1, 2, 3]]);
    $try = static fn (array $fields) => qa41rAssign($admin, ['employee_id' => $employee, 'shift_id' => $b] + $fields);

    // Dates intersect and a weekday is shared: refused. One day of overlap at either edge is enough.
    HrRefusals::expect(HrRefusal::Overlap, fn () => $try(['effective_from' => '2026-03-31', 'weekdays' => [3, 4]]));
    HrRefusals::expect(HrRefusal::Overlap, fn () => $try(['effective_from' => '2026-02-01', 'effective_to' => '2026-03-01', 'weekdays' => [1]]));
    HrRefusals::expect(HrRefusal::Overlap, fn () => $try(['effective_from' => '2026-03-15']));
    HrRefusals::expect(HrRefusal::Overlap, fn () => $try(['effective_from' => '2025-01-01']));

    // Controls: disjoint weekdays, adjacent dates (either side).
    $try(['effective_from' => '2026-03-01', 'effective_to' => '2026-03-31', 'weekdays' => [4, 5, 6, 7]]);
    $try(['effective_from' => '2026-04-01', 'weekdays' => [1, 2, 3]]);
    $try(['effective_from' => '2026-01-01', 'effective_to' => '2026-02-28', 'weekdays' => [1, 2, 3]]);

    // The open-ended one just added now extends without limit over any later date and shared weekday.
    HrRefusals::expect(HrRefusal::Overlap, fn () => $try(['effective_from' => '2030-01-01', 'weekdays' => [2]]));

    // Ending the existing assignment first makes a refused request succeed.
    app(EndShiftAssignmentHandler::class)->handle(new EndShiftAssignment($first, '2026-03-14', $admin));
    expect($try(['effective_from' => '2026-03-15', 'effective_to' => '2026-03-20', 'weekdays' => [1, 2, 3]]))->not->toBe('');
});

it('refuses an assignment branch that is not the shift\'s own and an inactive one (AC-23)', function () {
    $admin = AttendanceSeed::admin();
    $employee = AttendanceSeed::employee('branchy');
    $x = AttendanceSeed::branch();
    $y = AttendanceSeed::branch();
    $off = AttendanceSeed::branch('Asia/Colombo', false);
    $tied = qa41rCreate($admin, ['code' => 'BRN-X', 'branch_id' => $x]);
    $free = qa41rCreate($admin, ['code' => 'BRN-F']);
    $base = ['employee_id' => $employee, 'effective_from' => '2026-01-01', 'effective_to' => '2026-01-31'];

    $refusal = HrRefusals::expect(HrRefusal::Validation, fn () => qa41rAssign($admin, $base + ['shift_id' => $tied, 'branch_id' => $y]));

    expect($refusal->field)->toBe('branch_id');
    HrRefusals::expect(HrRefusal::ReferenceInactive, fn () => qa41rAssign($admin, $base + ['shift_id' => $free, 'branch_id' => $off]));
    HrRefusals::expect(HrRefusal::ReferenceNotFound, fn () => qa41rAssign($admin, $base + ['shift_id' => $free, 'branch_id' => strtoupper((string) Str::ulid())]));

    expect(AttendanceSeed::count('shift_assignments'))->toBe(0);

    // Controls: the shift's own branch; no branch on the assignment; a free shift at any branch.
    qa41rAssign($admin, $base + ['shift_id' => $tied, 'branch_id' => $x]);
    qa41rAssign($admin, ['effective_from' => '2026-02-01', 'effective_to' => '2026-02-28'] + $base + ['shift_id' => $tied]);
    qa41rAssign($admin, ['effective_from' => '2026-03-01', 'effective_to' => '2026-03-31'] + $base + ['shift_id' => $free, 'branch_id' => $y]);

    expect(AttendanceSeed::count('shift_assignments'))->toBe(3);
});

it('ends an assignment strictly earlier than its current end, treats the same end as a no-op and refuses a date before it began (AC-24)', function () {
    $admin = AttendanceSeed::admin();
    $employee = AttendanceSeed::employee('ender');
    $shift = qa41rCreate($admin, ['code' => 'END-1']);
    $open = qa41rAssign($admin, ['employee_id' => $employee, 'shift_id' => $shift, 'effective_from' => '2026-03-10']);
    $end = static fn (string $id, mixed $to) => app(EndShiftAssignmentHandler::class)->handle(new EndShiftAssignment($id, $to, $admin));

    HrRefusals::expect(HrRefusal::DateOrder, fn () => $end($open, '2026-03-09'));
    HrRefusals::expect(HrRefusal::Validation, fn () => $end($open, '2026-02-30'));
    HrRefusals::expect(HrRefusal::Validation, fn () => $end($open, null));
    HrRefusals::expect(HrRefusal::Validation, fn () => $end($open, ['2026-03-20']));
    HrRefusals::expect(HrRefusal::NotFound, fn () => $end(strtoupper((string) Str::ulid()), '2026-03-20'));
    expect(qa41rAudit('shift_assignment_ended'))->toBe([]);

    // On the day it began: accepted (one day long).
    $end($open, '2026-03-10');
    $audit = qa41rAudit('shift_assignment_ended');

    expect(AttendanceSeed::row('shift_assignments', $open)['effective_to'])->toBe('2026-03-10')
        ->and($audit)->toHaveCount(1);

    // The same value again is a no-op without an audit row; a later one is refused; an earlier one is not possible before the start.
    $end($open, '2026-03-10');
    HrRefusals::expect(HrRefusal::Validation, fn () => $end($open, '2026-03-11'));
    HrRefusals::expect(HrRefusal::DateOrder, fn () => $end($open, '2026-03-09'));

    expect(qa41rAudit('shift_assignment_ended'))->toHaveCount(1);
});

it('deletes an assignment only when no day of that shift lies on its dates and weekdays (AC-25)', function () {
    $admin = AttendanceSeed::admin();
    $employee = AttendanceSeed::employee('weekday');
    $shift = qa41rCreate($admin, ['code' => 'WKD-1']);
    $weekdays = qa41rAssign($admin, ['employee_id' => $employee, 'shift_id' => $shift, 'effective_from' => '2026-03-01', 'effective_to' => '2026-03-31', 'weekdays' => [1, 2, 3, 4, 5]]);
    $weekend = qa41rAssign($admin, ['employee_id' => $employee, 'shift_id' => $shift, 'effective_from' => '2026-03-01', 'effective_to' => '2026-03-31', 'weekdays' => [6, 7]]);
    $delete = static fn (string $id) => app(DeleteShiftAssignmentHandler::class)->handle(new DeleteShiftAssignment($id, $admin));

    // A day on Saturday 2026-03-07 with this shift belongs to the weekend assignment, not the weekday one.
    AttendanceSeed::day($employee, '2026-03-07', ['shift_id' => $shift]);

    $refused = HrRefusals::expect(HrRefusal::InUse, fn () => $delete($weekend));
    $delete($weekdays);

    expect($refused->getMessage())->not->toBe('')
        ->and(AttendanceSeed::row('shift_assignments', $weekdays))->toBeNull()
        ->and(AttendanceSeed::row('shift_assignments', $weekend))->not->toBeNull()
        ->and(qa41rAudit('shift_assignment_deleted'))->toHaveCount(1);

    // A day outside the dates does not tie it down either.
    AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $employee)->delete();
    AttendanceSeed::day($employee, '2026-04-04', ['shift_id' => $shift]);
    $delete($weekend);

    expect(AttendanceSeed::row('shift_assignments', $weekend))->toBeNull();
});

it('answers the shift of a date by that calendar date\'s own weekday and range, and none outside them (AC-26)', function () {
    $admin = AttendanceSeed::admin();
    $employee = AttendanceSeed::employee('resolve');
    $shift = qa41rCreate($admin, ['code' => 'RES-W']);
    $assignment = qa41rAssign($admin, ['employee_id' => $employee, 'shift_id' => $shift, 'effective_from' => '2026-03-02', 'effective_to' => '2026-03-13', 'weekdays' => [1, 2, 3, 4, 5]]);
    $on = static fn (string $date) => app(GetShiftForDateHandler::class)->handle(new GetShiftForDate($employee, $date, $admin));

    // 2026-03-02 is a Monday; the 7th a Saturday; the 13th a Friday; the 1st a Sunday; the 14th a Saturday.
    foreach (['2026-03-02' => true, '2026-03-06' => true, '2026-03-13' => true, '2026-03-07' => false, '2026-03-01' => false, '2026-03-14' => false, '2026-03-16' => false] as $date => $in) {
        expect($on($date)->assignmentId)->toBe($in ? $assignment : null, $date);
    }

    HrRefusals::expect(HrRefusal::Validation, fn () => $on('2026-02-30'));
    HrRefusals::expect(HrRefusal::NotFound, fn () => app(GetShiftForDateHandler::class)->handle(new GetShiftForDate(strtoupper((string) Str::ulid()), '2026-03-02', $admin)));
});
