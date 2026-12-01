<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Hr\PayrollAttendance;
use Flexipos\Hr\Attendance\Features\GetAttendanceDay\GetAttendanceDay;
use Flexipos\Hr\Attendance\Features\GetAttendanceDay\GetAttendanceDayHandler;
use Flexipos\Hr\Attendance\Features\ListAttendanceDays\ListAttendanceDays;
use Flexipos\Hr\Attendance\Features\ListAttendanceDays\ListAttendanceDaysHandler;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceDayWorld as World;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 QA - when a day is final (AC-60, AC-66, AC-68, D-49, D-52)
|--------------------------------------------------------------------------
|
| A day is final when its date is at least two UTC dates behind the clock and
| no live session that is not stale sits on it. The same answer must come from
| the day read, the day list and the payroll contract, and one second moves it.
*/

uses(TestCase::class);

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * The three finality flags of the employee's days on the 7th, 8th and 9th as the three reads state them, at the clock as it stands.
 *
 * @param  array<string, string>  $days  the day ids by date
 * @return array<string, array<string, bool>>
 */
function qa41fReads(string $viewer, string $employee, array $days): array
{
    app()->forgetInstance(PayrollAttendance::class);

    $contract = [];

    foreach (app(PayrollAttendance::class)->days($employee, '2026-03-07', '2026-03-09') as $day) {
        $contract[$day->businessDate] = $day->final;
    }

    $list = [];

    foreach (app(ListAttendanceDaysHandler::class)->handle(new ListAttendanceDays(['employee_id' => $employee], 50, null, $viewer))->items as $item) {
        $list[(string) $item['business_date']] = (bool) $item['final'];
    }

    $one = [];

    foreach ($days as $date => $id) {
        $one[$date] = (bool) app(GetAttendanceDayHandler::class)->handle(new GetAttendanceDay($id, $viewer))['final'];
    }

    return ['contract' => $contract, 'list' => $list, 'one' => $one];
}

it('turns a day final exactly when it is two UTC dates old, in the day read, the day list and the contract alike (AC-68)', function () {
    $w = World::make('2026-03-10 03:00:00.000');
    $viewer = AttendanceSeed::actor('qa41f-viewer', [AttendancePermissions::ATTENDANCE_VIEW]);
    $employee = AttendanceSeed::employee('final-one');
    $days = [];

    foreach (['2026-03-07', '2026-03-08', '2026-03-09'] as $date) {
        $days[$date] = AttendanceSeed::day($employee, $date, ['status' => 'present', 'worked_minutes' => 480]);
    }

    $dates = ['2026-03-07' => true, '2026-03-08' => true, '2026-03-09' => false];

    foreach (qa41fReads($viewer, $employee, $days) as $reader => $flags) {
        expect($flags)->toBe($dates, $reader);
    }

    // One millisecond before UTC midnight the 8th is only one date old: not final; the 7th still is.
    AttendanceSeed::fixClock('2026-03-09 23:59:59.999');

    foreach (qa41fReads($viewer, $employee, $days) as $reader => $flags) {
        expect($flags)->toBe(['2026-03-07' => true, '2026-03-08' => false, '2026-03-09' => false], $reader);
    }

    // At the midnight itself the 8th becomes final.
    AttendanceSeed::fixClock('2026-03-10 00:00:00.000');

    foreach (qa41fReads($viewer, $employee, $days) as $reader => $flags) {
        expect($flags)->toBe($dates, $reader);
    }

    expect($w['branch'])->not->toBe('');
});

it('keeps a day with a live open session not final and turns it into a review day once the session is stale (AC-60, AC-68)', function () {
    $w = World::make('2026-03-10 03:00:00.000');
    $viewer = AttendanceSeed::actor('qa41f-viewer-two', [AttendancePermissions::ATTENDANCE_VIEW]);
    $employee = AttendanceSeed::employee('final-two');
    $day = AttendanceSeed::day($employee, '2026-03-07', ['status' => 'absent']);
    // In at 08:00Z on the 7th: three days old at the clock, so the date is over, but the session is open and (at 3 days) stale.
    AttendanceSeed::punch($employee, $w['branch'], 'clock_in', '2026-03-07T08:00:00Z', '2026-03-07');

    $shown = app(GetAttendanceDayHandler::class)->handle(new GetAttendanceDay($day, $viewer));

    // Stale: it needs review and is not blocked from being final by being "in progress".
    expect($shown['needs_review'])->toBeTrue()
        ->and($shown['final'])->toBeTrue();

    // 15 hours 59 minutes after the clock-in the same session is live and the day is in progress: not final, not flagged.
    AttendanceSeed::fixClock('2026-03-07 23:59:00.000');
    $live = app(GetAttendanceDayHandler::class)->handle(new GetAttendanceDay($day, $viewer));

    expect($live['needs_review'])->toBeFalse()
        ->and($live['final'])->toBeFalse();

    // Exactly 16 hours: still not stale. One millisecond over: stale.
    AttendanceSeed::fixClock('2026-03-08 00:00:00.000');
    expect(app(GetAttendanceDayHandler::class)->handle(new GetAttendanceDay($day, $viewer))['needs_review'])->toBeFalse();

    AttendanceSeed::fixClock('2026-03-08 00:00:00.001');
    expect(app(GetAttendanceDayHandler::class)->handle(new GetAttendanceDay($day, $viewer))['needs_review'])->toBeTrue();
});
