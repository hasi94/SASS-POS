<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features\GetShift;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Features\GetShift\GetShift;
use Flexipos\Hr\Attendance\Features\GetShift\GetShiftHandler;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 11 - GetShift (AC-20)
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');
    // Tuesday 2026-11-10: the "today" a live assignment is judged against.
    AttendanceSeed::fixClock();
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * @return array<string, mixed>
 */
function attGetShift(string $id): array
{
    return app(GetShiftHandler::class)->handle(
        new GetShift($id, AttendanceSeed::actor('reader'.uniqid(), [AttendancePermissions::SHIFTS_VIEW])),
    );
}

it('returns the list fields and the count of live assignments (AC-20)', function () {
    $branch = AttendanceSeed::branch();
    $id = AttendanceSeed::shift('GET1', ['branch_id' => $branch, 'grace_minutes' => 7]);

    expect(attGetShift($id))->toBe([
        'id' => $id, 'code' => 'GET1', 'name' => 'Shift GET1', 'start_time' => '09:00', 'end_time' => '17:00',
        'crosses_midnight' => false, 'break_minutes' => 60, 'grace_minutes' => 7, 'half_day_hours' => '4.00',
        'full_day_hours' => '8.00', 'overtime_after_minutes' => 480, 'branch_id' => $branch, 'is_active' => true,
        'live_assignment_count' => 0,
    ]);
});

it('counts an open-ended assignment and one ending today or later, not one that ended before today (AC-20)', function () {
    $id = AttendanceSeed::shift('GET2');
    $other = AttendanceSeed::shift('GET3');

    foreach (['a', 'b', 'c', 'd', 'e'] as $n => $code) {
        $employee = AttendanceSeed::employee('emp-'.$code);

        match ($n) {
            0 => AttendanceSeed::assignment($employee, $id),
            1 => AttendanceSeed::assignment($employee, $id, ['effective_to' => '2026-11-10']),
            2 => AttendanceSeed::assignment($employee, $id, ['effective_from' => '2027-01-01', 'effective_to' => '2027-12-31']),
            3 => AttendanceSeed::assignment($employee, $id, ['effective_to' => '2026-11-09']),
            default => AttendanceSeed::assignment($employee, $other),
        };
    }

    expect(attGetShift($id)['live_assignment_count'])->toBe(3)
        ->and(attGetShift($other)['live_assignment_count'])->toBe(1);
});

it('moves the live count with the injected clock, not the process clock (AC-75)', function () {
    $id = AttendanceSeed::shift('GET4');
    AttendanceSeed::assignment(AttendanceSeed::employee('emp'), $id, ['effective_to' => '2026-11-10']);

    expect(attGetShift($id)['live_assignment_count'])->toBe(1);

    AttendanceSeed::fixClock('2026-11-10 23:59:59.999');

    expect(attGetShift($id)['live_assignment_count'])->toBe(1);

    AttendanceSeed::fixClock('2026-11-11 00:00:00.000');

    expect(attGetShift($id)['live_assignment_count'])->toBe(0);
});

it('refuses an unknown or soft-deleted shift as not_found and a malformed id as validation (AC-20)', function () {
    $gone = AttendanceSeed::shift('GONE1', ['deleted_at' => AttendanceSeed::NOW]);

    HrRefusals::expect(HrRefusal::NotFound, fn () => attGetShift(strtoupper((string) Str::ulid())));
    HrRefusals::expect(HrRefusal::NotFound, fn () => attGetShift($gone));
    HrRefusals::expect(HrRefusal::Validation, fn () => attGetShift('nope'));
});
