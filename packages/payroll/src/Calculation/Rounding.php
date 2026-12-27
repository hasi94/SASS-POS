<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Calculation;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * The one rounding step, R (T-048 AC-46, D-8): round an exact value to `p`
 * decimal places, half up with ties away from zero, at both signs.
 *
 * A tie is a value exactly half way between two representable results, which a
 * binary number cannot hold (`1.005` is stored just below), so this takes and
 * returns exact decimals and no float ever reaches it.
 */
final class Rounding
{
    public static function apply(BigDecimal $exact, int $places): BigDecimal
    {
        return $exact->toScale($places, RoundingMode::HalfUp);
    }

    private function __construct() {}
}
