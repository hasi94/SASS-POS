<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Support;

/**
 * How a leave request is counted (T-044 AC-15, AC-34, AC-35, D-10).
 *
 * Stored as `leave_types.counts_as`, one place for the closed set. A
 * `working_day` type counts exactly the dates on which the employee has a shift
 * in force; a `calendar_day` type counts every date of the range. Holidays are
 * not excluded under either (FP-507).
 */
enum CountsAs: string
{
    case WorkingDay = 'working_day';

    case CalendarDay = 'calendar_day';
}
