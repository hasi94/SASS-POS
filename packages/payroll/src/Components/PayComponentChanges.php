<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Components;

/**
 * A validated update body (T-048 AC-15): only the fields the caller supplied are
 * set, the rest are null (none of the four can be null when supplied).
 */
final readonly class PayComponentChanges
{
    public function __construct(
        public ?string $name,
        public ?ComponentKind $kind,
        public ?CalculationMethod $calculation,
        public ?bool $isTaxable,
    ) {}
}
