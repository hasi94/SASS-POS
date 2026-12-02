<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Structures;

/**
 * One row of `ListSalaryStructures` (T-048 AC-24): identity and state only, no
 * line, no amount and no percent.
 */
final readonly class SalaryStructureSummary
{
    public function __construct(
        public string $structureId,
        public string $code,
        public string $name,
        public bool $isActive,
    ) {}

    public static function fromRow(object $row): self
    {
        return new self((string) $row->id, (string) $row->code, (string) $row->name, (bool) $row->is_active);
    }

    /**
     * @return array{structure_id: string, code: string, name: string, is_active: bool}
     */
    public function toArray(): array
    {
        return ['structure_id' => $this->structureId, 'code' => $this->code, 'name' => $this->name, 'is_active' => $this->isActive];
    }
}
