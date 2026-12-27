<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Structures;

/**
 * A salary structure as every read and write returns it (T-048 AC-18, AC-24,
 * AC-60): its own columns, the count of assignments naming it, and its lines
 * ordered earnings first then deductions, each by component code in byte order.
 */
final readonly class SalaryStructureView
{
    /**
     * @param  list<StructureLineView>  $lines
     */
    public function __construct(
        public string $structureId,
        public string $code,
        public string $name,
        public ?string $description,
        public ?string $clonedFromId,
        public bool $isActive,
        public int $assignmentCount,
        public string $createdBy,
        public string $createdAt,
        public string $updatedAt,
        public ?string $deletedAt,
        public array $lines,
    ) {}

    /**
     * @param  list<StructureLineView>  $lines  in any order; sorted here
     */
    public static function fromRow(object $row, array $lines, int $assignmentCount): self
    {
        usort($lines, static function (StructureLineView $a, StructureLineView $b): int {
            $kind = ($a->kind === 'earning' ? 0 : 1) <=> ($b->kind === 'earning' ? 0 : 1);

            return $kind !== 0 ? $kind : strcmp($a->code, $b->code);
        });

        return new self(
            (string) $row->id,
            (string) $row->code,
            (string) $row->name,
            $row->description === null ? null : (string) $row->description,
            $row->cloned_from_id === null ? null : (string) $row->cloned_from_id,
            (bool) $row->is_active,
            $assignmentCount,
            (string) $row->created_by,
            (string) $row->created_at,
            (string) $row->updated_at,
            $row->deleted_at === null ? null : (string) $row->deleted_at,
            $lines,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'structure_id' => $this->structureId,
            'code' => $this->code,
            'name' => $this->name,
            'description' => $this->description,
            'cloned_from_id' => $this->clonedFromId,
            'is_active' => $this->isActive,
            'assignment_count' => $this->assignmentCount,
            'created_by' => $this->createdBy,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
            'deleted_at' => $this->deletedAt,
            'lines' => array_map(static fn (StructureLineView $line): array => $line->toArray(), $this->lines),
        ];
    }
}
