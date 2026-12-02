<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Components;

/**
 * A pay component as every read and write returns it (T-048 AC-10, AC-24).
 *
 * Carries no salary figure: a component is a definition, and its value lives on
 * a structure line or an override.
 */
final readonly class PayComponentView
{
    public function __construct(
        public string $componentId,
        public string $code,
        public string $name,
        public string $kind,
        public string $calculation,
        public bool $isTaxable,
        public bool $isActive,
        public string $createdBy,
        public string $createdAt,
        public string $updatedAt,
        public ?string $deletedAt,
    ) {}

    public static function fromRow(object $row): self
    {
        return new self(
            (string) $row->id,
            (string) $row->code,
            (string) $row->name,
            (string) $row->kind,
            (string) $row->calculation,
            (bool) $row->is_taxable,
            (bool) $row->is_active,
            (string) $row->created_by,
            (string) $row->created_at,
            (string) $row->updated_at,
            $row->deleted_at === null ? null : (string) $row->deleted_at,
        );
    }

    /**
     * @return array{component_id: string, code: string, name: string, kind: string, calculation: string, is_taxable: bool, is_active: bool, created_by: string, created_at: string, updated_at: string, deleted_at: ?string}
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
            'created_by' => $this->createdBy,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
            'deleted_at' => $this->deletedAt,
        ];
    }
}
