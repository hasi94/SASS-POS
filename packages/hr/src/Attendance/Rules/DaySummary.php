<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Rules;

use Flexipos\Hr\Attendance\Support\AttendanceLimits;
use Flexipos\Hr\Attendance\Support\BreakPolicy;
use Flexipos\Hr\Attendance\Support\DayStatus;
use Flexipos\Hr\Attendance\Support\PunchSource;
use Flexipos\Hr\Attendance\Support\PunchType;
use LogicException;

/**
 * The day figures, pure and deterministic (T-041 plan section 4; AC-46,
 * AC-55 to AC-60; D-16 to D-19, D-34, D-53).
 *
 * From the employee's effective punches of one business date, the shift in
 * force and the settings, and from nothing else, so deleting a day and
 * recomputing it reproduces it (AC-62). There is no database here and no clock:
 * `$now` is handed in.
 *
 * 1. The punches are walked in sort order. A clock-in opens a session, a break
 *    start a break, a break end closes it, and a clock-out closes an open break
 *    at its own instant and then the session (D-10).
 * 2. Every interval is floored to whole seconds. A **closed** session
 *    contributes its duration less the breaks inside it. An **open** session
 *    contributes nothing, and its breaks nothing either (D-53).
 * 3. Policy `deduct_scheduled_when_none`: with a shift in force, a scheduled
 *    break above zero and **no** recorded break in any closed session, the
 *    shift's break is deducted once, never more than the closed-session time,
 *    and added to the break seconds.
 * 4. Worked and break minutes are the seconds floored **once, over the day**
 *    (D-34), never per session: two sessions of 3,594 seconds are 119
 *    minutes, not 118.
 * 5. `first_in` is the earliest clock-in (an open session counts), `last_out`
 *    the latest clock-out (a system close counts).
 * 6. Late: with a shift and a first-in, the whole minutes from the shift start
 *    to the first-in, **only when** the first-in is after the start plus the
 *    grace (grace is a threshold, not a deduction, D-17). Early leave is the
 *    mirror at the shift end. The wall-clock times are converted in the zone
 *    of the branch of the first punch.
 * 7. Status, first that applies: worked below the half-day threshold is
 *    absent, below the full-day threshold half day, any late minutes late,
 *    otherwise present (D-18).
 * 8. Overtime is what is worked past the overtime threshold, none when the
 *    threshold is null (D-19, D-37).
 * 9. `needs_review` is true exactly when the day holds an open session that is
 *    stale at `$now` or a system clock-out (AC-60).
 *
 * **Approved leave** (T-045, D-3 to D-6, `$input->leave`): it zeroes the late
 * minutes on a morning half or a whole day and the early-leave minutes on an
 * afternoon half or a whole day, before step 7 reads them; {@see LeaveDayRules}
 * then turns the status into `on_leave` where leave rules and adds the review
 * reason `worked_on_leave` for a whole day with an effective clock-in. Worked,
 * break and overtime minutes and every threshold are untouched, so overtime
 * keeps its T-041 meaning (D-6).
 */
final class DaySummary
{
    /**
     * @throws LogicException a shift is in force and no zone was given
     */
    public static function compute(DayInput $input): DayFigures
    {
        $sorted = Punch::sorted($input->punches);

        $workedSeconds = 0;
        $breakSeconds = 0;
        $grossClosedSeconds = 0;
        $anyRecordedBreak = false;
        $firstIn = null;
        $lastOut = null;
        $systemClose = false;

        /** @var Punch|null $open the clock-in of the session still open */
        $open = null;
        $breakFrom = null;
        $sessionBreaks = [];

        foreach ($sorted as $punch) {
            if ($punch->type === PunchType::ClockIn) {
                $firstIn ??= $punch->at;

                if ($open === null) {
                    $open = $punch;
                    $breakFrom = null;
                    $sessionBreaks = [];
                }

                continue;
            }

            if ($open === null) {
                // A punch with no session to belong to: nothing in a valid sequence, and nothing worked.
                if ($punch->type === PunchType::ClockOut) {
                    $lastOut = $punch->at;
                    $systemClose = $systemClose || $punch->source === PunchSource::System;
                }

                continue;
            }

            if ($punch->type === PunchType::BreakStart) {
                $breakFrom ??= $punch->at;
            } elseif ($punch->type === PunchType::BreakEnd) {
                if ($breakFrom !== null) {
                    $sessionBreaks[] = [$breakFrom, $punch->at];
                    $breakFrom = null;
                }
            } else {
                // A clock-out: a break still running ends here, then the session closes.
                if ($breakFrom !== null) {
                    $sessionBreaks[] = [$breakFrom, $punch->at];
                    $breakFrom = null;
                }

                $sessionSeconds = self::seconds($punch->at - $open->at);
                $inBreaks = 0;

                foreach ($sessionBreaks as [$from, $to]) {
                    $inBreaks += self::seconds($to - $from);
                }

                $grossClosedSeconds += $sessionSeconds;
                $workedSeconds += max(0, $sessionSeconds - $inBreaks);
                $breakSeconds += $inBreaks;
                $anyRecordedBreak = $anyRecordedBreak || $sessionBreaks !== [];
                $lastOut = $punch->at;
                $systemClose = $systemClose || $punch->source === PunchSource::System;
                $open = null;
                $sessionBreaks = [];
            }
        }

        if ($input->policy->breakPolicy === BreakPolicy::DeductScheduledWhenNone
            && $input->shift !== null
            && $input->shift->breakMinutes > 0
            && ! $anyRecordedBreak
        ) {
            $deduction = min($input->shift->breakMinutes * AttendanceLimits::SECONDS_PER_MINUTE, $grossClosedSeconds);
            $workedSeconds -= $deduction;
            $breakSeconds += $deduction;
        }

        $worked = intdiv($workedSeconds, AttendanceLimits::SECONDS_PER_MINUTE);
        $break = intdiv($breakSeconds, AttendanceLimits::SECONDS_PER_MINUTE);

        [$late, $early] = self::lateAndEarly($input, $firstIn, $lastOut);

        // Leave excuses its own side of the day (T-045 D-4): the minutes it excuses are zero, the other side is as before.
        $late = $input->leave->excusesLate() ? 0 : $late;
        $early = $input->leave->excusesEarly() ? 0 : $early;

        $thresholds = $input->shift === null ? Thresholds::forDefaults($input->policy) : Thresholds::forShift($input->shift);

        $fromPunches = match (true) {
            $worked < $thresholds->halfDayMinutes => DayStatus::Absent,
            $worked < $thresholds->fullDayMinutes => DayStatus::HalfDay,
            $late > 0 => DayStatus::Late,
            default => DayStatus::Present,
        };

        // The input punches are the effective ones, so any clock-in among them is an effective clock-in.
        $hasClockIn = $firstIn !== null;

        $missedClockOut = $systemClose
            || ($open !== null && PunchSequence::isStale($open, $input->now, $input->policy->maxSessionHours));

        $reason = LeaveDayRules::reviewReason($missedClockOut, $input->leave, $hasClockIn);

        return new DayFigures(
            $firstIn,
            $lastOut,
            $worked,
            $break,
            $late,
            $early,
            $thresholds->overtimeOf($worked),
            LeaveDayRules::status($fromPunches, $input->leave, $hasClockIn),
            $reason !== null,
            $reason,
        );
    }

    /**
     * Late and early-leave minutes, both zero with no shift in force.
     *
     * @return array{0: int, 1: int}
     *
     * @throws LogicException a shift is in force and no zone was given
     */
    private static function lateAndEarly(DayInput $input, ?int $firstIn, ?int $lastOut): array
    {
        $shift = $input->shift;

        if ($shift === null) {
            return [0, 0];
        }

        if ($input->timezone === null) {
            throw new LogicException('A shift is in force but the day has no branch timezone to read its times in.');
        }

        $grace = $shift->graceMinutes * AttendanceLimits::MILLIS_PER_MINUTE;
        $late = 0;
        $early = 0;

        if ($firstIn !== null) {
            $start = WallClock::toUtc($input->businessDate, $shift->startTime, $input->timezone);

            if ($firstIn > $start + $grace) {
                $late = intdiv($firstIn - $start, AttendanceLimits::MILLIS_PER_MINUTE);
            }
        }

        if ($lastOut !== null) {
            $endDate = $shift->crossesMidnight ? WallClock::addDays($input->businessDate, 1) : $input->businessDate;
            $end = WallClock::toUtc($endDate, $shift->endTime, $input->timezone);

            if ($lastOut < $end - $grace) {
                $early = intdiv($end - $lastOut, AttendanceLimits::MILLIS_PER_MINUTE);
            }
        }

        return [$late, $early];
    }

    /** A duration in milliseconds as whole seconds, floored (D-34). */
    private static function seconds(int $milliseconds): int
    {
        return intdiv($milliseconds, AttendanceLimits::MILLIS_PER_SECOND);
    }
}
