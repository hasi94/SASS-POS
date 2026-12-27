<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Rules;

use Flexipos\Hr\Attendance\Rules\WallClock;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Leave\Support\LeaveLimits;
use Flexipos\Hr\Support\Input;

/**
 * The shape of the year a grant or an adjustment names, pure (T-044 AC-22,
 * AC-24).
 *
 * A year is a whole number from {@see LeaveLimits::YEAR_MIN} to the current UTC
 * year plus {@see LeaveLimits::YEARS_AHEAD}: the clock is the injected one, so
 * moving it across 1 January moves the bound.
 */
final class EntryRules
{
    /**
     * The UTC year of an instant in milliseconds: what the year bound of a grant and an adjustment is measured from.
     */
    public static function utcYear(int $nowMs): int
    {
        return (int) substr(WallClock::dateOf($nowMs), 0, 4);
    }

    /**
     * @param  int  $currentUtcYear  the UTC year of the injected clock
     *
     * @throws HrRefused validation naming `period_year`
     */
    public static function year(mixed $value, int $currentUtcYear): int
    {
        return Input::integer($value, LeaveLimits::YEAR_MIN, $currentUtcYear + LeaveLimits::YEARS_AHEAD, 'period_year');
    }

    private function __construct() {}
}
