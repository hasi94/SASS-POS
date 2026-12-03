<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Salaries;

use Brick\Math\BigDecimal;

/**
 * A salary override request that passed every pure check (T-050 plan Ruling 7
 * step 2). `value` is the amount or the percentage by `mode`, and null for a
 * clear.
 */
final readonly class SalaryOverrideDraft
{
    public function __construct(
        public string $overrideId,
        public string $employeeId,
        public string $componentId,
        public string $effectiveFrom,
        public OverrideMode $mode,
        public ?BigDecimal $value,
        public ?string $reason,
    ) {}
}
