<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Rules;

use LogicException;

/**
 * Leave quantities as exact integers and four-decimal strings (T-045 plan
 * Ruling 3, AC-38, AC-39; T-044 D-50).
 *
 * No float is ever added or compared. The core counts **half days** and the
 * stored and published form is a string with exactly four decimals
 * (`"1.5000"`); the integer between them is **ten-thousandths** of a day, so a
 * sum of stored quantities is exact. A stored value arrives as the engine's
 * string, or on the SQLite stand-in as an integer or a float, which is exact
 * for any multiple of 0.0001 at this scale; anything else is a
 * `LogicException` (a stored quantity that is not a plain number is a defect,
 * not a case to guess at).
 */
final class LeaveQuantity
{
    /** Ten-thousandths in one day: four decimals. */
    private const UNITS_PER_DAY = 10000;

    /** Ten-thousandths in one half day. */
    private const UNITS_PER_HALF = 5000;

    private const SCALE = 4;

    /**
     * @throws LogicException a negative count
     */
    public static function ofHalves(int $halves): string
    {
        if ($halves < 0) {
            throw new LogicException('A leave quantity is not negative.');
        }

        return self::ofUnits($halves * self::UNITS_PER_HALF);
    }

    /**
     * @throws LogicException a negative count
     */
    public static function ofUnits(int $units): string
    {
        if ($units < 0) {
            throw new LogicException('A leave quantity is not negative.');
        }

        return intdiv($units, self::UNITS_PER_DAY).'.'.str_pad((string) ($units % self::UNITS_PER_DAY), self::SCALE, '0', STR_PAD_LEFT);
    }

    /**
     * A stored quantity in ten-thousandths of a day.
     *
     * @throws LogicException anything but a non-negative number with at most four decimals
     */
    public static function unitsOf(mixed $stored): int
    {
        if (is_int($stored)) {
            $text = (string) $stored;
        } elseif (is_float($stored) && is_finite($stored)) {
            $text = number_format($stored, self::SCALE, '.', '');

            // A float with more than four decimals would be rounded here and read back as another number.
            if ((float) $text !== $stored) {
                throw new LogicException('A stored leave quantity has more than four decimals.');
            }
        } elseif (is_string($stored)) {
            $text = $stored;
        } else {
            throw new LogicException('A stored leave quantity is not a number.');
        }

        if (preg_match('/\A(\d+)(?:\.(\d{1,4}))?\z/', $text, $parts) !== 1) {
            throw new LogicException('A stored leave quantity is not a plain non-negative number with at most four decimals.');
        }

        return (int) $parts[1] * self::UNITS_PER_DAY + (int) str_pad($parts[2] ?? '', self::SCALE, '0');
    }
}
