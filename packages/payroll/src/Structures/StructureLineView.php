<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Structures;

use Flexipos\Payroll\Support\Money;
use Flexipos\Payroll\Support\Percent;

/**
 * One line of a structure as `GetSalaryStructure` returns it (T-048 AC-24,
 * AC-60): the component's identity and the value as a four-decimal string, a
 * fixed component showing `percent` null and a percentage component `amount` null.
 */
final readonly class StructureLineView
{
    public function __construct(
        public string $componentId,
        public string $code,
        public string $name,
        public string $kind,
        public string $calculation,
        public bool $isTaxable,
        public bool $isActive,
        public ?string $amount,
        public ?string $percent,
    ) {}

    /**
     * A row of the lines-with-components read.
     */
    public static function fromRow(object $row): self
    {
        return new self(
            (string) $row->component_id,
            (string) $row->code,
            (string) $row->name,
            (string) $row->kind,
            (string) $row->calculation,
            (bool) $row->is_taxable,
            (bool) $row->is_active,
            $row->amount === null ? null : Money::format(Money::stored($row->amount)),
            $row->percent === null ? null : Percent::format(Money::stored($row->percent)),
        );
    }

    /**
     * @return array{component_id: string, code: string, name: string, kind: string, calculation: string, is_taxable: bool, is_active: bool, amount: ?string, percent: ?string}
     */
    public function toArray(): array
    {
        return [
            'component_id' => $this->componentId,
            'code' => $this->code,
            'name' => $this->name,
            'kind' => $this->kind,
            'calculation' => $this->calculation,
            'is_taxable' => $this->isTaxable,
            'is_active' => $this->isActive,
            'amount' => $this->amount,
            'percent' => $this->percent,
        ];
    }
}
