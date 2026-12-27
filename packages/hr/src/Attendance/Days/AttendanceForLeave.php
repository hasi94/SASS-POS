<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Days;

use Flexipos\Hr\Attendance\Rows\DayRows;
use Flexipos\Hr\Attendance\Rules\DayLeave;
use Flexipos\Hr\Attendance\Support\AttendanceLimits;
use Flexipos\Hr\Support\TenantConnection;
use LogicException;

/**
 * The one door from leave into attendance tables (T-044 plan Ruling 2, AC-6,
 * AC-35, AC-40; T-045 plan Ruling 6, AC-6, AC-25 to AC-30, AC-36, D-9, D-20).
 *
 * Leave never names an attendance table and never imports an attendance rows
 * class: it asks these three questions of attendance's own classes and gets
 * plain values back.
 *
 * - {@see self::rosteredDates()}: which of the given dates the employee has a
 *   shift in force on, by the roster's single resolution (the assignment whose
 *   range and weekdays contain the date; its shift may be inactive). One read of
 *   the employee's assignments and one per distinct shift, however many dates.
 *   A read.
 * - {@see self::lockedDates()}: the dates in a range on which the employee has
 *   an attendance day that payroll locked, under a shared lock. A date with no
 *   day row (a rest day, an unpunched date before the rebuild wrote its absent
 *   row) cannot be seen as locked: the stated gap of the plan's Ruling 10. A
 *   read.
 * - {@see self::refreshDays()}: **the only write leave makes to attendance.**
 *   The day rows of one employee for the given dates, recomputed from their
 *   punches, the shift, the settings and the approved leave, through
 *   {@see DayRecalculator::refreshForLeave()}. Leave's decisions (an approval,
 *   the cancellation of approved leave and a revocation) call it, once, inside
 *   their own transaction, after the employee's row is locked and the request's
 *   status has changed, before the decision's audit row.
 *
 * `refreshDays` has no permission check of its own: the calling operation
 * authorizes (AC-49). A locked date is skipped and reported, never written
 * (AC-29). Any exception, such as a punch at a branch whose zone cannot be read,
 * propagates and the caller's transaction rolls back: the refresh fails closed,
 * with no fallback zone (AC-30). It refuses, with a `LogicException`, to run
 * outside a transaction, with no dates, or with more dates than a request can
 * count.
 */
final class AttendanceForLeave
{
    public function __construct(
        private readonly ShiftResolver $shifts,
        private readonly DayRows $days,
        private readonly TenantConnection $tenant,
        private readonly DayRebuilder $rebuilder,
        private readonly DayRecalculator $recalculator,
    ) {}

    /**
     * @param  list<string>  $dates  `Y-m-d`
     * @return list<string> the given dates that have a shift in force, in the order given
     */
    public function rosteredDates(string $employeeId, array $dates): array
    {
        $rostered = [];

        foreach ($this->shifts->forDates($employeeId, $dates) as $date => $shift) {
            if ($shift !== null) {
                $rostered[] = $date;
            }
        }

        return $rostered;
    }

    /**
     * @return list<string> `Y-m-d`, in date order
     */
    public function lockedDates(string $employeeId, string $from, string $to): array
    {
        return $this->days->lockedDatesInRangeShared($employeeId, $from, $to);
    }

    /**
     * Recompute one employee's day rows for the given dates.
     *
     * @param  list<string>  $dates  `Y-m-d`, the request's counted dates: at most 366, never empty
     * @param  int  $nowMs  the one instant the decision read from the clock
     *
     * @throws LogicException no transaction is open, no date was given, or too many
     */
    public function refreshDays(string $employeeId, array $dates, int $nowMs, string $actorId): LeaveDayRefresh
    {
        if ($this->tenant->get()->transactionLevel() < 1) {
            throw new LogicException('The day refresh of a leave decision runs inside the decision\'s transaction.');
        }

        $sorted = array_values(array_unique($dates));
        sort($sorted, SORT_STRING);

        if ($sorted === [] || count($sorted) > AttendanceLimits::RANGE_DAYS_MAX) {
            throw new LogicException('The day refresh of a leave decision takes between one date and the most a request can count.');
        }

        $first = $sorted[0];
        $last = $sorted[count($sorted) - 1];

        $owed = $this->rebuilder->rosteredDates($employeeId, $first, $last, $nowMs);
        // One read of the approved leave for the whole range; each date takes its own part (plain, after the caller's lock).
        $leaves = $this->recalculator->leaveByDate($employeeId, $first, $last);
        $context = $this->recalculator->context();

        $written = 0;
        $removed = 0;
        $untouched = 0;
        $locked = [];

        foreach ($sorted as $date) {
            $outcome = $this->recalculator->refreshForLeave($context, $employeeId, $date, $nowMs, $actorId, in_array($date, $owed, true), $leaves[$date] ?? DayLeave::none());

            match ($outcome) {
                DayOutcome::Written => $written++,
                DayOutcome::Removed => $removed++,
                DayOutcome::Locked => $locked[] = $date,
                DayOutcome::Absent => $untouched++,
            };
        }

        return new LeaveDayRefresh($written, $removed, $untouched, $locked);
    }
}
