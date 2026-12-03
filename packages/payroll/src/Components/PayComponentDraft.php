<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Components;

/**
 * A validated create body (T-048 AC-10 to AC-13): every field in its stored form.
 */
final readonly class PayComponentDraft
{
    public function __construct(
        public string $componentId,
        public string $code,
        public string $name,
        public ComponentKind $kind,
        public CalculationMethod $calculation,
        public bool $isTaxable,
    ) {}
}
