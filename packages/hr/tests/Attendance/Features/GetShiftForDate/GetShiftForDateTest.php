<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features\GetShiftForDate;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Days\ShiftResolver;
use Flexipos\Hr\Attendance\Features\GetShiftForDate\GetShiftForDate;
use Flexipos\Hr\Attendance\Features\GetShiftForDate\GetShiftForDateHandler;
use Flexipos\Hr\Attendance\Features\GetShiftForDate\GetShiftForDateResult;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 12 - GetShiftForDate and the shift resolver (AC-23, AC-26)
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

function attShiftFor(string $employee, mixed $date): GetShiftForDateResult
{
    return app(GetShiftForDateHandler::class)->handle(
        new GetShiftForDate($employee, $date, AttendanceSeed::actor('asker'.uniqid(), [AttendancePermissions::SHIFTS_VIEW])),
    );
}

it('answers the shift of the assignment whose range and weekday contain the date, and none otherwise (AC-26)', function () {
    $employee = AttendanceSeed::employee('worker');
    $shift = AttendanceSeed::shift('GS1', ['start_time' => '07:00:00', 'end_time' => '15:00:00']);
    // Monday to Friday, from 2026-11-02 to 2026-11-27.
    $assignment = AttendanceSeed::assignment($employee, $shift, ['effective_from' => '2026-11-02', 'effective_to' => '2026-11-27', 'weekdays' => [1, 2, 3, 4, 5]]);

    $monday = attShiftFor($employee, '2026-11-02');

    expect($monday->assignmentId)->toBe($assignment)
        ->and($monday->shift)->toMatchArray(['id' => $shift, 'code' => 'GS1', 'start_time' => '07:00', 'end_time' => '15:00', 'is_active' => true]);

    // The controls: a Saturday, the day before the start, the day after the end.
    foreach (['2026-11-07' => 'a Saturday', '2026-11-01' => 'the day before effective_from', '2026-11-28' => 'the day after effective_to'] as $date => $why) {
        $none = attShiftFor($employee, $date);

        expect($none->shift)->toBeNull($why)
            ->and($none->assignmentId)->toBeNull($why);
    }

    // The first and the last day themselves answer the shift.
    expect(attShiftFor($employee, '2026-11-27')->shift['code'])->toBe('GS1');
});

it('takes the weekday of the date itself, with no timezone shift (AC-26)', function () {
    $employee = AttendanceSeed::employee('worker');
    $shift = AttendanceSeed::shift('GS2');
    AttendanceSeed::assignment($employee, $shift, ['weekdays' => [7]]);

    // 2026-11-08 is a Sunday (ISO 7); 2026-11-09 a Monday.
    expect(attShiftFor($employee, '2026-11-08')->shift)->not->toBeNull()
        ->and(attShiftFor($employee, '2026-11-09')->shift)->toBeNull();
});

it('picks the assignment whose weekdays contain the date when two share dates (AC-22, AC-26)', function () {
    $employee = AttendanceSeed::employee('worker');
    $day = AttendanceSeed::shift('GS3');
    $night = AttendanceSeed::shift('GS4', ['start_time' => '22:00:00', 'end_time' => '06:00:00', 'crosses_midnight' => true]);
    AttendanceSeed::assignment($employee, $day, ['weekdays' => [1, 2, 3, 4, 5]]);
    AttendanceSeed::assignment($employee, $night, ['weekdays' => [6, 7]]);

    expect(attShiftFor($employee, '2026-11-10')->shift['code'])->toBe('GS3')
        ->and(attShiftFor($employee, '2026-11-14')->shift['code'])->toBe('GS4');
});

it('still answers a shift that was deactivated after it was assigned, with its flag (AC-23)', function () {
    $employee = AttendanceSeed::employee('worker');
    $shift = AttendanceSeed::shift('GS5', ['is_active' => false]);
    AttendanceSeed::assignment($employee, $shift);

    expect(attShiftFor($employee, '2026-11-10')->shift)->toMatchArray(['code' => 'GS5', 'is_active' => false]);
});

it('hands the day recompute the shift terms it needs, by the same rule (AC-26)', function () {
    $employee = AttendanceSeed::employee('worker');
    $shift = AttendanceSeed::shift('GS6', ['grace_minutes' => 12, 'overtime_after_minutes' => null, 'half_day_hours' => '3.5000']);
    $assignment = AttendanceSeed::assignment($employee, $shift, ['weekdays' => [2]]);

    $resolved = app(ShiftResolver::class)->forDate($employee, '2026-11-10');

    expect($resolved)->not->toBeNull()
        ->and($resolved->assignmentId)->toBe($assignment)
        ->and($resolved->terms->id)->toBe($shift)
        ->and($resolved->terms->startTime)->toBe('09:00')
        ->and($resolved->terms->graceMinutes)->toBe(12)
        ->and($resolved->terms->halfDayHours)->toBe('3.50')
        ->and($resolved->terms->overtimeAfterMinutes)->toBeNull()
        ->and(app(ShiftResolver::class)->forDate($employee, '2026-11-11'))->toBeNull();
});

it('refuses an unknown or soft-deleted employee as not_found, and a malformed id or date as validation (AC-26)', function () {
    $gone = AttendanceSeed::employee('gone', ['deleted_at' => AttendanceSeed::NOW]);
    $employee = AttendanceSeed::employee('worker');

    HrRefusals::expect(HrRefusal::NotFound, fn () => attShiftFor(strtoupper((string) Str::ulid()), '2026-11-10'));
    HrRefusals::expect(HrRefusal::NotFound, fn () => attShiftFor($gone, '2026-11-10'));
    HrRefusals::expect(HrRefusal::Validation, fn () => attShiftFor('nope', '2026-11-10'));

    foreach (['2026-02-30', '10/11/2026', '2026-11-10T00:00:00Z', null, 20261110] as $date) {
        HrRefusals::expect(HrRefusal::Validation, fn () => attShiftFor($employee, $date));
    }
});
