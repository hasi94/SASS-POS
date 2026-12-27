<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Hr;

use InvalidArgumentException;

/**
 * The totals of one employee's approved leave over a range (T-044 plan Ruling
 * 11, AC-60).
 *
 * `paidQuantity` and `unpaidQuantity` are four-decimal strings (the stored
 * scale), split by the leave type's paid flag; `leaveDates` is the number of
 * distinct dates that carry leave of either kind, so a morning and an afternoon
 * request on one date count once.
 */
final readonly class LeaveTotals
{
    public function __construct(
        public string $paidQuantity,
        public string $unpaidQuantity,
        public int $leaveDates,
    ) {
        foreach (['paidQuantity' => $paidQuantity, 'unpaidQuantity' => $unpaidQuantity] as $name => $quantity) {
            if (preg_match('/\A\d+\.\d{4}\z/', $quantity) !== 1) {
                throw new InvalidArgumentException("[{$name}] must be a decimal string with four decimals.");
            }
        }

        if ($leaveDates < 0) {
            throw new InvalidArgumentException('[leaveDates] must not be negative.');
        }
    }

    /** The totals of nothing: zero of each quantity, no date. */
    public static function none(): self
    {
        return new self('0.0000', '0.0000', 0);
    }
}
