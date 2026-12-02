<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Calculation;

use Flexipos\Payroll\Components\CalculationMethod;
use Flexipos\Payroll\Components\ComponentKind;

/**
 * One component's resolved value, as the pure core receives it (T-048 AC-44).
 *
 * Exactly one of `amount` (a fixed component) and `percent` (a percentage
 * component) is set; `SalaryCalculator` refuses anything else as a programming
 * error. Values are exact decimal strings.
 */
final readonly class CalculationLine
{
    public function __construct(
        public string $componentId,
        public string $code,
        public string $name,
        public ComponentKind $kind,
        public CalculationMethod $calculation,
        public bool $isTaxable,
        public LineSource $source,
        public ?string $amount,
        public ?string $percent,
    ) {}
}
