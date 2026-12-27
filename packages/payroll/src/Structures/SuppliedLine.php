<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Structures;

use Brick\Math\BigDecimal;

/**
 * One validated line of a replacement request (T-048 AC-21): its zero-based
 * position in the request, the component, whether it carries an `amount` or a
 * `percent`, and the exact value.
 */
final readonly class SuppliedLine
{
    /**
     * @param  'amount'|'percent'  $mode
     */
    public function __construct(
        public int $position,
        public string $componentId,
        public string $mode,
        public BigDecimal $value,
    ) {}
}
