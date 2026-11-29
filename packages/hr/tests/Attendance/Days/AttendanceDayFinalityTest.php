<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Days;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Days\DayFinality;
use Flexipos\Hr\Attendance\Days\OpenSession;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 13 - day finality, computed at read time (AC-60, AC-66,
| AC-68, D-52)
|--------------------------------------------------------------------------
|
| `needs_review` and `final` depend on the clock, so they are never stored: a
| day row is rewritten only when a punch touches it, and an open session that was
| not stale at the last rewrite can be stale now. The pure rules are datasets
| over an open session and a clock; the open session itself is found from the
| punches, and a voided punch must not hide it or invent it.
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
 * An open session that began at an instant, on a date, at a branch.
 */
function attOpenSession(string $sinceIso, string $date): OpenSession
{
    return new OpenSession('EMP', AttendanceSeed::ms($sinceIso), $date, 'BRANCH');
}

it('is final only when the date is at least two days behind the UTC date and no live session is on it (AC-68)', function (string $date, string $nowIso, bool $final) {
    expect(DayFinality::isFinal($date, null, AttendanceSeed::ms($nowIso), 16))->toBe($final);
})->with([
    'two days back' => ['2026-03-01', '2026-03-03T00:00:00Z', true],
    'two days back, late in the UTC day' => ['2026-03-01', '2026-03-03T23:59:59Z', true],
    'one day back' => ['2026-03-01', '2026-03-02T23:59:59Z', false],
    'the UTC date itself' => ['2026-03-01', '2026-03-01T12:00:00Z', false],
    'a later date' => ['2026-03-05', '2026-03-01T12:00:00Z', false],
    'a year back' => ['2025-03-01', '2026-03-01T12:00:00Z', true],
]);

it('is not final while a live, not-stale open session sits on the date, however old the date (AC-68)', function () {
    $open = attOpenSession('2026-03-01T08:00:00Z', '2026-03-01');
    $now = AttendanceSeed::ms('2026-03-01T20:00:00Z');

    expect(DayFinality::isFinal('2026-03-01', $open, $now, 16))->toBeFalse()
        // The same session on another date does not touch this date.
        ->and(DayFinality::isFinal('2026-02-20', $open, $now, 16))->toBeTrue()
        // A stale session is not "in progress": the date itself is what decides.
        ->and(DayFinality::isFinal('2026-03-01', $open, AttendanceSeed::ms('2026-03-03T00:00:00Z'), 16))->toBeTrue()
        ->and(DayFinality::isFinal('2026-03-01', $open, AttendanceSeed::ms('2026-03-02T12:00:00Z'), 16))->toBeFalse();
});

it('needs review when the stored flag says so, or a live session on the date is stale now, strictly past the limit (AC-60)', function () {
    $open = attOpenSession('2026-03-01T08:00:00Z', '2026-03-01');

    expect(DayFinality::needsReview(true, '2026-03-01', null, AttendanceSeed::ms('2026-03-01T09:00:00Z'), 16))->toBeTrue()
        ->and(DayFinality::needsReview(false, '2026-03-01', null, AttendanceSeed::ms('2026-03-09T09:00:00Z'), 16))->toBeFalse()
        // Exactly 16 hours: not stale. One millisecond over: stale.
        ->and(DayFinality::needsReview(false, '2026-03-01', $open, AttendanceSeed::ms('2026-03-02T00:00:00Z'), 16))->toBeFalse()
        ->and(DayFinality::needsReview(false, '2026-03-01', $open, AttendanceSeed::ms('2026-03-02T00:00:00.001Z'), 16))->toBeTrue()
        // A session on another date is not this day's problem.
        ->and(DayFinality::needsReview(false, '2026-02-28', $open, AttendanceSeed::ms('2026-03-09T00:00:00Z'), 16))->toBeFalse()
        // The limit is the caller's: a longer one keeps the same session fresh.
        ->and(DayFinality::needsReview(false, '2026-03-01', $open, AttendanceSeed::ms('2026-03-02T12:00:00Z'), 48))->toBeFalse();
});

it('finds no open session for a clocked-out employee, and the session\'s start, date and branch for a clocked-in one (AC-41, AC-53)', function () {
    $employee = AttendanceSeed::employee('worker');
    $branch = AttendanceSeed::branch();
    $finality = app(DayFinality::class);

    expect($finality->openSessionOf($employee))->toBeNull();

    AttendanceSeed::punch($employee, $branch, 'clock_in', '2026-03-01T03:30:00Z', '2026-03-01');
    AttendanceSeed::punch($employee, $branch, 'clock_out', '2026-03-01T11:30:00Z', '2026-03-01');

    expect($finality->openSessionOf($employee))->toBeNull();

    AttendanceSeed::punch($employee, $branch, 'clock_in', '2026-03-02T03:30:00Z', '2026-03-02');
    AttendanceSeed::punch($employee, $branch, 'break_start', '2026-03-02T06:30:00Z', '2026-03-02');

    $open = $finality->openSessionOf($employee);

    expect($open)->not->toBeNull()
        ->and($open->employeeId)->toBe($employee)
        ->and($open->sinceMs)->toBe(AttendanceSeed::ms('2026-03-02T03:30:00Z'))
        ->and($open->businessDate)->toBe('2026-03-02')
        ->and($open->branchId)->toBe($branch);
});

it('reads the session through voids: a voided clock-out reopens it, a voided clock-in closes it (AC-53)', function () {
    $employee = AttendanceSeed::employee('worker');
    $branch = AttendanceSeed::branch();
    $finality = app(DayFinality::class);
    $correction = AttendanceSeed::correction($employee, $branch, $employee, '2026-03-01');

    $in = AttendanceSeed::punch($employee, $branch, 'clock_in', '2026-03-01T03:30:00Z', '2026-03-01');
    $out = AttendanceSeed::punch($employee, $branch, 'clock_out', '2026-03-01T11:30:00Z', '2026-03-01', ['source' => 'system', 'note' => 'missed_clock_out']);

    expect($finality->openSessionOf($employee))->toBeNull();

    AttendanceSeed::void($out, $correction, $employee);

    expect($finality->openSessionOf($employee)?->sinceMs)->toBe(AttendanceSeed::ms('2026-03-01T03:30:00Z'));

    AttendanceSeed::void($in, AttendanceSeed::correction($employee, $branch, $employee, '2026-03-01'), $employee);

    expect($finality->openSessionOf($employee))->toBeNull();
});

it('finds each employee\'s own session and no one else\'s (AC-2)', function () {
    $one = AttendanceSeed::employee('one');
    $two = AttendanceSeed::employee('two');
    $branch = AttendanceSeed::branch();

    AttendanceSeed::punch($one, $branch, 'clock_in', '2026-03-01T03:30:00Z', '2026-03-01');
    AttendanceSeed::punch($two, $branch, 'clock_in', '2026-03-01T04:30:00Z', '2026-03-01');
    AttendanceSeed::punch($two, $branch, 'clock_out', '2026-03-01T05:30:00Z', '2026-03-01');

    expect(app(DayFinality::class)->openSessionOf($one)?->sinceMs)->toBe(AttendanceSeed::ms('2026-03-01T03:30:00Z'))
        ->and(app(DayFinality::class)->openSessionOf($two))->toBeNull();
});
