<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Components;

use Flexipos\Payroll\Support\TenantConnection;

/**
 * Where a component is in use (T-048 AC-15, AC-17, plan Ruling 5): the lines of
 * live structures that name it and every override row of any date that names it.
 *
 * Counts rows, never values (a cleared override row counts as a row). Plain
 * reads, taken after the component row's lock: the lock keeps a concurrent
 * replacement from adding a line unseen. The `component_id` indexes of the two
 * tables serve both counts.
 */
class ComponentCensus
{
    public function __construct(private readonly TenantConnection $tenant) {}

    /**
     * @return array{lines: int, overrides: int}
     */
    public function countsUnlocked(string $componentId): array
    {
        $connection = $this->tenant->get();

        $lines = $connection->table('salary_structure_components')
            ->join('salary_structures', 'salary_structures.id', '=', 'salary_structure_components.structure_id')
            ->whereNull('salary_structures.deleted_at')
            ->where('salary_structure_components.component_id', $componentId)
            ->count();

        $overrides = $connection->table('employee_salary_components')->where('component_id', $componentId)->count();

        return ['lines' => $lines, 'overrides' => $overrides];
    }
}
