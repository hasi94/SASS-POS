<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Rules;

use Flexipos\Hr\Attendance\Rules\WallClock;
use Flexipos\Hr\Leave\Support\CountsAs;
use Flexipos\Hr\Leave\Support\LeaveDays;
use Flexipos\Hr\Leave\Support\LeaveLimits;
use LogicException;

/**
 * Which dates of a request count, and for how much, pure (T-044 AC-34 to
 * AC-36, Ruling 9, D-10).
 *
 * - `calendar_day`: every date from the first to the last counts one.
 * - `working_day`: a date counts one exactly when the caller says the employee
 *   has a shift in force on it (the roster's single resolution, asked through
 *   the attendance door), and nothing otherwise.
 * - A half day is one date at half a day, when that date counts.
 *
 * Holidays are not excluded under either (FP-507). A date that counts nothing
 * is absent from the result; an empty result is the caller's `validation` on
 * `from_date`, never an error here.
 */
final class DayCount
{
    /**
     * The dates a request covers, first to last, both counted: what a
     * `working_day` request asks the roster about.
     *
     * @return list<string>
     *
     * @throws LogicException the span is beyond the protective bound (a handler refuses it first)
     */
    public static function datesOf(string $from, string $to): array
    {
        $span = WallClock::daysBetween($from, $to) + 1;

        if ($span < 1 || $span > LeaveLimits::REQUEST_SPAN_MAX) {
            throw new LogicException('A leave range must be 1 to '.LeaveLimits::REQUEST_SPAN_MAX.' days before it is counted.');
        }

        $dates = [];

        for ($offset = 0; $offset < $span; $offset++) {
            $dates[] = WallClock::addDays($from, $offset);
        }

        return $dates;
    }

    /**
     * @param  list<string>  $rosteredDates  the dates the employee has a shift in force on (used by `working_day` only)
     * @return list<CountedDay> in date order
     */
    public static function count(CountsAs $countsAs, string $from, string $to, bool $isHalfDay, array $rosteredDates): array
    {
        $rostered = array_fill_keys($rosteredDates, true);
        $quantity = LeaveDays::ofHalves($isHalfDay ? 1 : LeaveLimits::HALVES_PER_DAY);
        $counted = [];

        foreach (self::datesOf($from, $to) as $date) {
            if ($countsAs === CountsAs::WorkingDay && ! isset($rostered[$date])) {
                continue;
            }

            $counted[] = new CountedDay($date, $quantity);
        }

        return $counted;
    }

    /**
     * The sum of the counted dates: the request's `days`.
     *
     * @param  list<CountedDay>  $counted
     */
    public static function total(array $counted): LeaveDays
    {
        $total = LeaveDays::zero();

        foreach ($counted as $day) {
            $total = $total->plus($day->quantity);
        }

        return $total;
    }

    private function __construct() {}
}
