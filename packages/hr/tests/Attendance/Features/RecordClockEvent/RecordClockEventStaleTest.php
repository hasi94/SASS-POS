<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features\RecordClockEvent;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Settings\AttendanceSettings;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceClockWorld as World;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Support\HrSeed;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 14 - RecordClockEvent, stale sessions and the missed
| clock-out (AC-36, AC-38, AC-60, D-13, D-47, Q-7, Q-14)
|--------------------------------------------------------------------------
|
| A session older than `max_session_hours` (16 by default) is stale. A clock-out
| or a break event on it is refused, because the hours would be implausible and
| the fix is a correction; a clock-in is accepted, and the system first closes
| the stale session with a clock-out at the session's own clock-in instant, so no
| pay is invented. A session that is not stale is never closed by the system.
| Staleness is judged at the candidate's own time, so a device-timed event in
| order with an old session is not refused.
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
 * A worker clocked in at 08:00Z on Sunday 2026-03-01 (13:30 at the branch).
 *
 * @return array{branch: string, other: string, worker: string, manager: string, terminal: string}
 */
function attStaleWorld(): array
{
    $w = World::make('2026-03-01 08:00:00.000');
    World::self($w, 'clock_in');

    return $w;
}

it('refuses a clock-out, a break start and a break end on a session over the limit, naming its start, and writes nothing (AC-36)', function (string $type) {
    $w = attStaleWorld();
    $written = 1;

    // A break end is only a break end for someone on a break: put them on one, while the session is fresh.
    if ($type === 'break_end') {
        World::at('2026-03-01T09:00:00Z');
        World::self($w, 'break_start');
        $written = 2;
    }

    World::at('2026-03-02T00:00:00.001Z');

    $refused = World::refused(HrRefusal::SessionStale, fn () => World::self($w, $type));

    expect($refused->context)->toBe(['open_since' => '2026-03-01T08:00:00.000Z'])
        ->and(World::punches())->toHaveCount($written);
})->with(['clock_out', 'break_start', 'break_end']);

it('accepts a clock-out exactly at the limit and refuses one millisecond past it (AC-36)', function () {
    $w = attStaleWorld();

    World::at('2026-03-02T00:00:00.001Z');
    World::refused(HrRefusal::SessionStale, fn () => World::self($w, 'clock_out'));

    // Exactly sixteen hours after the clock-in.
    World::at('2026-03-02T00:00:00.000Z');
    World::self($w, 'clock_out');

    expect(array_column(World::punches(), 'type'))->toBe(['clock_in', 'clock_out']);
});

it('accepts a clock-in over a stale session and closes the stale one first, with the fields AC-36 states (AC-36)', function () {
    $w = attStaleWorld();
    $session = World::punches()[0]['id'];
    World::at('2026-03-02T00:01:00Z');

    $result = World::self($w, 'clock_in');

    $punches = World::punches();

    expect($punches)->toHaveCount(3);

    // In instant order: the session's clock-in, the system's close at the same instant, then the new clock-in.
    $close = $punches[1];

    expect($punches[0]['id'])->toBe($session)
        ->and($close)->toMatchArray([
            'type' => 'clock_out', 'source' => 'system', 'punched_at' => '2026-03-01 08:00:00.000', 'time_source' => 'server',
            'is_manual' => 0, 'entered_by' => null, 'note' => 'missed_clock_out', 'business_date' => '2026-03-01',
            'branch_id' => $w['branch'], 'terminal_id' => null, 'created_at' => '2026-03-02 00:01:00.000',
        ])
        ->and($punches[2])->toMatchArray(['id' => $result->recordId, 'type' => 'clock_in', 'punched_at' => '2026-03-02 00:01:00.000', 'business_date' => '2026-03-02'])
        // The system close writes no audit row either.
        ->and(HrSeed::audit())->toBe([]);
});

it('flags the stale session\'s day for review, at zero worked time, and leaves the new day alone (AC-36, AC-60, W17)', function () {
    $w = attStaleWorld();
    World::at('2026-03-02T00:01:00Z');
    World::self($w, 'clock_in');

    expect(World::day($w['worker'], '2026-03-01'))->toMatchArray([
        'first_in' => '2026-03-01 08:00:00.000', 'last_out' => '2026-03-01 08:00:00.000', 'worked_minutes' => 0,
        'status' => 'absent', 'needs_review' => 1, 'review_reason' => 'missed_clock_out',
    ])
        // The new clock-in is at 05:31 on the next local day: its own day, open and in progress.
        ->and(World::day($w['worker'], '2026-03-02'))->toMatchArray(['first_in' => '2026-03-02 00:01:00.000', 'last_out' => null, 'needs_review' => 0]);
});

it('never closes a session that is not stale: the clock-in is already_clocked_in and nothing is written (AC-36)', function () {
    $w = attStaleWorld();
    World::at('2026-03-01T23:59:59Z');

    World::refused(HrRefusal::AlreadyClockedIn, fn () => World::self($w, 'clock_in'));

    expect(World::punches())->toHaveCount(1);

    // The control: one second past the sixteenth hour the same request is accepted, and closes it.
    World::at('2026-03-02T00:00:01Z');

    World::self($w, 'clock_in');

    expect(array_column(World::punches(), 'source'))->toContain('system');
});

it('measures staleness at the candidate\'s own time: an in-order offline sync of an old session is accepted (AC-36, Q-7)', function () {
    $w = World::make('2026-03-03 12:00:00.000');
    $send = fn (string $type, string $at) => World::send(['employee_id' => $w['worker'], 'type' => $type, 'source' => 'pos_terminal', 'occurred_at' => $at], $w['worker'], $w['terminal']);

    // The session began more than a day before the clock, but its own events are eight hours apart.
    $send('clock_in', '2026-03-01T08:00:00Z');
    $send('break_start', '2026-03-01T12:00:00Z');
    $send('break_end', '2026-03-01T12:30:00Z');
    $send('clock_out', '2026-03-01T16:00:00Z');

    expect(array_column(World::punches(), 'type'))->toBe(['clock_in', 'break_start', 'break_end', 'clock_out'])
        ->and(World::day($w['worker'], '2026-03-01'))->toMatchArray(['worked_minutes' => 450, 'needs_review' => 0]);
});

it('refuses a device event a millisecond past sixteen hours of its own session, and accepts it at sixteen hours (AC-36, Q-7)', function () {
    $w = World::make('2026-03-03 12:00:00.000');
    $send = fn (string $type, string $at) => World::send(['employee_id' => $w['worker'], 'type' => $type, 'source' => 'pos_terminal', 'occurred_at' => $at], $w['worker'], $w['terminal']);

    $send('clock_in', '2026-03-01T08:00:00Z');

    World::refused(HrRefusal::SessionStale, fn () => $send('clock_out', '2026-03-02T00:00:00.001Z'));

    $send('clock_out', '2026-03-02T00:00:00.000Z');

    expect(World::punches())->toHaveCount(2);
});

it('exempts the system close from the punch limit, so a full day can still be closed (AC-38, Q-14)', function () {
    $w = World::make('2026-03-01 08:00:00.000');
    // Fifty punches on 2026-03-01 from 02:30Z (13:30... local is not needed: the dates are written directly).
    AttendanceSeed::punchRun($w['worker'], $w['branch'], '2026-03-01', '2026-03-01T00:00:00Z', 50);

    // The session is stale by the next morning, and its date holds fifty punches.
    World::at('2026-03-02T00:00:00.001Z');

    $result = World::self($w, 'clock_in');

    $onTheStaleDate = array_filter(World::punches(), static fn (array $punch): bool => $punch['business_date'] === '2026-03-01');

    expect($result->businessDate)->toBe('2026-03-02')
        ->and($onTheStaleDate)->toHaveCount(51)
        ->and(array_values(array_filter($onTheStaleDate, static fn (array $punch): bool => $punch['source'] === 'system')))->toHaveCount(1);
});

it('refuses the clock-in when the stale session\'s own day is locked, and writes nothing (AC-39)', function () {
    $w = attStaleWorld();
    AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $w['worker'])->update(['is_locked' => true, 'locked_ref' => 'PAY-1', 'locked_at' => AttendanceSeed::NOW]);
    World::at('2026-03-02T00:01:00Z');

    World::refused(HrRefusal::DayLocked, fn () => World::self($w, 'clock_in'));

    expect(World::punches())->toHaveCount(1);
});

it('refuses a clock-in that is both a duplicate and over a stale session whose own day is locked as day_locked, the locked check coming first (AC-27, AC-39)', function () {
    $w = attStaleWorld();
    World::at('2026-03-02T00:01:00Z');

    // A voided clock-in at the very instant the new one would take still holds the unique key.
    $voided = AttendanceSeed::punch($w['worker'], $w['branch'], 'clock_in', '2026-03-02T00:01:00Z', '2026-03-02');
    AttendanceSeed::void($voided, AttendanceSeed::correction($w['worker'], $w['branch'], $w['manager'], '2026-03-02'), $w['manager']);

    // Control: with the stale session's day open, the duplicate is what is refused.
    World::refused(HrRefusal::DuplicatePunch, fn () => World::self($w, 'clock_in'));

    AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $w['worker'])->where('business_date', '2026-03-01')->update(['is_locked' => true, 'locked_ref' => 'PAY-1', 'locked_at' => AttendanceSeed::NOW]);

    $before = count(World::punches());

    World::refused(HrRefusal::DayLocked, fn () => World::self($w, 'clock_in'));

    expect(World::punches())->toHaveCount($before);
});

it('moves the staleness limit with the setting (AC-36, AC-13)', function () {
    $w = attStaleWorld();
    AttendanceSeed::setting('company', null, AttendanceSettings::MAX_SESSION_HOURS, 2);

    World::at('2026-03-01T10:00:00.001Z');
    World::refused(HrRefusal::SessionStale, fn () => World::self($w, 'clock_out'));

    World::at('2026-03-01T10:00:00.000Z');
    World::self($w, 'clock_out');

    expect(array_column(World::punches(), 'type'))->toBe(['clock_in', 'clock_out']);
});

it('writes only one system close however many times the stale clock-in is retried with its id (AC-37, AC-36)', function () {
    $w = attStaleWorld();
    World::at('2026-03-02T00:01:00Z');
    $id = strtoupper((string) Str::ulid());

    World::self($w, 'clock_in', ['id' => $id]);
    World::at('2026-03-02T00:02:00Z');
    World::self($w, 'clock_in', ['id' => $id]);

    expect(World::punches())->toHaveCount(3);
});
