<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Support;

/**
 * Why an attendance day needs a person to look at it (T-041 AC-60): only a
 * missed clock-out today.
 */
enum ReviewReason: string
{
    case MissedClockOut = 'missed_clock_out';
}
