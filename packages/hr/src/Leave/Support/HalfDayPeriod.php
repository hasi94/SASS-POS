<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Support;

/**
 * Which half of a day a half-day request takes (T-044 AC-30, AC-36, AC-37).
 *
 * Stored as `leave_requests.half_day_period`; null for a full-day request.
 */
enum HalfDayPeriod: string
{
    case Morning = 'morning';

    case Afternoon = 'afternoon';
}
