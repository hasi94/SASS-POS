<?php

declare(strict_types=1);

namespace Flexipos\Finance\Cash;

use Brick\Math\BigDecimal;
use Flexipos\Contracts\Finance\PostingRefused;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Journal\Amounts;

/**
 * Exact decimal money for the cash slices (T-042 plan Ruling 5).
 *
 * A thin wrapper over the journal's own {@see Amounts}, so the grammar of AC-20
 * and AC-41 has one home: a value is a string that matches it and nothing
 * else. The only thing added is the refusal: `Amounts::parse` throws the
 * posting service's `PostingRefused`, and a cash handler throws the Finance
 * package's {@see FinanceRefused}, so a parse failure is re-raised as
 * `invalid_amount` naming the request field.
 *
 * Comparison is `BigDecimal::compareTo`, output is always {@see self::format()}
 * and a stored value is read through {@see self::stored()}. Nothing here, and
 * nothing in `Cash/`, converts a money value to a binary float (a source scan
 * enforces it).
 */
final class Money
{
    private function __construct() {}

    /**
     * One submitted amount.
     *
     * @throws FinanceRefused invalid_amount
     */
    public static function parse(mixed $value, string $field): BigDecimal
    {
        try {
            return Amounts::parse($value, $field);
        } catch (PostingRefused $refused) {
            throw FinanceRefused::because(FinanceRefusal::InvalidAmount, $refused->getMessage(), $field);
        }
    }

    /**
     * Four decimals, the one spelling every output uses.
     */
    public static function format(BigDecimal $value): string
    {
        return Amounts::format($value);
    }

    /**
     * A stored amount, whatever type the driver handed back, as four decimals.
     */
    public static function stored(mixed $value): string
    {
        return Amounts::fromStored($value);
    }
}
