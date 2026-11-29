<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features\ReactivateShift;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Features\AssignShift\AssignShift;
use Flexipos\Hr\Attendance\Features\AssignShift\AssignShiftHandler;
use Flexipos\Hr\Attendance\Features\ReactivateShift\ReactivateShift;
use Flexipos\Hr\Attendance\Features\ReactivateShift\ReactivateShiftHandler;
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
| T-041 plan step 11 - ReactivateShift (AC-18, AC-73)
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

function attReactivateShift(string $id, ?string $actor = null): void
{
    app(ReactivateShiftHandler::class)->handle(new ReactivateShift($id, $actor ?? AttendanceSeed::actor('react'.uniqid(), [AttendancePermissions::SHIFTS_MANAGE])));
}

it('reactivates an inactive shift with one audit row (AC-18)', function () {
    $id = AttendanceSeed::shift('REACT1', ['is_active' => false]);
    $actor = AttendanceSeed::actor('reactivator', [AttendancePermissions::SHIFTS_MANAGE]);

    attReactivateShift($id, $actor);

    expect(AttendanceSeed::row('shifts', $id))->toMatchArray(['is_active' => 1, 'updated_at' => '2026-11-10 12:00:00.000']);

    $audit = HrSeed::onlyAuditRow();

    expect($audit['action'])->toBe('shift_reactivated')
        ->and($audit['actor_id'])->toBe($actor)
        ->and($audit['before']['is_active'])->toBeFalse()
        ->and($audit['after']['is_active'])->toBeTrue();
});

it('refuses reactivating an active shift as already_active, with no audit row (AC-18)', function () {
    $active = AttendanceSeed::shift('REACT2');

    HrRefusals::expect(HrRefusal::AlreadyActive, fn () => attReactivateShift($active));

    expect(HrSeed::audit())->toBe([]);
});

it('restores the ability to assign the shift (the control of AC-18)', function () {
    $employee = AttendanceSeed::employee('e1');
    $assigner = AttendanceSeed::actor('assigner', [AttendancePermissions::SHIFTS_ASSIGN]);
    $id = AttendanceSeed::shift('REACT3', ['is_active' => false]);

    $assign = fn () => app(AssignShiftHandler::class)->handle(new AssignShift(['employee_id' => $employee, 'shift_id' => $id, 'effective_from' => '2026-12-01'], $assigner));

    HrRefusals::expect(HrRefusal::ReferenceInactive, $assign);

    attReactivateShift($id);
    $assign();

    expect(AttendanceSeed::count('shift_assignments'))->toBe(1);
});

it('refuses an unknown or soft-deleted shift as not_found, and a malformed id as validation', function () {
    $gone = AttendanceSeed::shift('GONE1', ['deleted_at' => AttendanceSeed::NOW, 'is_active' => false]);

    HrRefusals::expect(HrRefusal::NotFound, fn () => attReactivateShift(strtoupper((string) Str::ulid())));
    HrRefusals::expect(HrRefusal::NotFound, fn () => attReactivateShift($gone));
    HrRefusals::expect(HrRefusal::Validation, fn () => attReactivateShift('nope'));

    expect(HrSeed::audit())->toBe([]);
});

it('persists neither the change nor its audit row when a failure arrives after both were written (AC-73)', function () {
    $id = AttendanceSeed::shift('ATOM1', ['is_active' => false]);
    $actor = AttendanceSeed::actor('actor', [AttendancePermissions::SHIFTS_MANAGE]);

    expect(fn () => HrFailingAudit::during(fn () => attReactivateShift($id, $actor)))->toThrow(\RuntimeException::class);

    expect(AttendanceSeed::row('shifts', $id)['is_active'])->toBe(0)
        ->and(HrSeed::audit())->toBe([]);

    attReactivateShift($id, $actor);

    expect(AttendanceSeed::row('shifts', $id)['is_active'])->toBe(1)
        ->and(HrSeed::audit())->toHaveCount(1);
});
