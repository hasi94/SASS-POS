<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Hr;

/**
 * Why {@see PayrollAttendance} refused a call (T-041 plan Ruling 9, AC-67,
 * AC-69, AC-70).
 *
 * A closed set, each a stable snake_case identifier a payroll caller may
 * switch on.
 */
enum PayrollAttendanceRefusal: string
{
    /** An id or a date is malformed, or the reference is outside 1 to 80 characters. */
    case Validation = 'validation';

    /** The range is over 366 days or the list holds over 500 employees, or the range is reversed. */
    case RangeInvalid = 'range_invalid';

    /** A lock was asked while a count blocks it, or the range is not over; carries the readiness. */
    case NotReady = 'not_ready';

    /** A day in the range is locked under a different reference. */
    case DayLocked = 'day_locked';

    /** An unlock named a reference no day carries. */
    case NotFound = 'not_found';
}
