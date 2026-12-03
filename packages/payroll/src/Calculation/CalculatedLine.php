<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Calculation;

use Flexipos\Payroll\Components\CalculationMethod;
use Flexipos\Payroll\Components\ComponentKind;

/**
 * One line of a calculation's result (T-048 AC-52). Every money field is a
 * four-decimal string whatever the rounding places are.
 */
final readonly class CalculatedLine
{
    public function __construct(
        public string $componentId,
        public string $code,
        public string $name,
        public ComponentKind $kind,
        public CalculationMethod $calculation,
        public bool $isTaxable,
        public LineSource $source,
        public ?string $percent,
        public ?string $baseAmount,
        public string $amount,
    ) {}

    /**
     * @return array{component_id: string, code: string, name: string, kind: string, calculation: string, is_taxable: bool, source: string, percent: ?string, base_amount: ?string, amount: string}
     */
    public function toArray(): array
    {
        return [
            'component_id' => $this->componentId,
            'code' => $this->code,
            'name' => $this->name,
            'kind' => $this->kind->value,
            'calculation' => $this->calculation->value,
            'is_taxable' => $this->isTaxable,
            'source' => $this->source->value,
            'percent' => $this->percent,
            'base_amount' => $this->baseAmount,
            'amount' => $this->amount,
        ];
    }
}
