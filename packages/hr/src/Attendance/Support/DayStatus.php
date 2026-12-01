<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Support;

/**
 * The status of an attendance day (T-041 AC-57, D-18, D-3; T-045 AC-16, D-2,
 * D-3).
 *
 * Five are built. `on_leave` is the one status paid and unpaid leave share
 * (the two quantities on the day carry the difference); `holiday`, `weekend`
 * and `no_pay` wait for the holiday calendar. The published contract's
 * `AttendanceDay::STATUSES` names the same five in the same order; a test
 * keeps them equal.
 */
enum DayStatus: string
{
    case Present = 'present';
    case Late = 'late';
    case HalfDay = 'half_day';
    case Absent = 'absent';
    case OnLeave = 'on_leave';
}
