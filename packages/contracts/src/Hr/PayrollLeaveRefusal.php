<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Hr;

/**
 * Why {@see PayrollLeave} refused a call (T-044 plan Ruling 11, AC-62).
 *
 * A closed set, each a stable snake_case identifier a payroll caller may
 * switch on.
 */
enum PayrollLeaveRefusal: string
{
    /** An id or a date is malformed, or the employee list is empty. */
    case Validation = 'validation';

    /** The range is over 366 days or the list holds over 500 employees, or the range is reversed. */
    case RangeInvalid = 'range_invalid';
}
