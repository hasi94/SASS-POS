<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features\EndShiftAssignment;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Features\EndShiftAssignment\EndShiftAssignment;
use Flexipos\Hr\Attendance\Features\EndShiftAssignment\EndShiftAssignmentHandler;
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
| T-041 plan step 12 - EndShiftAssignment (AC-24, AC-13, AC-73)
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

function attEndAssignment(string $id, mixed $to, ?string $actor = null): void
{
    app(EndShiftAssignmentHandler::class)->handle(
        new EndShiftAssignment($id, $to, $actor ?? AttendanceSeed::actor('ender'.uniqid(), [AttendancePermissions::SHIFTS_ASSIGN])),
    );
}

/**
 * An assignment of a fresh employee from 2026-06-01, open-ended unless `$to` is given.
 */
function attEndable(?string $to = null): string
{
    return AttendanceSeed::assignment(AttendanceSeed::employee('emp'.uniqid()), AttendanceSeed::shift('S'.strtoupper(substr(uniqid(), -8))), [
        'effective_from' => '2026-06-01', 'effective_to' => $to,
    ]);
}

it('ends an open-ended assignment with one audit row showing before and after (AC-24)', function () {
    $id = attEndable();
    $actor = AttendanceSeed::actor('ender', [AttendancePermissions::SHIFTS_ASSIGN]);

    attEndAssignment($id, '2026-12-31', $actor);

    expect(AttendanceSeed::row('shift_assignments', $id))->toMatchArray(['effective_to' => '2026-12-31', 'updated_at' => '2026-11-10 12:00:00.000']);

    $audit = HrSeed::onlyAuditRow();

    expect($audit['action'])->toBe('shift_assignment_ended')
        ->and($audit['subject_type'])->toBe('shift_assignment')
        ->and($audit['subject_id'])->toBe($id)
        ->and($audit['actor_id'])->toBe($actor)
        ->and($audit['before']['effective_to'])->toBeNull()
        ->and($audit['after']['effective_to'])->toBe('2026-12-31');
});

it('ends an assignment on its own first day, but not before it (AC-24)', function () {
    $id = attEndable();

    HrRefusals::expect(HrRefusal::DateOrder, fn () => attEndAssignment($id, '2026-05-31'));

    expect(AttendanceSeed::row('shift_assignments', $id)['effective_to'])->toBeNull()
        ->and(HrSeed::audit())->toBe([]);

    attEndAssignment($id, '2026-06-01');

    expect(AttendanceSeed::row('shift_assignments', $id)['effective_to'])->toBe('2026-06-01');
});

it('shortens an ended assignment but never lengthens it, and treats the current end as a no-op with no audit row (AC-24)', function () {
    $id = attEndable('2026-12-31');

    // The current value: succeeds, writes nothing, leaves updated_at alone.
    attEndAssignment($id, '2026-12-31');

    expect(AttendanceSeed::row('shift_assignments', $id)['updated_at'])->toBe(AttendanceSeed::NOW)
        ->and(HrSeed::audit())->toBe([]);

    // Later than the current end: refused, nothing changes.
    HrRefusals::expect(HrRefusal::Validation, fn () => attEndAssignment($id, '2027-01-01'));

    expect(AttendanceSeed::row('shift_assignments', $id)['effective_to'])->toBe('2026-12-31')
        ->and(HrSeed::audit())->toBe([]);

    // Earlier: accepted and audited.
    attEndAssignment($id, '2026-12-30');

    expect(AttendanceSeed::row('shift_assignments', $id)['effective_to'])->toBe('2026-12-30')
        ->and(HrSeed::audit())->toHaveCount(1);
});

it('refuses a date that is not a real calendar date, a non-string and a missing one as validation (AC-24)', function (mixed $to) {
    $id = attEndable();

    HrRefusals::expect(HrRefusal::Validation, fn () => attEndAssignment($id, $to));

    expect(AttendanceSeed::row('shift_assignments', $id)['effective_to'])->toBeNull();
})->with([
    'a February 30th' => ['2026-02-30'],
    'a date with a time' => ['2026-12-31 10:00:00'],
    'null' => [null],
    'an integer' => [20261231],
    'an array' => [['2026-12-31']],
]);

it('refuses an unknown assignment as not_found and a malformed id as validation, even for an unreadable date (AC-24)', function () {
    HrRefusals::expect(HrRefusal::NotFound, fn () => attEndAssignment(strtoupper((string) Str::ulid()), '2026-12-31'));
    HrRefusals::expect(HrRefusal::Validation, fn () => attEndAssignment('nope', '2026-12-31'));
    HrRefusals::expect(HrRefusal::Validation, fn () => attEndAssignment(strtoupper((string) Str::ulid()), 'tomorrow'));
});

it('rewrites no day that was already derived (AC-13, AC-24)', function () {
    $employee = AttendanceSeed::employee('worker');
    $shift = AttendanceSeed::shift('END1');
    $id = AttendanceSeed::assignment($employee, $shift, ['effective_from' => '2026-06-01']);
    AttendanceSeed::day($employee, '2026-11-09', ['shift_id' => $shift, 'worked_minutes' => 480, 'status' => 'present']);

    $days = AttendanceSeed::snapshot('attendance_days');

    attEndAssignment($id, '2026-11-01');

    expect(AttendanceSeed::snapshot('attendance_days'))->toBe($days);
});

it('locks the employee row first, then reads the assignment under its own lock (Ruling 4)', function () {
    $id = attEndable();

    $inside = AttendanceLockProbe::inTransaction(AttendanceLockProbe::during(fn () => attEndAssignment($id, '2026-12-31')));

    expect(AttendanceLockProbe::firstOn($inside, 'employees'))->toBe(0)
        ->and($inside[0])->toContain(LockMarkingGrammar::FOR_UPDATE)
        ->and(AttendanceLockProbe::firstOn($inside, 'shift_assignments'))->toBe(1)
        ->and($inside[1])->toContain(LockMarkingGrammar::FOR_UPDATE);
});

it('persists neither the change nor its audit row when a failure arrives after both were written (AC-73)', function () {
    $id = attEndable();
    $actor = AttendanceSeed::actor('ender', [AttendancePermissions::SHIFTS_ASSIGN]);

    expect(fn () => HrFailingAudit::during(fn () => attEndAssignment($id, '2026-12-31', $actor)))->toThrow(\RuntimeException::class);

    expect(AttendanceSeed::row('shift_assignments', $id)['effective_to'])->toBeNull()
        ->and(HrSeed::audit())->toBe([]);

    attEndAssignment($id, '2026-12-31', $actor);

    expect(AttendanceSeed::row('shift_assignments', $id)['effective_to'])->toBe('2026-12-31')
        ->and(HrSeed::audit())->toHaveCount(1);
});
