<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceClockWorld as World;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 QA - the automatic close of a stale session (AC-36, AC-38, AC-27)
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

it('answers day_locked before duplicate_punch when the stale session\'s own day is locked (AC-27, fix round)', function () {
    $w = World::make('2026-03-02 03:30:00.000');
    AttendanceSeed::punch($w['worker'], $w['branch'], 'clock_in', '2026-03-01T01:00:00Z', '2026-03-01');
    AttendanceSeed::day($w['worker'], '2026-03-01', ['is_locked' => true, 'locked_ref' => 'PAY-1', 'locked_at' => AttendanceSeed::NOW]);

    // A voided clock-in sits exactly at the instant of the new clock-in: that request is a duplicate too.
    $voidedAtNow = AttendanceSeed::punch($w['worker'], $w['branch'], 'clock_in', '2026-03-02T03:30:00Z', '2026-03-02');
    AttendanceSeed::void($voidedAtNow, AttendanceSeed::correction($w['worker'], $w['branch'], $w['manager'], '2026-03-02'), $w['manager']);
    $before = World::punches();

    World::refused(HrRefusal::DayLocked, fn () => World::self($w, 'clock_in'));

    expect(World::punches())->toBe($before);
});

it('lets the employee clock in again after a correction voided the system close and added nothing (AC-36, AC-48)', function () {
    $w = World::make('2026-03-02 03:30:00.000');
    AttendanceSeed::punch($w['worker'], $w['branch'], 'clock_in', '2026-03-01T01:00:00Z', '2026-03-01');

    // The first clock-in over the stale session writes the system close.
    World::self($w, 'clock_in');
    $close = AttendanceSeed::connection()->table('attendance_records')->where('source', 'system')->value('id');
    expect($close)->not->toBeNull();

    // A correction voids the system close and adds nothing: the 2026-03-01 session is open (and stale) again, which
    // AC-48 allows ("every session closed, or the last one open") - here the later session is also voided.
    $later = AttendanceSeed::connection()->table('attendance_records')->where('business_date', '2026-03-02')->value('id');
    $correction = AttendanceSeed::correction($w['worker'], $w['branch'], $w['manager'], '2026-03-01');
    AttendanceSeed::void((string) $close, $correction, $w['manager']);
    AttendanceSeed::void((string) $later, AttendanceSeed::correction($w['worker'], $w['branch'], $w['manager'], '2026-03-02'), $w['manager']);

    World::at('2026-03-02T04:00:00Z');

    // AC-36: a clock-in over a stale session is accepted and the system closes the old one first.
    $result = World::self($w, 'clock_in');

    expect($result->stateAfter)->toBe('in');
});

it('writes the system close on a full day and while the session is on a break, at the session\'s own branch (AC-36, AC-38)', function () {
    $w = World::make('2026-03-02 03:30:00.000');
    AttendanceSeed::grant($w['worker'], ['hr.attendance.clock'], $w['other']);

    // Fifty punches on 2026-03-01 at the first branch ending on a break: the session is open, on a break, and stale at the clock.
    AttendanceSeed::punchRun($w['worker'], $w['branch'], '2026-03-01', '2026-03-01T00:00:00Z', 50);
    expect(count(World::punches($w['worker'])))->toBe(50);

    // The new clock-in is at the other branch: the close goes to the branch of the session, the clock-in to its own.
    $result = World::send(World::web($w['worker'], $w['other'], 'clock_in'), $w['worker']);
    $rows = World::punches($w['worker']);
    $close = array_values(array_filter($rows, static fn (array $r): bool => $r['source'] === 'system'));

    expect($result->stateAfter)->toBe('in')
        ->and($result->businessDate)->toBe('2026-03-02')
        ->and(count($rows))->toBe(52)
        ->and($close)->toHaveCount(1)
        ->and($close[0]['branch_id'])->toBe($w['branch'])
        ->and($close[0]['business_date'])->toBe('2026-03-01')
        ->and($close[0]['type'])->toBe('clock_out')
        // The close sits at the session's clock-in instant: the break that never ended adds nothing to the worked time.
        ->and($close[0]['punched_at'])->toBe('2026-03-01 00:00:00.000')
        ->and(World::day($w['worker'], '2026-03-01')['worked_minutes'])->toBe(0)
        ->and(World::day($w['worker'], '2026-03-01')['needs_review'])->toBeIn([1, true]);

    // The new session closes normally, at the branch it started at.
    World::at('2026-03-02T03:35:00Z');
    expect(World::send(World::web($w['worker'], $w['other'], 'clock_out'), $w['worker'])->stateAfter)->toBe('out');
});
