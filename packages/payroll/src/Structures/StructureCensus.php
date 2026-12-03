<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Structures;

use Flexipos\Payroll\Support\TenantConnection;

/**
 * Whether a structure is assigned (T-048 AC-20, AC-22, plan Ruling 6): the count
 * of assignment rows naming it, of any revision, any date and any employee (a
 * superseded row, a future row and a soft-deleted employee's row all count).
 *
 * Counts rows, never values. A plain read taken after the structure row's lock.
 */
class StructureCensus
{
    public function __construct(private readonly TenantConnection $tenant) {}

    public function assignmentsUnlocked(string $structureId): int
    {
        return $this->tenant->get()->table('employee_salary_assignments')->where('salary_structure_id', $structureId)->count();
    }
}
