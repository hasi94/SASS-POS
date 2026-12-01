<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features\DeleteShiftAssignment;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Features\DeleteShiftAssignment\DeleteShiftAssignment;
use Flexipos\Hr\Attendance\Features\DeleteShiftAssignment\DeleteShiftAssignmentHandler;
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
| T-041 plan step 12 - DeleteShiftAssignment (AC-25, AC-73)
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');
    AttendanceSeed::fixClock('2026-11-10 12:00:00.000');
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

function attDeleteAssignment(string $id, ?string $actor = null): void
{
    app(DeleteShiftAssignmentHandler::class)->handle(
        new DeleteShiftAssignment($id, $actor ?? AttendanceSeed::actor('remover'.uniqid(), [AttendancePermissions::SHIFTS_ASSIGN])),
    );
}

it('removes an assignment no day used and writes one audit row with its before (AC-25)', function () {
    $employee = AttendanceSeed::employee('worker');
    $shift = AttendanceSeed::shift('DA1');
    $id = AttendanceSeed::assignment($employee, $shift, ['weekdays' => [1, 2]]);
    $actor = AttendanceSeed::actor('remover', [AttendancePermissions::SHIFTS_ASSIGN]);

    attDeleteAssignment($id, $actor);

    expect(AttendanceSeed::row('shift_assignments', $id))->toBeNull();

    $audit = HrSeed::onlyAuditRow();

    expect($audit['action'])->toBe('shift_assignment_deleted')
        ->and($audit['subject_type'])->toBe('shift_assignment')
        ->and($audit['subject_id'])->toBe($id)
        ->and($audit['actor_id'])->toBe($actor)
        ->and($audit['after'])->toBeNull()
        ->and($audit['before'])->toMatchArray(['employee_id' => $employee, 'shift_id' => $shift, 'weekdays' => [1, 2]]);
});

it('refuses while a day of that employee and shift lies in its range and weekdays, and succeeds once that day is gone (AC-25)', function () {
    $employee = AttendanceSeed::employee('worker');
    $shift = AttendanceSeed::shift('DA2');
    // 2026-11-10 is a Tuesday (ISO weekday 2).
    $id = AttendanceSeed::assignment($employee, $shift, ['effective_from' => '2026-11-01', 'effective_to' => '2026-11-30', 'weekdays' => [1, 2]]);
    $day = AttendanceSeed::day($employee, '2026-11-10', ['shift_id' => $shift]);

    $refused = HrRefusals::expect(HrRefusal::InUse, fn () => attDeleteAssignment($id));

    expect($refused->context['referrers'])->toBe(['attendance_days' => 1])
        ->and(AttendanceSeed::row('shift_assignments', $id))->not->toBeNull()
        ->and(HrSeed::audit())->toBe([]);

    AttendanceSeed::connection()->table('attendance_days')->where('id', $day)->delete();

    attDeleteAssignment($id);

    expect(AttendanceSeed::row('shift_assignments', $id))->toBeNull();
});

it('is not stopped by a day outside the range, outside the weekdays, of another shift or of another employee (AC-25)', function () {
    $employee = AttendanceSeed::employee('worker');
    $other = AttendanceSeed::employee('other');
    $shift = AttendanceSeed::shift('DA3');
    $otherShift = AttendanceSeed::shift('DA4');
    $id = AttendanceSeed::assignment($employee, $shift, ['effective_from' => '2026-11-01', 'effective_to' => '2026-11-30', 'weekdays' => [1, 2]]);

    AttendanceSeed::day($employee, '2026-10-27', ['shift_id' => $shift]);   // a Tuesday, before the range
    AttendanceSeed::day($employee, '2026-12-01', ['shift_id' => $shift]);   // a Tuesday, after the range
    AttendanceSeed::day($employee, '2026-11-11', ['shift_id' => $shift]);   // a Wednesday, outside the weekdays
    AttendanceSeed::day($employee, '2026-11-10', ['shift_id' => $otherShift]);
    AttendanceSeed::day($other, '2026-11-10', ['shift_id' => $shift]);

    attDeleteAssignment($id);

    expect(AttendanceSeed::row('shift_assignments', $id))->toBeNull();
});

it('stops at the last day of the range and the first, both counted (AC-25)', function (string $date) {
    $employee = AttendanceSeed::employee('worker');
    $shift = AttendanceSeed::shift('DA5');
    $id = AttendanceSeed::assignment($employee, $shift, ['effective_from' => '2026-11-02', 'effective_to' => '2026-11-30', 'weekdays' => [1, 2]]);
    AttendanceSeed::day($employee, $date, ['shift_id' => $shift]);

    HrRefusals::expect(HrRefusal::InUse, fn () => attDeleteAssignment($id));
})->with([
    'the first day, a Monday' => ['2026-11-02'],
    'the last day, a Monday' => ['2026-11-30'],
]);

it('counts an open-ended assignment\'s days without an end (AC-25)', function () {
    $employee = AttendanceSeed::employee('worker');
    $shift = AttendanceSeed::shift('DA6');
    $id = AttendanceSeed::assignment($employee, $shift, ['effective_from' => '2026-01-01']);
    AttendanceSeed::day($employee, '2031-03-04', ['shift_id' => $shift]);

    HrRefusals::expect(HrRefusal::InUse, fn () => attDeleteAssignment($id));
});

it('refuses an unknown assignment as not_found and a malformed id as validation (AC-25)', function () {
    HrRefusals::expect(HrRefusal::NotFound, fn () => attDeleteAssignment(strtoupper((string) Str::ulid())));
    HrRefusals::expect(HrRefusal::Validation, fn () => attDeleteAssignment('nope'));
});

it('locks the employee row first, then reads the assignment and the days under locks (Ruling 4)', function () {
    $employee = AttendanceSeed::employee('worker');
    $id = AttendanceSeed::assignment($employee, AttendanceSeed::shift('DA7'));

    $inside = AttendanceLockProbe::inTransaction(AttendanceLockProbe::during(fn () => attDeleteAssignment($id)));

    expect(AttendanceLockProbe::firstOn($inside, 'employees'))->toBe(0)
        ->and($inside[0])->toContain(LockMarkingGrammar::FOR_UPDATE)
        ->and(AttendanceLockProbe::firstOn($inside, 'shift_assignments'))->toBe(1)
        ->and($inside[1])->toContain(LockMarkingGrammar::FOR_UPDATE)
        ->and(AttendanceLockProbe::firstOn($inside, 'attendance_days'))->toBe(2)
        ->and($inside[2])->toContain(LockMarkingGrammar::SHARED);
});

it('persists neither the delete nor its audit row when a failure arrives after both were written (AC-73)', function () {
    $id = AttendanceSeed::assignment(AttendanceSeed::employee('worker'), AttendanceSeed::shift('DA8'));
    $actor = AttendanceSeed::actor('remover', [AttendancePermissions::SHIFTS_ASSIGN]);

    expect(fn () => HrFailingAudit::during(fn () => attDeleteAssignment($id, $actor)))->toThrow(\RuntimeException::class);

    expect(AttendanceSeed::row('shift_assignments', $id))->not->toBeNull()
        ->and(HrSeed::audit())->toBe([]);

    attDeleteAssignment($id, $actor);

    expect(AttendanceSeed::row('shift_assignments', $id))->toBeNull()
        ->and(HrSeed::audit())->toHaveCount(1);
});
