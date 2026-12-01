<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Support;

use Flexipos\Hr\Attendance\Rules\WallClock;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Support\Input;

/**
 * The date window of a list or a range call (T-041 AC-26, AC-42, AC-61, AC-75,
 * D-32).
 *
 * A date is a real `Y-m-d` (`validation` otherwise). A window whose end is
 * before its start is `date_order`; one longer than {@see AttendanceLimits::RANGE_DAYS_MAX}
 * days, **both ends counted**, is `range_invalid`: 366 days are accepted and 367
 * refused, so a whole leap year fits. A window with only one end has no length
 * to measure and is accepted.
 */
final class DateWindow
{
    /**
     * @param  array<array-key, mixed>  $filters
     * @return array{from?: string, to?: string}
     *
     * @throws HrRefused validation, date_order, range_invalid
     */
    public static function of(array $filters, string $fromKey = 'from', string $toKey = 'to'): array
    {
        $window = [];

        if (array_key_exists($fromKey, $filters)) {
            $window['from'] = Input::date($filters[$fromKey], $fromKey);
        }

        if (array_key_exists($toKey, $filters)) {
            $window['to'] = Input::date($filters[$toKey], $toKey);
        }

        if (isset($window['from'], $window['to'])) {
            self::assertRange($window['from'], $window['to'], $toKey);
        }

        return $window;
    }

    /**
     * @throws HrRefused date_order, range_invalid
     */
    public static function assertRange(string $from, string $to, string $field = 'to'): void
    {
        $span = WallClock::daysBetween($from, $to);

        if ($span < 0) {
            throw HrRefused::because(HrRefusal::DateOrder, "The {$field} must be on or after the start of the range.", $field);
        }

        // Both ends count, so a span of N days apart is N plus one days long.
        if ($span + 1 > AttendanceLimits::RANGE_DAYS_MAX) {
            throw HrRefused::because(
                HrRefusal::RangeInvalid,
                'The range must not be longer than '.AttendanceLimits::RANGE_DAYS_MAX.' days.',
                $field,
            );
        }
    }
}
