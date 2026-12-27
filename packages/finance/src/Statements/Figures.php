<?php

declare(strict_types=1);

namespace Flexipos\Finance\Statements;

use Brick\Math\BigDecimal;
use Flexipos\Finance\Journal\Amounts;

/**
 * Exact decimal arithmetic for the statements (T-049 plan Ruling 3).
 *
 * **The database sums; PHP does everything after that exactly.** A stored sum
 * is read through {@see Amounts::fromStored()}, every step after it (net,
 * natural sign, opening plus movement, subtotal, total, difference, change) is
 * `BigDecimal` arithmetic, and every output is {@see Amounts::format()}: four
 * places, `RoundingMode::Unnecessary`, so a value that would need adjusting
 * throws instead of being rounded. Nothing is divided and nothing passes
 * through a binary float. `BigDecimal` has no signed zero, so a negative zero
 * cannot be produced.
 */
final class Figures
{
    private function __construct() {}

    public static function zero(): BigDecimal
    {
        return BigDecimal::zero();
    }

    /**
     * A sum the database returned: a string, an integer or (the stand-in) a double.
     */
    public static function stored(mixed $value): BigDecimal
    {
        return BigDecimal::of(Amounts::fromStored($value));
    }

    /**
     * A four-decimal string this package produced earlier.
     */
    public static function of(string $value): BigDecimal
    {
        return BigDecimal::of($value);
    }

    /**
     * The one output format: four decimals, a leading minus for a negative, `0.0000` for zero.
     */
    public static function text(BigDecimal $value): string
    {
        return Amounts::format($value);
    }

    /**
     * @param  list<BigDecimal>  $values
     */
    public static function sum(array $values): BigDecimal
    {
        $total = BigDecimal::zero();

        foreach ($values as $value) {
            $total = $total->plus($value);
        }

        return $total;
    }

    /**
     * Column by column: the sum of two equally wide rows of figures.
     *
     * @param  list<BigDecimal>  $left
     * @param  list<BigDecimal>  $right
     * @return list<BigDecimal>
     */
    public static function add(array $left, array $right): array
    {
        $sum = [];

        foreach ($left as $index => $figure) {
            $sum[] = $figure->plus($right[$index] ?? BigDecimal::zero());
        }

        return $sum;
    }

    /**
     * @return list<BigDecimal>
     */
    public static function zeros(int $width): array
    {
        return array_fill(0, $width, BigDecimal::zero());
    }

    /**
     * @param  list<BigDecimal>  $figures
     */
    public static function allZero(array $figures): bool
    {
        foreach ($figures as $figure) {
            if (! $figure->isZero()) {
                return false;
            }
        }

        return true;
    }

    /**
     * A net placed in a trial balance's two columns: a positive net is a
     * debit, a negative one a credit (negated), zero is both `0.0000`. Never a
     * negative figure in either column (AC-12, AC-18).
     *
     * @return array{0: BigDecimal, 1: BigDecimal} debit column, credit column
     */
    public static function columns(BigDecimal $net): array
    {
        if ($net->isPositive()) {
            return [$net, BigDecimal::zero()];
        }

        if ($net->isNegative()) {
            return [BigDecimal::zero(), $net->negated()];
        }

        return [BigDecimal::zero(), BigDecimal::zero()];
    }
}
