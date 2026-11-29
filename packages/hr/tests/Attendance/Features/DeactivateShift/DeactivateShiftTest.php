<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features\DeactivateShift;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Features\AssignShift\AssignShift;
use Flexipos\Hr\Attendance\Features\AssignShift\AssignShiftHandler;
use Flexipos\Hr\Attendance\Features\DeactivateShift\DeactivateShift;
use Flexipos\Hr\Attendance\Features\DeactivateShift\DeactivateShiftHandler;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Support\HrFailingAudit;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 11 - DeactivateShift (AC-18, AC-73)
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

function attDeactivateShift(string $id, ?string $actor = null): void
{
    app(DeactivateShiftHandler::class)->handle(new DeactivateShift($id, $actor ?? AttendanceSeed::actor('deact'.uniqid(), [AttendancePermissions::SHIFTS_MANAGE])));
}

it('deactivates an active shift with one audit row, and leaves its assignments and days alone (AC-18)', function () {
    $employee = AttendanceSeed::employee('e1');
    $id = AttendanceSeed::shift('DEACT1');
    AttendanceSeed::assignment($employee, $id);
    AttendanceSeed::day($employee, '2026-11-09', ['shift_id' => $id]);

    $assignments = AttendanceSeed::snapshot('shift_assignments');
    $days = AttendanceSeed::snapshot('attendance_days');
    $actor = AttendanceSeed::actor('deactivator', [AttendancePermissions::SHIFTS_MANAGE]);

    attDeactivateShift($id, $actor);

    expect(AttendanceSeed::row('shifts', $id))->toMatchArray(['is_active' => 0, 'updated_at' => '2026-11-10 12:00:00.000'])
        ->and(AttendanceSeed::snapshot('shift_assignments'))->toBe($assignments)
        ->and(AttendanceSeed::snapshot('attendance_days'))->toBe($days);

    $audit = HrSeed::onlyAuditRow();

    expect($audit['action'])->toBe('shift_deactivated')
        ->and($audit['subject_type'])->toBe('shift')
        ->and($audit['actor_id'])->toBe($actor)
        ->and($audit['before']['is_active'])->toBeTrue()
        ->and($audit['after']['is_active'])->toBeFalse();
});

it('refuses a second deactivation as already_inactive, with no second audit row (AC-18)', function () {
    $id = AttendanceSeed::shift('DEACT2');

    attDeactivateShift($id);
    HrRefusals::expect(HrRefusal::AlreadyInactive, fn () => attDeactivateShift($id));

    expect(HrSeed::audit())->toHaveCount(1);
});

it('refuses a new assignment of a deactivated shift, while an assignment made earlier stays in force (AC-18, AC-23)', function () {
    $employee = AttendanceSeed::employee('e1');
    $assigner = AttendanceSeed::actor('assigner', [AttendancePermissions::SHIFTS_ASSIGN]);
    $id = AttendanceSeed::shift('DEACT3');
    $earlier = AttendanceSeed::assignment($employee, $id, ['effective_to' => '2026-11-30']);

    attDeactivateShift($id);

    $refused = HrRefusals::expect(HrRefusal::ReferenceInactive, fn () => app(AssignShiftHandler::class)->handle(
        new AssignShift(['employee_id' => $employee, 'shift_id' => $id, 'effective_from' => '2026-12-01'], $assigner),
    ));

    expect($refused->field)->toBe('shift_id')
        ->and(AttendanceSeed::count('shift_assignments'))->toBe(1)
        ->and(AttendanceSeed::row('shift_assignments', $earlier)['shift_id'])->toBe($id);
});

it('refuses an unknown or soft-deleted shift as not_found, and a malformed id as validation', function () {
    $gone = AttendanceSeed::shift('GONE1', ['deleted_at' => AttendanceSeed::NOW]);

    HrRefusals::expect(HrRefusal::NotFound, fn () => attDeactivateShift(strtoupper((string) Str::ulid())));
    HrRefusals::expect(HrRefusal::NotFound, fn () => attDeactivateShift($gone));
    HrRefusals::expect(HrRefusal::Validation, fn () => attDeactivateShift('nope'));

    expect(HrSeed::audit())->toBe([]);
});

it('persists neither the change nor its audit row when a failure arrives after both were written (AC-73)', function () {
    $id = AttendanceSeed::shift('ATOM1');
    $actor = AttendanceSeed::actor('actor', [AttendancePermissions::SHIFTS_MANAGE]);

    expect(fn () => HrFailingAudit::during(fn () => attDeactivateShift($id, $actor)))->toThrow(\RuntimeException::class);

    expect(AttendanceSeed::row('shifts', $id)['is_active'])->toBe(1)
        ->and(HrSeed::audit())->toBe([]);

    attDeactivateShift($id, $actor);

    expect(AttendanceSeed::row('shifts', $id)['is_active'])->toBe(0)
        ->and(HrSeed::audit())->toHaveCount(1);
});
