<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Support;

/**
 * Whose clock a punch's instant came from (T-041 D-7, AC-33): the server's, a
 * terminal's (offline sync) or a correction's (an approved add).
 */
enum TimeSource: string
{
    case Server = 'server';
    case Device = 'device';
    case Correction = 'correction';
}
