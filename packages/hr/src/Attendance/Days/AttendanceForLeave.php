<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Days;

use Flexipos\Hr\Attendance\Rows\DayRows;

/**
 * The one door from leave into attendance tables (T-044 plan Ruling 2, AC-6,
 * AC-35, AC-40).
 *
 * Leave never names an attendance table and never imports an attendance rows
 * class: it asks these two questions of attendance's own classes and gets plain
 * dates back. Both are **reads**; leave writes no attendance row (AC-56).
 *
 * - {@see self::rosteredDates()}: which of the given dates the employee has a
 *   shift in force on, by the roster's single resolution (the assignment whose
 *   range and weekdays contain the date; its shift may be inactive). One read of
 *   the employee's assignments and one per distinct shift, however many dates.
 * - {@see self::lockedDates()}: the dates in a range on which the employee has
 *   an attendance day that payroll locked, under a shared lock. A date with no
 *   day row (a rest day, an unpunched date before the rebuild wrote its absent
 *   row) cannot be seen as locked: the stated gap of the plan's Ruling 10.
 */
final class AttendanceForLeave
{
    public function __construct(
        private readonly ShiftResolver $shifts,
        private readonly DayRows $days,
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
}
