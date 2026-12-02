<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Support;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Flexipos\Payroll\Exceptions\PayrollRefusal;
use Flexipos\Payroll\Exceptions\PayrollRefused;

/**
 * Percentages, as exact decimal strings and `BigDecimal` values (T-048 plan
 * Ruling 4, AC-21, AC-38).
 *
 * The grammar: `^(0|[1-9][0-9]{0,2})(\.[0-9]{1,4})?$` on a **string**, else
 * `invalid_percent`; above 100 is `percent_out_of_range`. Two variants differ
 * only in zero: a structure line must be above 0 ({@see self::line()}), an
 * override may be 0 (a waiver, {@see self::parse()}).
 */
final class Percent
{
    private const GRAMMAR = '/\A(0|[1-9][0-9]{0,2})(\.[0-9]{1,4})?\z/';

    /**
     * A percentage from 0 to 100 inclusive.
     *
     * @throws PayrollRefused invalid_percent, percent_out_of_range
     */
    public static function parse(mixed $value, string $field): BigDecimal
    {
        if (! is_string($value) || preg_match(self::GRAMMAR, $value) !== 1) {
            throw PayrollRefused::because(
                PayrollRefusal::InvalidPercent,
                "The {$field} must be a decimal string with at most 3 integer digits and 4 decimal places.",
                $field,
            );
        }

        $percent = BigDecimal::of($value);

        if ($percent->isGreaterThan(100)) {
            throw PayrollRefused::because(PayrollRefusal::PercentOutOfRange, "The {$field} must not be above 100.", $field);
        }

        return $percent;
    }

    /**
     * A structure line's percentage: above 0 and at most 100.
     *
     * @throws PayrollRefused invalid_percent, percent_out_of_range
     */
    public static function line(mixed $value, string $field): BigDecimal
    {
        $percent = self::parse($value, $field);

        if ($percent->isZero()) {
            throw PayrollRefused::because(PayrollRefusal::PercentOutOfRange, "The {$field} must be above 0.", $field);
        }

        return $percent;
    }

    /**
     * Exactly four decimals, as every percentage is returned and stored.
     */
    public static function format(BigDecimal $percent): string
    {
        return (string) $percent->toScale(4, RoundingMode::Unnecessary);
    }

    private function __construct() {}
}
