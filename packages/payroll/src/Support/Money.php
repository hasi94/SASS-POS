<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Support;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Flexipos\Payroll\Exceptions\PayrollRefusal;
use Flexipos\Payroll\Exceptions\PayrollRefused;
use InvalidArgumentException;

/**
 * Money, as exact decimal strings and `BigDecimal` values (T-048 plan Ruling 4,
 * AC-44, AC-60).
 *
 * The grammar: `^(0|[1-9][0-9]{0,13})(\.[0-9]{1,4})?$` on a **string**. A float,
 * an integer, a negative, an exponent, a comma, a leading or trailing space and
 * a non-ASCII digit are each `invalid_amount`; over-precision is refused and
 * never rounded. Nothing here converts money to a binary number, and no
 * statement of this task compares a money column (every comparison is made in
 * PHP on `BigDecimal` values).
 */
final class Money
{
    private const GRAMMAR = '/\A(0|[1-9][0-9]{0,13})(\.[0-9]{1,4})?\z/';

    /**
     * A money value in the grammar, zero included.
     *
     * @throws PayrollRefused invalid_amount
     */
    public static function parse(mixed $value, string $field): BigDecimal
    {
        if (! is_string($value) || preg_match(self::GRAMMAR, $value) !== 1) {
            throw PayrollRefused::because(
                PayrollRefusal::InvalidAmount,
                "The {$field} must be a decimal string with at most 14 integer digits and 4 decimal places.",
                $field,
            );
        }

        return BigDecimal::of($value);
    }

    /**
     * A money value in the grammar that is above zero, in whatever spelling zero comes (`0`, `0.0`, `0.0000`).
     *
     * @throws PayrollRefused invalid_amount, amount_not_positive
     */
    public static function positive(mixed $value, string $field): BigDecimal
    {
        $amount = self::parse($value, $field);

        if ($amount->isZero()) {
            throw PayrollRefused::because(PayrollRefusal::AmountNotPositive, "The {$field} must be above zero.", $field);
        }

        return $amount;
    }

    /**
     * Exactly four decimals, as every money value is returned and stored.
     */
    public static function format(BigDecimal $amount): string
    {
        return (string) $amount->toScale(4, RoundingMode::Unnecessary);
    }

    /**
     * What a driver hands back for a stored money column, as a value.
     *
     * A real engine returns the exact decimal string. The SQLite stand-in keeps
     * DECIMAL as a binary number, so it hands back an integer or a float: a float
     * is formatted to four places, exact to about fifteen significant digits
     * (Ruling 4, `PayrollWidthsTest` shows the limit).
     */
    public static function stored(mixed $value): BigDecimal
    {
        if (is_string($value)) {
            return BigDecimal::of($value);
        }

        if (is_int($value)) {
            return BigDecimal::of($value);
        }

        if (is_float($value)) {
            return BigDecimal::of(sprintf('%.4F', $value));
        }

        throw new InvalidArgumentException('A stored money value is a string, an integer or a number the stand-in returns.');
    }

    private function __construct() {}
}
