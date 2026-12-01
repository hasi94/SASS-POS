<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features\AssignShift;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Features\AssignShift\AssignShift;
use Flexipos\Hr\Attendance\Features\AssignShift\AssignShiftHandler;
use Flexipos\Hr\Attendance\Features\EndShiftAssignment\EndShiftAssignment;
use Flexipos\Hr\Attendance\Features\EndShiftAssignment\EndShiftAssignmentHandler;
use Flexipos\Hr\Attendance\Features\GetShiftForDate\GetShiftForDate;
use Flexipos\Hr\Attendance\Features\GetShiftForDate\GetShiftForDateHandler;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceLockProbe;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Attendance\Support\LockMarkingGrammar;
use Flexipos\Hr\Tests\Support\HrFailingAudit;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 12 - AssignShift (AC-21 to AC-23, AC-73, Ruling 4)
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

/**
 * @param  array<array-key, mixed>  $fields
 */
function attAssignShift(array $fields, ?string $actor = null): string
{
    return app(AssignShiftHandler::class)->handle(
        new AssignShift($fields, $actor ?? AttendanceSeed::actor('assigner'.uniqid(), [AttendancePermissions::SHIFTS_ASSIGN])),
    )->assignmentId;
}

/**
 * @return array{employee: string, shift: string}
 */
function attAssignWorld(): array
{
    return ['employee' => AttendanceSeed::employee('worker'), 'shift' => AttendanceSeed::shift('ASG1')];
}

it('creates the assignment as supplied with one audit row, for an employee with no profile (AC-21)', function () {
    $w = attAssignWorld();
    $branch = AttendanceSeed::branch();
    $actor = AttendanceSeed::actor('assigner', [AttendancePermissions::SHIFTS_ASSIGN]);

    $id = attAssignShift([
        'employee_id' => strtolower($w['employee']), 'shift_id' => $w['shift'], 'effective_from' => '2026-12-01',
        'effective_to' => '2027-03-31', 'weekdays' => [1, 3, 5], 'branch_id' => $branch,
    ], $actor);

    expect(AttendanceSeed::row('shift_assignments', $id))->toMatchArray([
        'employee_id' => $w['employee'], 'shift_id' => $w['shift'], 'effective_from' => '2026-12-01',
        'effective_to' => '2027-03-31', 'weekdays' => '[1,3,5]', 'branch_id' => $branch,
        'created_at' => AttendanceSeed::NOW, 'updated_at' => AttendanceSeed::NOW,
    ]);

    $audit = HrSeed::onlyAuditRow();

    expect($audit['action'])->toBe('shift_assigned')
        ->and($audit['subject_type'])->toBe('shift_assignment')
        ->and($audit['subject_id'])->toBe($id)
        ->and($audit['actor_id'])->toBe($actor)
        ->and($audit['before'])->toBeNull()
        ->and($audit['after'])->toMatchArray(['employee_id' => $w['employee'], 'shift_id' => $w['shift'], 'weekdays' => [1, 3, 5]]);
});

it('defaults the weekdays to all seven and the end and branch to none (AC-21)', function () {
    $w = attAssignWorld();

    $id = attAssignShift(['employee_id' => $w['employee'], 'shift_id' => $w['shift'], 'effective_from' => '2026-12-01']);

    expect(AttendanceSeed::row('shift_assignments', $id))->toMatchArray(['weekdays' => '[1,2,3,4,5,6,7]', 'effective_to' => null, 'branch_id' => null]);
});

it('rosters a suspended employee ahead of time (AC-21)', function () {
    $w = attAssignWorld();
    $suspended = AttendanceSeed::employee('suspended', ['status' => 'suspended']);

    attAssignShift(['employee_id' => $suspended, 'shift_id' => $w['shift'], 'effective_from' => '2026-12-01']);

    expect(AttendanceSeed::count('shift_assignments'))->toBe(1);
});

it('refuses an unknown or soft-deleted employee, shift or branch with the reason AC-21 names, writing nothing', function () {
    $w = attAssignWorld();
    $gone = AttendanceSeed::employee('gone', ['deleted_at' => AttendanceSeed::NOW]);
    $goneShift = AttendanceSeed::shift('GONE1', ['deleted_at' => AttendanceSeed::NOW]);
    $off = AttendanceSeed::shift('OFF1', ['is_active' => false]);
    $base = ['employee_id' => $w['employee'], 'shift_id' => $w['shift'], 'effective_from' => '2026-12-01'];

    HrRefusals::expect(HrRefusal::NotFound, fn () => attAssignShift(['employee_id' => strtoupper((string) Str::ulid())] + $base));
    HrRefusals::expect(HrRefusal::NotFound, fn () => attAssignShift(['employee_id' => $gone] + $base));
    HrRefusals::expect(HrRefusal::ReferenceNotFound, fn () => attAssignShift(['shift_id' => strtoupper((string) Str::ulid())] + $base));
    HrRefusals::expect(HrRefusal::ReferenceNotFound, fn () => attAssignShift(['shift_id' => $goneShift] + $base));
    HrRefusals::expect(HrRefusal::ReferenceInactive, fn () => attAssignShift(['shift_id' => $off] + $base));

    expect(AttendanceSeed::count('shift_assignments'))->toBe(0)
        ->and(HrSeed::audit())->toBe([]);
});

it('refuses invalid input as AC-21 states, naming the field, writing nothing (AC-21)', function (array $override, HrRefusal $reason, string $field) {
    $w = attAssignWorld();
    $body = ['employee_id' => $w['employee'], 'shift_id' => $w['shift'], 'effective_from' => '2026-12-01'];

    $refused = HrRefusals::expect($reason, fn () => attAssignShift($override + $body));

    expect($refused->field === $field || in_array($field, (array) ($refused->context['fields'] ?? []), true))->toBeTrue("named [{$refused->field}]")
        ->and(AttendanceSeed::count('shift_assignments'))->toBe(0)
        ->and(HrSeed::audit())->toBe([])
        ->and($refused->getMessage())->not->toContain('SECRET');
})->with([
    'effective_to before effective_from' => [['effective_to' => '2026-11-30'], HrRefusal::DateOrder, 'effective_to'],
    'empty weekdays' => [['weekdays' => []], HrRefusal::Validation, 'weekdays'],
    'a duplicate weekday' => [['weekdays' => [1, 1]], HrRefusal::Validation, 'weekdays'],
    'weekday 0' => [['weekdays' => [0, 1]], HrRefusal::Validation, 'weekdays'],
    'weekday 8' => [['weekdays' => [8]], HrRefusal::Validation, 'weekdays'],
    'a string weekday' => [['weekdays' => ['1']], HrRefusal::Validation, 'weekdays'],
    'a float weekday' => [['weekdays' => [1.0]], HrRefusal::Validation, 'weekdays'],
    'weekdays not a list' => [['weekdays' => ['a' => 1]], HrRefusal::Validation, 'weekdays'],
    'not a real date' => [['effective_from' => '2025-02-30'], HrRefusal::Validation, 'effective_from'],
    'a date with a time' => [['effective_from' => '2026-12-01 00:00:00'], HrRefusal::Validation, 'effective_from'],
    'end not a real date' => [['effective_to' => '2026-13-01'], HrRefusal::Validation, 'effective_to'],
    'malformed employee id' => [['employee_id' => 'nope'], HrRefusal::Validation, 'employee_id'],
    'malformed shift id' => [['shift_id' => 7], HrRefusal::Validation, 'shift_id'],
    'malformed branch id' => [['branch_id' => 'nope'], HrRefusal::Validation, 'branch_id'],
    'an unknown field' => [['colour' => 'SECRET'], HrRefusal::Validation, 'colour'],
    'an id supplied' => [['id' => '01HZZZZZZZZZZZZZZZZZZZZZZZ'], HrRefusal::Validation, 'id'],
]);

it('refuses a missing required field (AC-21)', function (string $field) {
    $w = attAssignWorld();
    $body = ['employee_id' => $w['employee'], 'shift_id' => $w['shift'], 'effective_from' => '2026-12-01'];
    unset($body[$field]);

    expect(HrRefusals::expect(HrRefusal::Validation, fn () => attAssignShift($body))->field)->toBe($field);
})->with(['employee_id', 'shift_id', 'effective_from']);

it('accepts the controls beside AC-21 refusals: one-day range, a leap day (AC-21)', function () {
    $w = attAssignWorld();

    $oneDay = attAssignShift(['employee_id' => $w['employee'], 'shift_id' => $w['shift'], 'effective_from' => '2028-02-29', 'effective_to' => '2028-02-29']);

    expect(AttendanceSeed::row('shift_assignments', $oneDay))->toMatchArray(['effective_from' => '2028-02-29', 'effective_to' => '2028-02-29']);
});

it('refuses an assignment overlapping another on dates and weekdays, and accepts the controls (AC-22)', function () {
    $w = attAssignWorld();
    $base = ['employee_id' => $w['employee'], 'shift_id' => $w['shift']];

    $first = attAssignShift($base + ['effective_from' => '2026-12-01', 'effective_to' => '2026-12-31', 'weekdays' => [1, 2, 3]]);

    // Same dates and a shared weekday: refused, nothing changes.
    $refused = HrRefusals::expect(HrRefusal::Overlap, fn () => attAssignShift($base + ['effective_from' => '2026-12-15', 'effective_to' => '2027-01-15', 'weekdays' => [3, 4]]));

    expect(AttendanceSeed::count('shift_assignments'))->toBe(1)
        ->and(HrSeed::audit())->toHaveCount(1)
        ->and($refused->getMessage())->not->toContain($first);

    // The controls: disjoint weekdays on the same dates; adjacent dates on the same weekdays.
    attAssignShift($base + ['effective_from' => '2026-12-01', 'effective_to' => '2026-12-31', 'weekdays' => [4, 5]]);
    attAssignShift($base + ['effective_from' => '2027-01-01', 'effective_to' => '2027-01-31', 'weekdays' => [1, 2, 3]]);
    attAssignShift($base + ['effective_from' => '2026-11-01', 'effective_to' => '2026-11-30', 'weekdays' => [1, 2, 3]]);

    expect(AttendanceSeed::count('shift_assignments'))->toBe(4);
});

it('treats an open-ended assignment as extending without end, and an ended one as making room (AC-22)', function () {
    $w = attAssignWorld();
    $base = ['employee_id' => $w['employee'], 'shift_id' => $w['shift'], 'weekdays' => [1]];

    $open = attAssignShift($base + ['effective_from' => '2026-12-01']);

    HrRefusals::expect(HrRefusal::Overlap, fn () => attAssignShift($base + ['effective_from' => '2031-06-01', 'effective_to' => '2031-06-30']));
    HrRefusals::expect(HrRefusal::Overlap, fn () => attAssignShift($base + ['effective_from' => '2026-11-01']));

    // Ending the existing one first makes the refused request succeed.
    app(EndShiftAssignmentHandler::class)->handle(new EndShiftAssignment($open, '2026-12-31', AttendanceSeed::actor('ender', [AttendancePermissions::SHIFTS_ASSIGN])));

    attAssignShift($base + ['effective_from' => '2031-06-01', 'effective_to' => '2031-06-30']);

    expect(AttendanceSeed::count('shift_assignments'))->toBe(2);
});

it('does not overlap two different employees on the same dates (AC-22)', function () {
    $w = attAssignWorld();
    $other = AttendanceSeed::employee('other');

    attAssignShift(['employee_id' => $w['employee'], 'shift_id' => $w['shift'], 'effective_from' => '2026-12-01']);
    attAssignShift(['employee_id' => $other, 'shift_id' => $w['shift'], 'effective_from' => '2026-12-01']);

    expect(AttendanceSeed::count('shift_assignments'))->toBe(2);
});

it('judges shift and assignment branches as AC-23 states (AC-23)', function () {
    $w = attAssignWorld();
    $x = AttendanceSeed::branch();
    $y = AttendanceSeed::branch();
    $inactive = AttendanceSeed::branch('Asia/Colombo', false);
    $atX = AttendanceSeed::shift('BRX', ['branch_id' => $x]);

    // A shift with a branch refuses an assignment at a different one.
    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => attAssignShift(['employee_id' => $w['employee'], 'shift_id' => $atX, 'effective_from' => '2026-12-01', 'branch_id' => $y]));

    expect($refused->field)->toBe('branch_id')
        ->and(AttendanceSeed::count('shift_assignments'))->toBe(0);

    // The same branch, and none, are accepted.
    attAssignShift(['employee_id' => $w['employee'], 'shift_id' => $atX, 'effective_from' => '2026-12-01', 'effective_to' => '2026-12-31', 'branch_id' => $x]);
    attAssignShift(['employee_id' => $w['employee'], 'shift_id' => $atX, 'effective_from' => '2027-01-01', 'effective_to' => '2027-01-31']);

    // A shift with no branch accepts any assignment branch.
    attAssignShift(['employee_id' => $w['employee'], 'shift_id' => $w['shift'], 'effective_from' => '2027-02-01', 'effective_to' => '2027-02-28', 'branch_id' => $y]);

    // The assignment's branch must exist and be active.
    HrRefusals::expect(HrRefusal::ReferenceNotFound, fn () => attAssignShift(['employee_id' => $w['employee'], 'shift_id' => $w['shift'], 'effective_from' => '2027-03-01', 'branch_id' => strtoupper((string) Str::ulid())]));
    HrRefusals::expect(HrRefusal::ReferenceInactive, fn () => attAssignShift(['employee_id' => $w['employee'], 'shift_id' => $w['shift'], 'effective_from' => '2027-03-01', 'branch_id' => $inactive]));

    AttendanceSeed::connection()->table('branches')->where('id', $inactive)->update(['is_active' => true]);

    attAssignShift(['employee_id' => $w['employee'], 'shift_id' => $w['shift'], 'effective_from' => '2027-03-01', 'branch_id' => $inactive]);

    expect(AttendanceSeed::count('shift_assignments'))->toBe(4);
});

it('keeps an assignment in force for later days after its shift is deactivated (AC-23)', function () {
    $w = attAssignWorld();

    attAssignShift(['employee_id' => $w['employee'], 'shift_id' => $w['shift'], 'effective_from' => '2026-12-01']);
    AttendanceSeed::connection()->table('shifts')->where('id', $w['shift'])->update(['is_active' => false]);

    $answer = app(GetShiftForDateHandler::class)->handle(new GetShiftForDate($w['employee'], '2026-12-02', AttendanceSeed::actor('viewer', [AttendancePermissions::SHIFTS_VIEW])));

    expect($answer->shift['id'])->toBe($w['shift'])
        ->and($answer->shift['is_active'])->toBeFalse();
});

it('opens by locking the employee row exclusively, then the employee\'s assignments, then the shift under a shared lock (Ruling 4)', function () {
    $w = attAssignWorld();

    $log = AttendanceLockProbe::during(fn () => attAssignShift(['employee_id' => $w['employee'], 'shift_id' => $w['shift'], 'effective_from' => '2026-12-01']));
    $inside = AttendanceLockProbe::inTransaction($log);

    $employee = AttendanceLockProbe::firstOn($inside, 'employees');
    $assignments = AttendanceLockProbe::firstOn($inside, 'shift_assignments');
    $shift = AttendanceLockProbe::firstOn($inside, 'shifts');

    expect($employee)->toBe(0)
        ->and($inside[0])->toContain(LockMarkingGrammar::FOR_UPDATE)
        ->and($assignments)->toBe(1)
        ->and($inside[1])->toContain(LockMarkingGrammar::FOR_UPDATE)
        ->and($shift)->toBe(2)
        ->and($inside[2])->toContain(LockMarkingGrammar::SHARED);
});

it('persists neither the assignment nor its audit row when a failure arrives after both were written (AC-73)', function () {
    $w = attAssignWorld();
    $actor = AttendanceSeed::actor('assigner', [AttendancePermissions::SHIFTS_ASSIGN]);
    $body = ['employee_id' => $w['employee'], 'shift_id' => $w['shift'], 'effective_from' => '2026-12-01'];

    expect(fn () => HrFailingAudit::during(fn () => attAssignShift($body, $actor)))->toThrow(\RuntimeException::class);

    expect(AttendanceSeed::count('shift_assignments'))->toBe(0)
        ->and(HrSeed::audit())->toBe([]);

    attAssignShift($body, $actor);

    expect(AttendanceSeed::count('shift_assignments'))->toBe(1)
        ->and(HrSeed::audit())->toHaveCount(1);
});
