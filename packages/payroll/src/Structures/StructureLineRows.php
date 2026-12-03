<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Structures;

use Flexipos\Payroll\Support\TenantConnection;
use Illuminate\Database\Query\Builder;

/**
 * Reads of `salary_structure_components` (T-048 plan Ruling 6, step D1). Plain
 * reads only: the structure row is the lock that matters, and a line is never
 * read to be locked.
 */
class StructureLineRows
{
    public function __construct(private readonly TenantConnection $tenant) {}

    /**
     * The stored lines of one structure (id, component id, amount, percent), by component id.
     *
     * @return list<object>
     */
    public function ofStructureUnlocked(string $structureId): array
    {
        /** @var list<object> $rows */
        $rows = $this->table()->where('structure_id', $structureId)->orderBy('component_id')->get()->all();

        return $rows;
    }

    /**
     * The lines of one structure joined to their components, one statement (`GetSalaryStructure`).
     *
     * @return list<object>
     */
    public function withComponentsUnlocked(string $structureId): array
    {
        /** @var list<object> $rows */
        $rows = $this->table()
            ->join('pay_components', 'pay_components.id', '=', 'salary_structure_components.component_id')
            ->where('salary_structure_components.structure_id', $structureId)
            ->select([
                'salary_structure_components.component_id', 'salary_structure_components.amount', 'salary_structure_components.percent',
                'pay_components.code', 'pay_components.name', 'pay_components.kind', 'pay_components.calculation',
                'pay_components.is_taxable', 'pay_components.is_active',
            ])
            ->get()
            ->all();

        return $rows;
    }

    private function table(): Builder
    {
        return $this->tenant->get()->table('salary_structure_components');
    }
}
