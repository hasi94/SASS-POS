<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Days;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Days\DayContext;
use Flexipos\Hr\Attendance\Days\DayOutcome;
use Flexipos\Hr\Attendance\Days\DayRecalculator;
use Flexipos\Hr\Attendance\Settings\AttendanceSettings;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceQueryLog;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use LogicException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 13 - the day recalculation through the database (AC-55 to
| AC-60, AC-62, AC-63, AC-75)
|--------------------------------------------------------------------------
|
| Worked examples W1, W7, W11 and W17 of the plan's section 4 run end to end:
| punch rows in, a day row out. The pure figures are proved by
| `AttendanceDaySummaryTest`; what is proved here is the glue: which punches
| count (a voided one does not), which shift is in force, which branch's
| settings and zone apply, that a locked day is never written, that the stamp is
| the injected clock, and which day rows exist at all.
|
| Zone `Asia/Colombo` (UTC+05:30) unless stated. March 2026: the 1st is a
| Sunday, the 2nd a Monday.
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
 * Recalculate one day in a transaction, as every caller does, and give back the outcome.
 */
function attRecalc(string $employee, string $date, string $nowIso, bool $force = false, ?string $fallbackBranch = null): DayOutcome
{
    return AttendanceSeed::connection()->transaction(function () use ($employee, $date, $nowIso, $force, $fallbackBranch): DayOutcome {
        $recalculator = app(DayRecalculator::class);

        return $recalculator->recalculate($recalculator->context(), $employee, $date, AttendanceSeed::ms($nowIso), null, $force, $fallbackBranch);
    });
}

/**
 * @return array<string, mixed>|null
 */
function attDayOf(string $employee, string $date): ?array
{
    $row = AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $employee)->where('business_date', $date)->first();

    return $row === null ? null : (array) $row;
}

/**
 * A worker and a Colombo branch, with shift S1 (09:00 to 17:00, 60-minute break, grace 10, half 4 h, full 8 h,
 * overtime after 480) assigned on every weekday.
 *
 * @return array{employee: string, branch: string, shift: string}
 */
function attDayWorld(): array
{
    $employee = AttendanceSeed::employee('worker');
    $shift = AttendanceSeed::shift('S1');
    AttendanceSeed::assignment($employee, $shift);

    return ['employee' => $employee, 'branch' => AttendanceSeed::branch(), 'shift' => $shift];
}

it('computes W1 end to end: an on-time day is present with no late, early or overtime minutes', function () {
    $w = attDayWorld();
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-03-02T03:30:00Z', '2026-03-02');
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_out', '2026-03-02T11:30:00Z', '2026-03-02');

    expect(attRecalc($w['employee'], '2026-03-02', '2026-03-03T00:00:00Z'))->toBe(DayOutcome::Written);

    expect(attDayOf($w['employee'], '2026-03-02'))->toMatchArray([
        'shift_id' => $w['shift'], 'first_in' => '2026-03-02 03:30:00.000', 'last_out' => '2026-03-02 11:30:00.000',
        'worked_minutes' => 480, 'break_minutes' => 0, 'late_minutes' => 0, 'early_leave_minutes' => 0, 'overtime_minutes' => 0,
        'status' => 'present', 'needs_review' => 0, 'review_reason' => null, 'is_locked' => 0, 'recalculated_at' => '2026-03-03 00:00:00.000',
    ]);
});

it('computes W7 end to end: seconds summed over the day then floored once, a break, an early leave', function () {
    $w = attDayWorld();
    // 08:00:00 to 16:00:30 local with a break 12:00:00 to 12:29:30: 28,830 s less 1,770 s is 27,060 s.
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-03-02T02:30:00Z', '2026-03-02');
    AttendanceSeed::punch($w['employee'], $w['branch'], 'break_start', '2026-03-02T06:30:00Z', '2026-03-02');
    AttendanceSeed::punch($w['employee'], $w['branch'], 'break_end', '2026-03-02T06:59:30Z', '2026-03-02');
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_out', '2026-03-02T10:30:30Z', '2026-03-02');

    attRecalc($w['employee'], '2026-03-02', '2026-03-03T00:00:00Z');

    expect(attDayOf($w['employee'], '2026-03-02'))->toMatchArray([
        'worked_minutes' => 451, 'break_minutes' => 29, 'late_minutes' => 0, 'early_leave_minutes' => 59, 'status' => 'half_day',
    ]);
});

it('computes W11 end to end: a night session across midnight belongs to its starting date, in the branch zone', function () {
    $employee = AttendanceSeed::employee('night');
    $branch = AttendanceSeed::branch();
    $night = AttendanceSeed::shift('S2', ['start_time' => '22:00:00', 'end_time' => '06:00:00', 'crosses_midnight' => true, 'break_minutes' => 30, 'grace_minutes' => 5]);
    AttendanceSeed::assignment($employee, $night);

    // 22:03 local on 2026-03-01 is 16:33Z; 06:30 local on 2026-03-02 is 01:00Z.
    AttendanceSeed::punch($employee, $branch, 'clock_in', '2026-03-01T16:33:00Z', '2026-03-01');
    AttendanceSeed::punch($employee, $branch, 'clock_out', '2026-03-02T01:00:00Z', '2026-03-01');

    attRecalc($employee, '2026-03-01', '2026-03-03T00:00:00Z');

    expect(attDayOf($employee, '2026-03-01'))->toMatchArray([
        'worked_minutes' => 507, 'late_minutes' => 0, 'early_leave_minutes' => 0, 'overtime_minutes' => 27, 'status' => 'present',
    ])
        // The date after holds no punch and, with no force, no row.
        ->and(attDayOf($employee, '2026-03-02'))->toBeNull();
});

it('computes W17 end to end: a system close at the clock-in instant is zero worked time and needs review', function () {
    $w = attDayWorld();
    $clockIn = AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-03-01T08:00:00Z', '2026-03-01');
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_out', '2026-03-01T08:00:00Z', '2026-03-01', [
        'source' => 'system', 'note' => 'missed_clock_out', 'entered_by' => null,
    ]);

    attRecalc($w['employee'], '2026-03-01', '2026-03-02T00:01:00Z');

    expect(attDayOf($w['employee'], '2026-03-01'))->toMatchArray([
        'first_in' => '2026-03-01 08:00:00.000', 'last_out' => '2026-03-01 08:00:00.000', 'worked_minutes' => 0,
        'status' => 'absent', 'needs_review' => 1, 'review_reason' => 'missed_clock_out',
    ])
        ->and($clockIn)->not->toBeEmpty();
});

it('computes W18 end to end: a correction that voids the system close and adds the true clock-out clears the review', function () {
    $w = attDayWorld();
    $employee = $w['employee'];
    AttendanceSeed::punch($employee, $w['branch'], 'clock_in', '2026-03-01T08:00:00Z', '2026-03-01');
    $close = AttendanceSeed::punch($employee, $w['branch'], 'clock_out', '2026-03-01T08:00:00Z', '2026-03-01', ['source' => 'system', 'note' => 'missed_clock_out']);

    attRecalc($employee, '2026-03-01', '2026-03-02T00:01:00Z');

    expect(attDayOf($employee, '2026-03-01')['needs_review'])->toBe(1);

    $correction = AttendanceSeed::correction($employee, $w['branch'], AttendanceSeed::employee('requester'), '2026-03-01');
    AttendanceSeed::void($close, $correction, $employee);
    AttendanceSeed::punch($employee, $w['branch'], 'clock_out', '2026-03-01T16:00:00Z', '2026-03-01', ['source' => 'manual', 'is_manual' => true, 'time_source' => 'correction']);

    attRecalc($employee, '2026-03-01', '2026-03-02T00:02:00Z');

    expect(attDayOf($employee, '2026-03-01'))->toMatchArray([
        'worked_minutes' => 480, 'last_out' => '2026-03-01 16:00:00.000', 'needs_review' => 0, 'review_reason' => null,
    ]);
});

it('flags a stale open session only strictly past the limit, and an in-progress one not at all (W10, W16)', function () {
    $w = attDayWorld();
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-03-01T08:00:00Z', '2026-03-01');

    attRecalc($w['employee'], '2026-03-01', '2026-03-01T12:00:00Z');

    expect(attDayOf($w['employee'], '2026-03-01'))->toMatchArray(['worked_minutes' => 0, 'last_out' => null, 'status' => 'absent', 'needs_review' => 0]);

    // Exactly 16 hours after the clock-in: not stale. One minute later: stale.
    attRecalc($w['employee'], '2026-03-01', '2026-03-02T00:00:00Z');

    expect(attDayOf($w['employee'], '2026-03-01')['needs_review'])->toBe(0);

    attRecalc($w['employee'], '2026-03-01', '2026-03-02T00:01:00Z');

    expect(attDayOf($w['employee'], '2026-03-01'))->toMatchArray(['needs_review' => 1, 'review_reason' => 'missed_clock_out']);
});

it('never writes a locked day, and says so (AC-39, AC-69)', function () {
    $w = attDayWorld();
    $id = AttendanceSeed::day($w['employee'], '2026-03-02', [
        'shift_id' => $w['shift'], 'worked_minutes' => 111, 'status' => 'half_day', 'is_locked' => true,
        'locked_at' => AttendanceSeed::NOW, 'locked_ref' => 'PAY-1', 'recalculated_at' => '2026-03-02 00:00:00.000',
    ]);
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-03-02T03:30:00Z', '2026-03-02');
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_out', '2026-03-02T11:30:00Z', '2026-03-02');

    $before = AttendanceSeed::snapshot('attendance_days');

    expect(attRecalc($w['employee'], '2026-03-02', '2026-03-03T00:00:00Z'))->toBe(DayOutcome::Locked)
        ->and(AttendanceSeed::snapshot('attendance_days'))->toBe($before)
        ->and(AttendanceSeed::row('attendance_days', $id)['worked_minutes'])->toBe(111)
        ->and(AttendanceSeed::count('overtime_records'))->toBe(0);
});

it('stamps recalculated_at with the injected clock, and moves it when the clock moves (AC-75)', function () {
    $w = attDayWorld();
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-03-02T03:30:00Z', '2026-03-02');

    attRecalc($w['employee'], '2026-03-02', '2026-03-03T10:00:00.123Z');

    expect(attDayOf($w['employee'], '2026-03-02')['recalculated_at'])->toBe('2026-03-03 10:00:00.123');

    attRecalc($w['employee'], '2026-03-02', '2026-03-03T10:00:01Z');

    expect(attDayOf($w['employee'], '2026-03-02')['recalculated_at'])->toBe('2026-03-03 10:00:01.000')
        ->and(AttendanceSeed::count('attendance_days'))->toBe(1);
});

it('does not count a voided punch, and keeps the row of a date whose punches were all voided at zero (AC-58, Q-9)', function () {
    $w = attDayWorld();
    $in = AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-03-02T03:30:00Z', '2026-03-02');
    $out = AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_out', '2026-03-02T11:30:00Z', '2026-03-02');

    attRecalc($w['employee'], '2026-03-02', '2026-03-03T00:00:00Z');

    expect(attDayOf($w['employee'], '2026-03-02')['worked_minutes'])->toBe(480);

    $correction = AttendanceSeed::correction($w['employee'], $w['branch'], $w['employee'], '2026-03-02');
    AttendanceSeed::void($out, $correction, $w['employee']);

    attRecalc($w['employee'], '2026-03-02', '2026-03-03T00:01:00Z');

    // The clock-in alone is an open session: nothing worked, and the day is in progress.
    expect(attDayOf($w['employee'], '2026-03-02'))->toMatchArray(['worked_minutes' => 0, 'last_out' => null, 'first_in' => '2026-03-02 03:30:00.000']);

    AttendanceSeed::void($in, AttendanceSeed::correction($w['employee'], $w['branch'], $w['employee'], '2026-03-02'), $w['employee']);

    attRecalc($w['employee'], '2026-03-02', '2026-03-03T00:02:00Z');

    // Every punch voided: the row stays, at zero figures, and is not deleted.
    expect(attDayOf($w['employee'], '2026-03-02'))->toMatchArray([
        'worked_minutes' => 0, 'first_in' => null, 'last_out' => null, 'status' => 'absent', 'needs_review' => 0,
    ])
        ->and(AttendanceSeed::count('attendance_days'))->toBe(1);
});

it('makes no row for a date with no punch and no row, and one when the rebuild forces it (AC-58)', function () {
    $w = attDayWorld();

    expect(attRecalc($w['employee'], '2026-03-04', '2026-03-10T00:00:00Z'))->toBe(DayOutcome::Absent)
        ->and(AttendanceSeed::count('attendance_days'))->toBe(0);

    expect(attRecalc($w['employee'], '2026-03-04', '2026-03-10T00:00:00Z', true, $w['branch']))->toBe(DayOutcome::Written)
        ->and(attDayOf($w['employee'], '2026-03-04'))->toMatchArray([
            'shift_id' => $w['shift'], 'first_in' => null, 'last_out' => null, 'worked_minutes' => 0, 'late_minutes' => 0,
            'early_leave_minutes' => 0, 'status' => 'absent', 'needs_review' => 0,
        ]);
});

it('leaves a no-shift day with a null shift and no late or early minutes, on the settings\' defaults (AC-58)', function () {
    $employee = AttendanceSeed::employee('floater');
    $branch = AttendanceSeed::branch();
    // 08:00 to 16:20 local, 500 minutes: no shift, defaults 240 / 480 / 480.
    AttendanceSeed::punch($employee, $branch, 'clock_in', '2026-03-02T02:30:00Z', '2026-03-02');
    AttendanceSeed::punch($employee, $branch, 'clock_out', '2026-03-02T10:50:00Z', '2026-03-02');

    attRecalc($employee, '2026-03-02', '2026-03-03T00:00:00Z');

    expect(attDayOf($employee, '2026-03-02'))->toMatchArray([
        'shift_id' => null, 'worked_minutes' => 500, 'late_minutes' => 0, 'early_leave_minutes' => 0, 'overtime_minutes' => 20, 'status' => 'present',
    ]);
});

it('reads the thresholds at the branch of the first punch, so one branch\'s override moves its days and not another\'s (AC-13, AC-58)', function () {
    AttendanceSeed::registerSettings();

    $employee = AttendanceSeed::employee('floater');
    $strict = AttendanceSeed::branch();
    $plain = AttendanceSeed::branch();
    // 250 minutes worked on each of two days: half a day on the defaults (240 and 480).
    AttendanceSeed::punch($employee, $strict, 'clock_in', '2026-03-02T03:00:00Z', '2026-03-02');
    AttendanceSeed::punch($employee, $strict, 'clock_out', '2026-03-02T07:10:00Z', '2026-03-02');
    AttendanceSeed::punch($employee, $plain, 'clock_in', '2026-03-03T03:00:00Z', '2026-03-03');
    AttendanceSeed::punch($employee, $plain, 'clock_out', '2026-03-03T07:10:00Z', '2026-03-03');

    attRecalc($employee, '2026-03-02', '2026-03-04T00:00:00Z');
    attRecalc($employee, '2026-03-03', '2026-03-04T00:00:00Z');

    expect(attDayOf($employee, '2026-03-02')['worked_minutes'])->toBe(250)
        ->and(attDayOf($employee, '2026-03-02')['status'])->toBe('half_day')
        ->and(attDayOf($employee, '2026-03-03')['status'])->toBe('half_day');

    // Raise one branch's half-day threshold past 250: the day there is now absent, the other branch's day is unmoved.
    AttendanceSeed::setting('branch', $strict, AttendanceSettings::DEFAULT_HALF_DAY_MINUTES, 300);

    attRecalc($employee, '2026-03-02', '2026-03-04T00:00:00Z');
    attRecalc($employee, '2026-03-03', '2026-03-04T00:00:00Z');

    expect(attDayOf($employee, '2026-03-02')['status'])->toBe('absent')
        ->and(attDayOf($employee, '2026-03-03')['status'])->toBe('half_day');
});

it('rebuilds a deleted day to the same columns but its id and stamp, from the punches alone (AC-62)', function () {
    $w = attDayWorld();
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-03-02T03:41:00Z', '2026-03-02');
    AttendanceSeed::punch($w['employee'], $w['branch'], 'break_start', '2026-03-02T06:30:00Z', '2026-03-02');
    AttendanceSeed::punch($w['employee'], $w['branch'], 'break_end', '2026-03-02T07:00:00Z', '2026-03-02');
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_out', '2026-03-02T12:30:00Z', '2026-03-02');

    attRecalc($w['employee'], '2026-03-02', '2026-03-03T00:00:00Z');
    $first = attDayOf($w['employee'], '2026-03-02');

    // The day carries overtime, whose record points at it; both go, and the rebuild brings both back.
    expect($first['overtime_minutes'])->toBeGreaterThan(0);
    AttendanceSeed::connection()->table('overtime_records')->where('employee_id', $w['employee'])->delete();
    AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $w['employee'])->delete();

    attRecalc($w['employee'], '2026-03-02', '2026-03-05T00:00:00Z');
    $second = attDayOf($w['employee'], '2026-03-02');

    unset($first['id'], $first['recalculated_at'], $second['id'], $second['recalculated_at']);

    expect($first['worked_minutes'])->toBeGreaterThan(0)
        ->and($second)->toBe($first);
});

it('fails closed on a branch whose zone is not an identifier: no row is written (AC-34)', function () {
    $w = attDayWorld();
    $bad = AttendanceSeed::branch('Mars/Olympus_Mons');
    AttendanceSeed::punch($w['employee'], $bad, 'clock_in', '2026-03-02T03:30:00Z', '2026-03-02');
    AttendanceSeed::punch($w['employee'], $bad, 'clock_out', '2026-03-02T11:30:00Z', '2026-03-02');

    expect(fn () => attRecalc($w['employee'], '2026-03-02', '2026-03-03T00:00:00Z'))->toThrow(LogicException::class)
        ->and(AttendanceSeed::count('attendance_days'))->toBe(0)
        ->and(AttendanceSeed::count('overtime_records'))->toBe(0);
});

it('fails closed on a branch the directory does not know (AC-34)', function () {
    $w = attDayWorld();
    // No row names this branch any more: the stand-in's keys are switched off just long enough to remove it.
    $gone = AttendanceSeed::branch();
    AttendanceSeed::punch($w['employee'], $gone, 'clock_in', '2026-03-02T03:30:00Z', '2026-03-02');
    AttendanceSeed::connection()->statement('pragma foreign_keys = off');
    AttendanceSeed::connection()->table('branches')->where('id', $gone)->delete();
    AttendanceSeed::connection()->statement('pragma foreign_keys = on');

    expect(fn () => attRecalc($w['employee'], '2026-03-02', '2026-03-03T00:00:00Z'))->toThrow(LogicException::class)
        ->and(AttendanceSeed::count('attendance_days'))->toBe(0);
});

it('still recomputes a day whose branch was soft-deleted afterwards, in the zone the branch stored: history does not change meaning (AC-34)', function () {
    $w = attDayWorld();
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-03-02T03:30:00Z', '2026-03-02');
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_out', '2026-03-02T11:30:00Z', '2026-03-02');
    AttendanceSeed::connection()->table('branches')->where('id', $w['branch'])->update(['deleted_at' => AttendanceSeed::NOW]);

    expect(attRecalc($w['employee'], '2026-03-02', '2026-03-03T00:00:00Z'))->toBe(DayOutcome::Written)
        ->and(attDayOf($w['employee'], '2026-03-02'))->toMatchArray(['worked_minutes' => 480, 'status' => 'present']);

    // Control: a branch no row names still fails closed (the test above), so the fix did not open that door.
});

it('reads the settings and the zone of a branch once per operation, not once per day (Ruling 6)', function () {
    $w = attDayWorld();

    foreach (['2026-03-02', '2026-03-03', '2026-03-04'] as $date) {
        AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', $date.'T03:30:00Z', $date);
    }

    /**
     * Recalculate the three days, sharing one context or building one per day, and count what was read.
     *
     * @return array{settings: int, zones: int}
     */
    $reads = function (bool $shared) use ($w): array {
        $log = AttendanceQueryLog::attach();

        $log->during(function () use ($w, $shared): void {
            $recalculator = app(DayRecalculator::class);
            $context = $recalculator->context();

            AttendanceSeed::connection()->transaction(function () use ($recalculator, $context, $w, $shared): void {
                foreach (['2026-03-02', '2026-03-03', '2026-03-04'] as $date) {
                    $recalculator->recalculate($shared ? $context : $recalculator->context(), $w['employee'], $date, AttendanceSeed::ms('2026-03-05T00:00:00Z'), null);
                }
            });
        });

        $named = static fn (string $table): int => count(array_filter($log->entries, static fn (array $entry): bool => str_contains($entry['sql'], '"'.$table.'"')));

        return ['settings' => $named('settings_registry') + $named('settings'), 'zones' => $named('branches')];
    };

    $once = $reads(true);
    $perDay = $reads(false);

    // One context asks once per branch; three contexts ask three times. The difference is the memory, and nothing else.
    expect($once['zones'])->toBe(1)
        ->and($once['settings'])->toBeGreaterThan(0)
        ->and($perDay['zones'])->toBe(3)
        ->and($perDay['settings'])->toBe(3 * $once['settings']);
});

it('caches nothing across contexts: a changed setting is read by the next operation (T-014 Ruling 15)', function () {
    AttendanceSeed::registerSettings();
    $w = attDayWorld();
    $recalculator = app(DayRecalculator::class);

    $first = $recalculator->context();

    expect($first->policyAt($w['branch'])->maxSessionHours)->toBe(16);

    AttendanceSeed::setting('company', null, AttendanceSettings::MAX_SESSION_HOURS, 20);

    expect($first->policyAt($w['branch'])->maxSessionHours)->toBe(16)
        ->and($recalculator->context()->policyAt($w['branch'])->maxSessionHours)->toBe(20)
        ->and($first)->toBeInstanceOf(DayContext::class);
});
