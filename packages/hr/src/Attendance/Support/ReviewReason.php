<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Support;

/**
 * Why an attendance day needs a person to look at it (T-041 AC-60; T-045
 * AC-17, AC-19, D-5): a missed clock-out, or work on a day of whole-day
 * approved leave. When both apply the missed clock-out is the reason shown.
 */
enum ReviewReason: string
{
    case MissedClockOut = 'missed_clock_out';
    case WorkedOnLeave = 'worked_on_leave';
}
