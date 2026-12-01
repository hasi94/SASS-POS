<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Rules;

use Flexipos\Hr\Leave\Support\HalfDayPeriod;

/**
 * Whether two active requests of one employee share a date, pure (T-044 AC-37,
 * D-12).
 *
 * **Judged on the ranges, not on the counted dates**: a Friday-to-Monday
 * request and a Saturday request overlap even if Saturday counts nothing. Across
 * leave types. The one exception: two **half-day** requests for the same single
 * date with **different** periods may both exist; the same period, or a half day
 * against a full day on that date, is an overlap.
 *
 * A request is a range and a period: the period is null for a full-day request
 * and a {@see HalfDayPeriod} for a half day (whose range is one date).
 */
final class Overlap
{
    public static function collides(string $fromA, string $toA, ?HalfDayPeriod $periodA, string $fromB, string $toB, ?HalfDayPeriod $periodB): bool
    {
        if ($fromA > $toB || $toA < $fromB) {
            return false;
        }

        // The ranges intersect. Two half days on one date in different periods are the only way past that.
        return ! ($periodA !== null && $periodB !== null && $periodA !== $periodB);
    }

    /**
     * Whether a request collides with any of the others.
     *
     * @param  list<array{from: string, to: string, period: ?HalfDayPeriod}>  $others
     */
    public static function collidesWithAny(string $from, string $to, ?HalfDayPeriod $period, array $others): bool
    {
        foreach ($others as $other) {
            if (self::collides($from, $to, $period, $other['from'], $other['to'], $other['period'])) {
                return true;
            }
        }

        return false;
    }

    private function __construct() {}
}
