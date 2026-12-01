<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Days;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Days\DayFinality;
use Flexipos\Hr\Attendance\Days\DayOutcome;
use Flexipos\Hr\Attendance\Days\DayReadSession;
use Flexipos\Hr\Attendance\Days\DayRecalculator;
use Flexipos\Hr\Attendance\Rules\LeaveQuantity;
use Flexipos\Hr\Attendance\Settings\AttendancePolicyReader;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceLockProbe;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Attendance\Support\LockMarkingGrammar;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-045 plan step 6 - the day recalculation reads approved leave (AC-10 to
| AC-24 stored, AC-29 door half, AC-37 column half, AC-48)
|--------------------------------------------------------------------------
|
| Worked examples 1 to 5, 9, 13, 15, 17, 20 and 24 of the plan, run end to end:
| punch rows and approved leave rows in, a day row out. Each row is stored by
| `recalculate` (the entry of the rebuild, with its forced absent row) and by
| `refreshForLeave` (the entry of a leave decision), and the two rows are
| asserted equal column by column, `id` aside: a refresh equals a rebuild.
|
| Shift S1 is 09:00 to 17:00, no scheduled break, grace 10, half 4 h, full 8 h,
| overtime after 480, Monday to Friday. The zone is Asia/Colombo (UTC+05:30).
| 2026-12-08 is a Tuesday and 2026-12-12 a Saturday. The clock stands at
| 2026-12-20, so every date used is over, except where a case says otherwise.
*/

uses(TestCase::class);

const AL_RC_NOW = '2026-12-20T03:00:00Z';

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');
    AttendanceSeed::fixClock('2026-12-20 03:00:00.000');
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * @param  array<string, mixed>  $shift  overrides of the shift row
 * @return array{employee: string, branch: string, shift: string, type: string, unpaid: string}
 */
function alrWorld(string $weekdays = '[1,2,3,4,5]', array $shift = []): array
{
    $employee = AttendanceSeed::employee('alr-worker'.uniqid());
    $shiftId = AttendanceSeed::shift('ALR'.strtoupper(substr(uniqid(), -8)), $shift + ['break_minutes' => 0]);
    AttendanceSeed::assignment($employee, $shiftId, ['weekdays' => json_decode($weekdays, true)]);

    return [
        'employee' => $employee,
        'branch' => AttendanceSeed::branch(),
        'shift' => $shiftId,
        'type' => LeaveSeed::type('ALRP'.strtoupper(substr(uniqid(), -7)), ['is_paid' => true]),
        'unpaid' => LeaveSeed::type('ALRU'.strtoupper(substr(uniqid(), -7)), ['is_paid' => false]),
    ];
}

/**
 * One approved request over one date with its counted date.
 *
 * @param  array{employee: string, branch: string, type: string, unpaid: string}  $w
 */
function alrLeave(array $w, string $date, int $halves, bool $paid = true, ?string $period = null, ?string $id = null, string $status = 'approved'): string
{
    $request = LeaveSeed::request($w['employee'], $paid ? $w['type'] : $w['unpaid'], $w['branch'], array_filter([
        'id' => $id, 'status' => $status, 'from_date' => $date, 'to_date' => $date,
        'days' => $halves === 1 ? '0.5000' : '1.0000', 'is_half_day' => $halves === 1, 'half_day_period' => $halves === 1 ? $period : null,
    ], static fn (mixed $value): bool => $value !== null));
    LeaveSeed::requestDay($request, $w['employee'], $date, ['quantity' => $halves === 1 ? '0.5000' : '1.0000']);

    return $request;
}

/**
 * A punch at the branch, given as local Colombo `HH:MM` (UTC+05:30).
 *
 * @param  array{employee: string, branch: string}  $w
 * @param  array<string, mixed>  $overrides
 */
function alrPunch(array $w, string $type, string $date, string $local, array $overrides = []): string
{
    $at = new \DateTimeImmutable($date.' '.$local.':00', new \DateTimeZone('Asia/Colombo'));

    return AttendanceSeed::punch($w['employee'], $w['branch'], $type, $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'), $overrides['business_date'] ?? $date, $overrides);
}

function alrRecalculate(string $employee, string $date, bool $force, string $now = AL_RC_NOW): DayOutcome
{
    return AttendanceSeed::connection()->transaction(static function () use ($employee, $date, $force, $now): DayOutcome {
        $recalculator = app(DayRecalculator::class);

        return $recalculator->recalculate($recalculator->context(), $employee, $date, AttendanceSeed::ms($now), null, $force);
    });
}

function alrRefresh(string $employee, string $date, bool $owed, string $now = AL_RC_NOW): DayOutcome
{
    return AttendanceSeed::connection()->transaction(static function () use ($employee, $date, $owed, $now): DayOutcome {
        $recalculator = app(DayRecalculator::class);

        return $recalculator->refreshForLeave($recalculator->context(), $employee, $date, AttendanceSeed::ms($now), null, $owed);
    });
}

/**
 * The stored row of a date without its id, the two quantities read as exact strings.
 *
 * @return array<string, mixed>|null
 */
function alrDay(string $employee, string $date): ?array
{
    $row = AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $employee)->where('business_date', $date)->first();

    if ($row === null) {
        return null;
    }

    $day = (array) $row;
    unset($day['id']);

    foreach (['leave_paid_quantity', 'leave_unpaid_quantity'] as $column) {
        $day[$column] = LeaveQuantity::ofUnits(LeaveQuantity::unitsOf($day[$column]));
    }

    return $day;
}

/**
 * Delete a day and its overtime record, the "delete and rebuild" of AC-36.
 */
function alrClear(string $employee, string $date): void
{
    AttendanceSeed::connection()->table('overtime_records')->where('employee_id', $employee)->where('business_date', $date)->delete();
    AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $employee)->where('business_date', $date)->delete();
}

/**
 * Store a date through the rebuild's entry, then clear it and store it through the refresh's entry:
 * the two rows must be one row.
 *
 * @return array<string, mixed>
 */
function alrBothWays(string $employee, string $date, bool $owed): array
{
    expect(alrRecalculate($employee, $date, $owed))->toBe(DayOutcome::Written);

    $rebuilt = alrDay($employee, $date);

    alrClear($employee, $date);

    expect(alrRefresh($employee, $date, $owed))->toBe(DayOutcome::Written);

    $refreshed = alrDay($employee, $date);

    expect($refreshed)->toBe($rebuilt);

    return (array) $refreshed;
}

it('stores worked example 1: whole day paid leave and no punch is an on_leave row with the link and 1.0000 paid (AC-11)', function () {
    $w = alrWorld();
    $request = alrLeave($w, '2026-12-08', 2);

    $day = alrBothWays($w['employee'], '2026-12-08', true);

    expect($day)->toMatchArray([
        'shift_id' => $w['shift'], 'first_in' => null, 'last_out' => null, 'worked_minutes' => 0, 'break_minutes' => 0,
        'late_minutes' => 0, 'early_leave_minutes' => 0, 'overtime_minutes' => 0, 'status' => 'on_leave',
        'needs_review' => 0, 'review_reason' => null, 'leave_request_id' => $request,
        'leave_paid_quantity' => '1.0000', 'leave_unpaid_quantity' => '0.0000', 'is_locked' => 0,
    ]);

    // Control: the same date with no leave and the clock past the cutoff is the T-041 absent row.
    $bare = alrWorld();

    expect(alrRecalculate($bare['employee'], '2026-12-08', true))->toBe(DayOutcome::Written)
        ->and(alrDay($bare['employee'], '2026-12-08'))->toMatchArray([
            'status' => 'absent', 'leave_request_id' => null, 'leave_paid_quantity' => '0.0000', 'leave_unpaid_quantity' => '0.0000',
        ]);
});

it('stores worked example 2: unpaid whole day leave swaps the quantities and keeps the one status (AC-12)', function () {
    $w = alrWorld();
    $request = alrLeave($w, '2026-12-08', 2, false);

    expect(alrBothWays($w['employee'], '2026-12-08', true))->toMatchArray([
        'status' => 'on_leave', 'leave_request_id' => $request, 'leave_paid_quantity' => '0.0000', 'leave_unpaid_quantity' => '1.0000',
    ]);
});

it('stores worked example 3: a full day worked on whole day leave keeps both facts and is flagged worked_on_leave (AC-17)', function () {
    $w = alrWorld();
    $request = alrLeave($w, '2026-12-08', 2);
    alrPunch($w, 'clock_in', '2026-12-08', '09:00');
    alrPunch($w, 'clock_out', '2026-12-08', '17:00');

    expect(alrBothWays($w['employee'], '2026-12-08', true))->toMatchArray([
        'status' => 'on_leave', 'worked_minutes' => 480, 'late_minutes' => 0, 'early_leave_minutes' => 0,
        'first_in' => '2026-12-08 03:30:00.000', 'last_out' => '2026-12-08 11:30:00.000',
        'needs_review' => 1, 'review_reason' => 'worked_on_leave', 'leave_request_id' => $request, 'leave_paid_quantity' => '1.0000',
    ]);

    // No punch and no request was changed by the recalculation.
    expect(AttendanceSeed::count('attendance_records'))->toBe(2)
        ->and(LeaveSeed::row('leave_requests', $request))->toMatchArray(['status' => 'approved']);
});

it('stores worked example 4: whole day leave with both punches voided is on_leave with no flag and zero worked (AC-17, AC-18)', function () {
    $w = alrWorld();
    $request = alrLeave($w, '2026-12-08', 2);
    $in = alrPunch($w, 'clock_in', '2026-12-08', '09:00');
    $out = alrPunch($w, 'clock_out', '2026-12-08', '17:00');
    $correction = AttendanceSeed::correction($w['employee'], $w['branch'], $w['employee'], '2026-12-08');
    AttendanceSeed::void($in, $correction, $w['employee']);
    AttendanceSeed::void($out, $correction, $w['employee']);

    expect(alrBothWays($w['employee'], '2026-12-08', true))->toMatchArray([
        'status' => 'on_leave', 'worked_minutes' => 0, 'first_in' => null, 'last_out' => null,
        'needs_review' => 0, 'review_reason' => null, 'leave_request_id' => $request, 'leave_paid_quantity' => '1.0000',
    ]);
});

it('stores worked example 5: a morning half day and no punch is on_leave with 0.5000 and no flag (AC-13)', function () {
    $w = alrWorld();
    $request = alrLeave($w, '2026-12-09', 1, true, 'morning');

    expect(alrBothWays($w['employee'], '2026-12-09', true))->toMatchArray([
        'status' => 'on_leave', 'worked_minutes' => 0, 'needs_review' => 0, 'leave_request_id' => $request,
        'leave_paid_quantity' => '0.5000', 'leave_unpaid_quantity' => '0.0000', 'shift_id' => $w['shift'],
    ]);

    // Control: with the request cancelled and the date over, the row is the T-041 absent row (AC-13).
    LeaveSeed::connection()->table('leave_requests')->where('id', $request)->update(['status' => 'cancelled']);
    alrClear($w['employee'], '2026-12-09');

    expect(alrRecalculate($w['employee'], '2026-12-09', true))->toBe(DayOutcome::Written)
        ->and(alrDay($w['employee'], '2026-12-09'))->toMatchArray(['status' => 'absent', 'leave_request_id' => null, 'leave_paid_quantity' => '0.0000']);
});

it('stores worked example 9: an afternoon half day excuses early leave only, so 09:30 to 13:00 is 30 late and absent (AC-15)', function () {
    $w = alrWorld();
    $request = alrLeave($w, '2026-12-08', 1, true, 'afternoon');
    alrPunch($w, 'clock_in', '2026-12-08', '09:30');
    alrPunch($w, 'clock_out', '2026-12-08', '13:00');

    expect(alrBothWays($w['employee'], '2026-12-08', true))->toMatchArray([
        'status' => 'absent', 'worked_minutes' => 210, 'late_minutes' => 30, 'early_leave_minutes' => 0, 'needs_review' => 0,
        'leave_request_id' => $request, 'leave_paid_quantity' => '0.5000',
    ]);
});

it('stores worked example 13: a morning half day excuses 12 late minutes, so 480 worked is present (AC-15, Q-7)', function () {
    $w = alrWorld();
    $request = alrLeave($w, '2026-12-08', 1, true, 'morning');
    alrPunch($w, 'clock_in', '2026-12-08', '09:12');
    alrPunch($w, 'clock_out', '2026-12-08', '17:12');

    expect(alrBothWays($w['employee'], '2026-12-08', true))->toMatchArray([
        'status' => 'present', 'worked_minutes' => 480, 'late_minutes' => 0, 'early_leave_minutes' => 0, 'leave_request_id' => $request,
    ]);

    // Control: the same punches with the leave cancelled are late by 12 (the T-041 figure).
    LeaveSeed::connection()->table('leave_requests')->where('id', $request)->update(['status' => 'cancelled']);

    expect(alrRecalculate($w['employee'], '2026-12-08', true))->toBe(DayOutcome::Written)
        ->and(alrDay($w['employee'], '2026-12-08'))->toMatchArray(['status' => 'late', 'late_minutes' => 12, 'leave_request_id' => null]);
});

it('stores worked example 15: two half days of different types link the lower request id, not the creation order (AC-22)', function () {
    $w = alrWorld();
    $ids = [strtoupper((string) Str::ulid()), strtoupper((string) Str::ulid())];
    sort($ids);

    // The higher id is the morning, paid and created first; the lower id is the afternoon, unpaid and created second.
    alrLeave($w, '2026-12-08', 1, true, 'morning', $ids[1]);
    alrLeave($w, '2026-12-08', 1, false, 'afternoon', $ids[0]);

    expect(alrBothWays($w['employee'], '2026-12-08', true))->toMatchArray([
        'status' => 'on_leave', 'leave_request_id' => $ids[0], 'leave_paid_quantity' => '0.5000', 'leave_unpaid_quantity' => '0.5000',
    ]);

    // Controls: cancelling the linked request moves the link and keeps the right column; cancelling both removes both.
    LeaveSeed::connection()->table('leave_requests')->where('id', $ids[0])->update(['status' => 'cancelled']);

    expect(alrRefresh($w['employee'], '2026-12-08', true))->toBe(DayOutcome::Written)
        ->and(alrDay($w['employee'], '2026-12-08'))->toMatchArray(['leave_request_id' => $ids[1], 'leave_paid_quantity' => '0.5000', 'leave_unpaid_quantity' => '0.0000']);

    LeaveSeed::connection()->table('leave_requests')->where('id', $ids[1])->update(['status' => 'cancelled']);

    expect(alrRefresh($w['employee'], '2026-12-08', true))->toBe(DayOutcome::Written)
        ->and(alrDay($w['employee'], '2026-12-08'))->toMatchArray(['status' => 'absent', 'leave_request_id' => null, 'leave_paid_quantity' => '0.0000', 'leave_unpaid_quantity' => '0.0000']);
});

it('stores worked example 17: whole day leave on an unrostered Saturday is an on_leave row with no shift (AC-21)', function () {
    $w = alrWorld();
    $request = alrLeave($w, '2026-12-12', 2);

    // Not owed an absent row (no shift in force on a Saturday), but a counted leave date has a row all the same.
    expect(alrBothWays($w['employee'], '2026-12-12', false))->toMatchArray([
        'shift_id' => null, 'status' => 'on_leave', 'worked_minutes' => 0, 'needs_review' => 0,
        'leave_request_id' => $request, 'leave_paid_quantity' => '1.0000',
    ]);

    // Control: with no leave a rest day has no row, through either entry.
    $bare = alrWorld();

    expect(alrRecalculate($bare['employee'], '2026-12-12', false))->toBe(DayOutcome::Absent)
        ->and(alrRefresh($bare['employee'], '2026-12-12', false))->toBe(DayOutcome::Absent)
        ->and(alrDay($bare['employee'], '2026-12-12'))->toBeNull();
});

it('stores worked example 20: Monday leave flags Monday\'s night session that ends on Tuesday, Tuesday is untouched (lesson 1)', function () {
    $w = alrWorld('[1,2,3,4,5]', ['code' => 'ALRN'.strtoupper(substr(uniqid(), -6)), 'start_time' => '22:00:00', 'end_time' => '06:00:00', 'crosses_midnight' => true, 'break_minutes' => 30, 'grace_minutes' => 5]);
    $request = alrLeave($w, '2026-12-07', 2);
    alrPunch($w, 'clock_in', '2026-12-07', '22:00');
    alrPunch($w, 'clock_out', '2026-12-08', '06:00', ['business_date' => '2026-12-07']);

    $monday = alrBothWays($w['employee'], '2026-12-07', true);

    expect($monday)->toMatchArray([
        'status' => 'on_leave', 'late_minutes' => 0, 'early_leave_minutes' => 0, 'needs_review' => 1, 'review_reason' => 'worked_on_leave',
        'leave_request_id' => $request, 'leave_paid_quantity' => '1.0000',
    ]);

    // The same session with no leave: the T-041 figures, so worked, break and overtime are not the leave's to change.
    $control = alrWorld('[1,2,3,4,5]', ['code' => 'ALRM'.strtoupper(substr(uniqid(), -6)), 'start_time' => '22:00:00', 'end_time' => '06:00:00', 'crosses_midnight' => true, 'break_minutes' => 30, 'grace_minutes' => 5]);
    alrPunch($control, 'clock_in', '2026-12-07', '22:00');
    alrPunch($control, 'clock_out', '2026-12-08', '06:00', ['business_date' => '2026-12-07']);

    expect(alrRecalculate($control['employee'], '2026-12-07', true))->toBe(DayOutcome::Written);

    $plain = (array) alrDay($control['employee'], '2026-12-07');

    expect([$plain['worked_minutes'], $plain['break_minutes'], $plain['overtime_minutes']])
        ->toBe([$monday['worked_minutes'], $monday['break_minutes'], $monday['overtime_minutes']])
        ->and($plain['needs_review'])->toBe(0);

    // Tuesday's leave never touches Monday's session: a Tuesday-only leave leaves Monday's row what T-041 gives.
    $tuesdayOnly = alrWorld('[1,2,3,4,5]', ['code' => 'ALRT'.strtoupper(substr(uniqid(), -6)), 'start_time' => '22:00:00', 'end_time' => '06:00:00', 'crosses_midnight' => true, 'break_minutes' => 30, 'grace_minutes' => 5]);
    alrLeave($tuesdayOnly, '2026-12-08', 2);
    alrPunch($tuesdayOnly, 'clock_in', '2026-12-07', '22:00');
    alrPunch($tuesdayOnly, 'clock_out', '2026-12-08', '06:00', ['business_date' => '2026-12-07']);

    expect(alrRecalculate($tuesdayOnly['employee'], '2026-12-07', true))->toBe(DayOutcome::Written);
    $mondayOnly = (array) alrDay($tuesdayOnly['employee'], '2026-12-07');

    expect($mondayOnly)->toMatchArray(['needs_review' => 0, 'review_reason' => null, 'leave_request_id' => null, 'leave_paid_quantity' => '0.0000'])
        ->and(alrBothWays($tuesdayOnly['employee'], '2026-12-08', true))->toMatchArray(['status' => 'on_leave', 'worked_minutes' => 0, 'needs_review' => 0]);
});

it('stores worked example 24: a system close shows missed_clock_out, and the correction that replaces it shows worked_on_leave (AC-19)', function () {
    $w = alrWorld();
    alrLeave($w, '2026-12-08', 2);
    alrPunch($w, 'clock_in', '2026-12-08', '09:00');
    $close = alrPunch($w, 'clock_out', '2026-12-08', '09:00', ['source' => 'system']);

    expect(alrBothWays($w['employee'], '2026-12-08', true))->toMatchArray([
        'status' => 'on_leave', 'worked_minutes' => 0, 'needs_review' => 1, 'review_reason' => 'missed_clock_out',
    ]);

    // The correction voids the system close and adds the true clock-out: the day stays flagged for the other reason.
    $correction = AttendanceSeed::correction($w['employee'], $w['branch'], $w['employee'], '2026-12-08');
    AttendanceSeed::void($close, $correction, $w['employee']);
    alrPunch($w, 'clock_out', '2026-12-08', '17:00');

    expect(alrBothWays($w['employee'], '2026-12-08', true))->toMatchArray([
        'status' => 'on_leave', 'worked_minutes' => 480, 'needs_review' => 1, 'review_reason' => 'worked_on_leave',
    ]);
});

it('writes an on_leave row on a future date, and moving the clock one day across the boundary flips final and nothing else (AC-24)', function () {
    $w = alrWorld();
    $request = alrLeave($w, '2026-12-30', 2);

    // Neither entry limits a leave row by the cutoff of the owed absent row: 2026-12-30 is ten days ahead.
    expect(alrRecalculate($w['employee'], '2026-12-30', false))->toBe(DayOutcome::Written);

    $stored = (array) alrDay($w['employee'], '2026-12-30');

    expect($stored)->toMatchArray(['status' => 'on_leave', 'leave_request_id' => $request]);

    $final = function (string $now) use ($w): bool {
        $row = AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $w['employee'])->where('business_date', '2026-12-30')->first();
        $session = new DayReadSession(app(DayFinality::class), app(AttendancePolicyReader::class), AttendanceSeed::ms($now));

        return (bool) $session->present((object) (array) $row)['final'];
    };

    // The boundary, one second apart: a date is final once the UTC date is two days later.
    expect($final('2026-12-30T12:00:00Z'))->toBeFalse()
        ->and($final('2026-12-31T23:59:59Z'))->toBeFalse()
        ->and($final('2027-01-01T00:00:00Z'))->toBeTrue()
        ->and($final('2027-01-01T23:59:59Z'))->toBeTrue();

    // Nothing but `final` moved: the stored row is as written.
    expect(alrDay($w['employee'], '2026-12-30'))->toBe($stored);
});

it('never writes a locked row from the refresh: the snapshot is equal, the outcome is Locked and no punch or leave row was read (AC-29)', function () {
    $w = alrWorld();
    alrLeave($w, '2026-12-08', 2);
    alrPunch($w, 'clock_in', '2026-12-08', '09:00');
    alrPunch($w, 'clock_out', '2026-12-08', '20:00');
    $day = AttendanceSeed::day($w['employee'], '2026-12-08', ['is_locked' => true, 'locked_at' => '2026-12-09 00:00:00.000', 'locked_ref' => 'PAY-1', 'worked_minutes' => 660, 'status' => 'present']);
    AttendanceSeed::overtime($w['employee'], '2026-12-08', $day, $w['branch']);

    $days = AttendanceSeed::snapshot('attendance_days');
    $overtime = AttendanceSeed::snapshot('overtime_records');
    $outcome = null;

    $log = AttendanceLockProbe::during(function () use ($w, &$outcome): void {
        $outcome = alrRefresh($w['employee'], '2026-12-08', true);
    });

    expect($outcome)->toBe(DayOutcome::Locked)
        ->and(AttendanceSeed::snapshot('attendance_days'))->toBe($days)
        ->and(AttendanceSeed::snapshot('overtime_records'))->toBe($overtime);

    // The locked row is judged before anything else is read: one statement on the day table, none on punches or leave.
    $statements = AttendanceLockProbe::inTransaction($log);

    expect($statements)->toHaveCount(1)
        ->and($statements[0])->toContain('"attendance_days"');

    // Control: the same dates unlocked are written through the same entry.
    AttendanceSeed::connection()->table('attendance_days')->where('id', $day)->update(['is_locked' => false, 'locked_at' => null, 'locked_ref' => null]);

    expect(alrRefresh($w['employee'], '2026-12-08', true))->toBe(DayOutcome::Written)
        ->and(alrDay($w['employee'], '2026-12-08'))->toMatchArray(['status' => 'on_leave', 'needs_review' => 1, 'review_reason' => 'worked_on_leave']);
});

it('reads plainly in the refresh and keeps T-041\'s locking reads in the recalculation (AC-48)', function () {
    $w = alrWorld();
    alrLeave($w, '2026-12-08', 2);
    alrPunch($w, 'clock_in', '2026-12-08', '09:00');
    alrPunch($w, 'clock_out', '2026-12-08', '17:00');

    $refresh = AttendanceLockProbe::inTransaction(AttendanceLockProbe::during(static function () use ($w): void {
        alrRefresh($w['employee'], '2026-12-08', true);
    }));

    // Liveness: the refresh read the day, the punches and the leave, and wrote the day.
    $tables = static fn (array $statements, string $table): array => array_values(array_filter($statements, static fn (string $sql): bool => str_contains($sql, '"'.$table.'"')));

    expect($tables($refresh, 'attendance_days'))->not->toBe([])
        ->and($tables($refresh, 'attendance_records'))->not->toBe([])
        ->and($tables($refresh, 'leave_request_days'))->not->toBe([]);

    foreach ($refresh as $statement) {
        expect($statement)->not->toContain(LockMarkingGrammar::FOR_UPDATE);
        expect($statement)->not->toContain(LockMarkingGrammar::SHARED);
    }

    // The T-041 entry keeps its marks: the day FOR UPDATE and the punches under a shared lock (and no mark on the leave read).
    alrClear($w['employee'], '2026-12-08');

    $recalculate = AttendanceLockProbe::inTransaction(AttendanceLockProbe::during(static function () use ($w): void {
        alrRecalculate($w['employee'], '2026-12-08', true);
    }));

    $dayReads = array_values(array_filter($tables($recalculate, 'attendance_days'), static fn (string $sql): bool => str_starts_with($sql, 'select')));
    $punchReads = array_values(array_filter($tables($recalculate, 'attendance_records'), static fn (string $sql): bool => str_starts_with($sql, 'select')));
    $leaveReads = $tables($recalculate, 'leave_request_days');

    expect($dayReads[0])->toContain(LockMarkingGrammar::FOR_UPDATE)
        ->and($punchReads[0])->toContain(LockMarkingGrammar::SHARED)
        ->and($leaveReads)->not->toBe([]);

    foreach ($leaveReads as $statement) {
        expect($statement)->not->toContain(LockMarkingGrammar::FOR_UPDATE);
        expect($statement)->not->toContain(LockMarkingGrammar::SHARED);
    }
});

it('selects only the id and the lock flag of the earlier day row, in either entry (AC-37 column half)', function () {
    $w = alrWorld();
    alrLeave($w, '2026-12-08', 2);

    // The row exists already, so any read of its earlier figures would show.
    alrRecalculate($w['employee'], '2026-12-08', true);

    $refresh = AttendanceLockProbe::inTransaction(AttendanceLockProbe::during(static function () use ($w): void {
        alrRefresh($w['employee'], '2026-12-08', true);
    }));

    $reads = array_values(array_filter($refresh, static fn (string $sql): bool => str_starts_with($sql, 'select') && str_contains($sql, 'from "attendance_days"')));

    expect($reads)->toHaveCount(1)
        ->and($reads[0])->toContain('select "id", "is_locked" from "attendance_days"');

    // The recalculation reads the whole row FOR UPDATE (T-041) but never selects the leave columns by name.
    $recalculate = AttendanceLockProbe::inTransaction(AttendanceLockProbe::during(static function () use ($w): void {
        alrRecalculate($w['employee'], '2026-12-08', true);
    }));

    foreach ($recalculate as $statement) {
        if (str_starts_with($statement, 'select')) {
            expect($statement)->not->toContain('select "leave_request_id"');
            expect($statement)->not->toContain('"leave_paid_quantity" from');
        }
    }
});

it('does not hand a request a day by the request\'s branch: a no-punch day takes the assignment\'s branch, in both entries (AC-36, D-34)', function () {
    $w = alrWorld();
    $elsewhere = AttendanceSeed::branch('Pacific/Auckland');
    $request = LeaveSeed::request($w['employee'], $w['type'], $elsewhere, ['status' => 'approved', 'from_date' => '2026-12-08', 'to_date' => '2026-12-08', 'days' => '1.0000']);
    LeaveSeed::requestDay($request, $w['employee'], '2026-12-08');

    // The request names a branch the assignment does not; the day it shows is the rebuild's, whichever way it is stored.
    expect(alrBothWays($w['employee'], '2026-12-08', true))->toMatchArray(['status' => 'on_leave', 'leave_request_id' => $request]);
});

it('keeps the figures of a day with no leave exactly as T-041 gives them, through both entries (AC-23)', function () {
    $w = alrWorld();
    alrPunch($w, 'clock_in', '2026-12-08', '09:30');
    alrPunch($w, 'clock_out', '2026-12-08', '17:30');

    $day = alrBothWays($w['employee'], '2026-12-08', true);

    expect($day)->toMatchArray([
        'status' => 'late', 'worked_minutes' => 480, 'late_minutes' => 30, 'early_leave_minutes' => 0, 'needs_review' => 0,
        'review_reason' => null, 'leave_request_id' => null, 'leave_paid_quantity' => '0.0000', 'leave_unpaid_quantity' => '0.0000',
    ]);
});

it('counts only approved requests: a pending, a rejected and a cancelled one leave the day as T-041 gives it (AC-10, AC-23)', function () {
    $w = alrWorld();

    foreach (['pending', 'rejected', 'cancelled'] as $status) {
        alrLeave($w, '2026-12-08', 2, true, null, null, $status);
    }

    expect(alrBothWays($w['employee'], '2026-12-08', true))->toMatchArray([
        'status' => 'absent', 'leave_request_id' => null, 'leave_paid_quantity' => '0.0000', 'leave_unpaid_quantity' => '0.0000',
    ]);
});
