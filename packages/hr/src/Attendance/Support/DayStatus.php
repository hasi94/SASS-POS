<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Support;

/**
 * The status of an attendance day (T-041 AC-57, D-18, D-3).
 *
 * Four are built. `on_leave`, `holiday`, `weekend` and `no_pay` wait for leave
 * and the holiday calendar. The published contract's
 * `AttendanceDay::STATUSES` names the same four; a test keeps them equal.
 */
enum DayStatus: string
{
    case Present = 'present';
    case Late = 'late';
    case HalfDay = 'half_day';
    case Absent = 'absent';
}
