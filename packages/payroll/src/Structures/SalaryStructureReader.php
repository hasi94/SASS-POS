<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Structures;

/**
 * Builds a {@see SalaryStructureView}: two plain statements, the structure with
 * the count of assignments naming it, then its lines joined to their components
 * (T-048 AC-24, AC-77, plan Ruling 6). Takes no lock and opens no transaction;
 * the write slices call it after their own write, inside their own transaction,
 * to return the structure as it now stands.
 */
class SalaryStructureReader
{
    public function __construct(
        private readonly SalaryStructureRows $structures,
        private readonly StructureLineRows $lines,
    ) {}

    /**
     * The structure, soft-deleted included (with its mark), or null when no such id exists.
     */
    public function view(string $id): ?SalaryStructureView
    {
        $row = $this->structures->byIdWithAssignmentCountUnlocked($id);

        if ($row === null) {
            return null;
        }

        return SalaryStructureView::fromRow(
            $row,
            array_map(StructureLineView::fromRow(...), $this->lines->withComponentsUnlocked($id)),
            (int) $row->assignment_count,
        );
    }
}
