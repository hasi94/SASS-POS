<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Support;

/**
 * What a day deducts when no break was punched (T-041 AC-46, D-16): the one
 * place the two values of the `hr.attendance.break_policy` setting are named.
 */
enum BreakPolicy: string
{
    /** Only recorded break intervals are deducted. The default. */
    case RecordedOnly = 'recorded_only';

    /** A day with a shift, a scheduled break and no recorded break deducts the scheduled break once. */
    case DeductScheduledWhenNone = 'deduct_scheduled_when_none';
}
