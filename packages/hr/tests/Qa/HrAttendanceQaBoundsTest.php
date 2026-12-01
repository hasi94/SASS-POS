<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Hr\AttendanceReadiness;
use Flexipos\Contracts\Hr\PayrollAttendance;
use Flexipos\Hr\Attendance\Features\GetShift\GetShift;
use Flexipos\Hr\Attendance\Features\GetShift\GetShiftHandler;
use Flexipos\Hr\Attendance\Features\ListAttendanceDays\ListAttendanceDays;
use Flexipos\Hr\Attendance\Features\ListAttendanceDays\ListAttendanceDaysHandler;
use Flexipos\Hr\Attendance\Features\ListCorrections\ListCorrections;
use Flexipos\Hr\Attendance\Features\ListCorrections\ListCorrectionsHandler;
use Flexipos\Hr\Attendance\Features\ListOvertimeRecords\ListOvertimeRecords;
use Flexipos\Hr\Attendance\Features\ListOvertimeRecords\ListOvertimeRecordsHandler;
use Flexipos\Hr\Attendance\Features\ListShiftAssignments\ListShiftAssignments;
use Flexipos\Hr\Attendance\Features\ListShiftAssignments\ListShiftAssignmentsHandler;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceDayWorld as World;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 QA - inclusive range ends of the readiness counts and of the roster
| window (AC-20, AC-26, AC-69)
|--------------------------------------------------------------------------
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

it('counts a pending request, a pending record and a flagged day on the first and last date of the range, and not outside it (AC-69)', function () {
    $w = World::make();
    $employee = AttendanceSeed::employee('bounds-one');
    $ids = [$employee];

    foreach (['2026-03-02', '2026-03-06'] as $date) {
        $day = AttendanceSeed::day($employee, $date, ['status' => 'present', 'needs_review' => true, 'review_reason' => 'missed_clock_out']);
        AttendanceSeed::overtime($employee, $date, $day, $w['branch'], ['status' => 'pending']);
        AttendanceSeed::correction($employee, $w['branch'], $w['manager'], $date, ['status' => 'pending']);
    }

    // A decided record and a cancelled request on the same dates count for nothing.
    $quiet = AttendanceSeed::day($employee, '2026-03-04', ['status' => 'present']);
    AttendanceSeed::overtime($employee, '2026-03-04', $quiet, $w['branch'], ['status' => 'approved', 'approved_by' => $w['manager'], 'approved_at' => AttendanceSeed::NOW]);
    AttendanceSeed::correction($employee, $w['branch'], $w['manager'], '2026-03-04', ['status' => 'cancelled']);

    app()->forgetInstance(PayrollAttendance::class);
    $readiness = static fn (string $from, string $to): array => (array) app(PayrollAttendance::class)->readiness($ids, $from, $to);
    $counts = static fn (array $r): array => [$r['needsReview'], $r['notFinal'], $r['pendingCorrections'], $r['pendingOvertime'], $r['missingDays'], $r['ready']];

    expect($counts($readiness('2026-03-02', '2026-03-06')))->toBe([2, 0, 2, 2, 0, false])
        ->and($counts($readiness('2026-03-02', '2026-03-02')))->toBe([1, 0, 1, 1, 0, false])
        ->and($counts($readiness('2026-03-06', '2026-03-06')))->toBe([1, 0, 1, 1, 0, false])
        ->and($counts($readiness('2026-03-03', '2026-03-05')))->toBe([0, 0, 0, 0, 0, true])
        ->and($counts($readiness('2026-03-01', '2026-03-01')))->toBe([0, 0, 0, 0, 0, true]);
});

it('counts a day as not final from the day after the cutoff and not on it (AC-68, AC-69)', function () {
    $w = World::make();
    $employee = AttendanceSeed::employee('bounds-two');
    AttendanceSeed::day($employee, '2026-03-08', ['status' => 'present']);
    AttendanceSeed::day($employee, '2026-03-09', ['status' => 'present']);
    app()->forgetInstance(PayrollAttendance::class);

    $one = app(PayrollAttendance::class)->readiness([$employee], '2026-03-08', '2026-03-08');
    $two = app(PayrollAttendance::class)->readiness([$employee], '2026-03-08', '2026-03-09');

    // The clock stands at 2026-03-10 03:00Z: the cutoff is the 8th, inclusive.
    expect($one)->toEqual(new AttendanceReadiness(0, 0, 0, 0, 0, true))
        ->and($two)->toEqual(new AttendanceReadiness(0, 1, 0, 0, 0, false))
        ->and($w['branch'])->not->toBe('');
});

it('lists the assignments that touch a window, including one that ends on its first day or begins on its last (AC-26)', function () {
    $w = World::make();
    $viewer = AttendanceSeed::actor('qa41b-viewer', ['hr.shifts.view']);
    $employee = AttendanceSeed::employee('bounds-three');
    $shift = AttendanceSeed::shift('BND-1');
    $feb = AttendanceSeed::assignment($employee, $shift, ['effective_from' => '2026-02-01', 'effective_to' => '2026-02-28']);
    $mar = AttendanceSeed::assignment($employee, $shift, ['effective_from' => '2026-03-01', 'effective_to' => '2026-03-31']);
    $list = static fn (array $filters): array => array_column(app(ListShiftAssignmentsHandler::class)->handle(new ListShiftAssignments($employee, $filters, 50, null, $viewer))->items, 'id');

    expect($list(['from' => '2026-02-28', 'to' => '2026-02-28']))->toBe([$feb])
        ->and($list(['from' => '2026-03-01', 'to' => '2026-03-01']))->toBe([$mar])
        ->and($list(['from' => '2026-02-28', 'to' => '2026-03-01']))->toBe([$feb, $mar])
        ->and($list(['from' => '2026-04-01', 'to' => '2026-04-02']))->toBe([])
        ->and($list(['from' => '2026-01-30', 'to' => '2026-01-31']))->toBe([])
        ->and($list([]))->toBe([$feb, $mar])
        ->and($w['branch'])->not->toBe('');
});

it('counts a shift\'s assignments in force or to come, and not an ended one, on a shift\'s detail (AC-20)', function () {
    World::make('2026-03-10 03:00:00.000');
    $admin = AttendanceSeed::admin();
    $a = AttendanceSeed::employee('bounds-four');
    $b = AttendanceSeed::employee('bounds-five');
    $c = AttendanceSeed::employee('bounds-six');
    $shift = AttendanceSeed::shift('BND-2');
    AttendanceSeed::assignment($a, $shift, ['effective_from' => '2026-01-01', 'effective_to' => '2026-03-09']);
    $count = static fn (): int => app(GetShiftHandler::class)->handle(new GetShift($shift, $admin))['live_assignment_count'];

    // Ended yesterday: not live.
    expect($count())->toBe(0);

    // Ends today: still live (the end date is inclusive). Open-ended and a future one are live.
    AttendanceSeed::assignment($b, $shift, ['effective_from' => '2026-01-01', 'effective_to' => '2026-03-10']);
    expect($count())->toBe(1);

    AttendanceSeed::assignment($c, $shift, ['effective_from' => '2026-04-01']);
    expect($count())->toBe(2);
});

it('treats the first and last date of a list window as inside it for corrections, overtime and days (AC-54, AC-66)', function () {
    $w = World::make();
    $viewer = AttendanceSeed::actor('qa41b-viewer-two', ['hr.attendance.view']);
    $employee = AttendanceSeed::employee('bounds-seven');
    $dayA = AttendanceSeed::day($employee, '2026-03-02', ['status' => 'present']);
    $dayB = AttendanceSeed::day($employee, '2026-03-04', ['status' => 'present']);
    $overA = AttendanceSeed::overtime($employee, '2026-03-02', $dayA, $w['branch']);
    $overB = AttendanceSeed::overtime($employee, '2026-03-04', $dayB, $w['branch']);
    $corrA = AttendanceSeed::correction($employee, $w['branch'], $w['manager'], '2026-03-02', ['requested_at' => '2026-03-02 01:00:00.000']);
    $corrB = AttendanceSeed::correction($employee, $w['branch'], $w['manager'], '2026-03-04', ['requested_at' => '2026-03-04 01:00:00.000']);

    $ids = static fn (object $handler, object $query): array => array_column($handler->handle($query)->items, 'id');
    $overtime = static fn (array $f): array => $ids(app(ListOvertimeRecordsHandler::class), new ListOvertimeRecords($f, 50, null, $viewer));
    $corrections = static fn (array $f): array => $ids(app(ListCorrectionsHandler::class), new ListCorrections($f, 50, null, $viewer));
    $days = static fn (array $f): array => array_column(app(ListAttendanceDaysHandler::class)->handle(new ListAttendanceDays($f, 50, null, $viewer))->items, 'business_date');

    foreach ([
        [['from' => '2026-03-02', 'to' => '2026-03-02'], [$overA], [$corrA], ['2026-03-02']],
        [['from' => '2026-03-04', 'to' => '2026-03-04'], [$overB], [$corrB], ['2026-03-04']],
        [['from' => '2026-03-02', 'to' => '2026-03-04'], [$overA, $overB], [$corrA, $corrB], ['2026-03-02', '2026-03-04']],
        [['from' => '2026-03-03', 'to' => '2026-03-03'], [], [], []],
        [['from' => '2026-03-03'], [$overB], [$corrB], ['2026-03-04']],
        [['to' => '2026-03-03'], [$overA], [$corrA], ['2026-03-02']],
    ] as [$window, $expectedOvertime, $expectedCorrections, $expectedDays]) {
        $label = json_encode($window);

        expect($overtime($window))->toBe($expectedOvertime, 'overtime '.$label)
            ->and($corrections($window))->toBe($expectedCorrections, 'corrections '.$label)
            ->and($days($window))->toBe($expectedDays, 'days '.$label);
    }
});
