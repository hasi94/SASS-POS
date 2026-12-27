<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Salaries;

/**
 * The audit `after` of an override (T-050 plan Ruling 10, AC-66 to AC-68):
 * exactly the identifying fields and the mode. **No parameter is a figure or a
 * reason** (source rule (h)): the amount, the percentage and the reason never
 * reach an audit row.
 */
final class SalaryOverrideAudit
{
    /**
     * @return array{override_id: string, employee_id: string, component_id: string, effective_from: string, revision: int, mode: string}
     */
    public static function set(string $overrideId, string $employeeId, string $componentId, string $effectiveFrom, int $revision, string $mode): array
    {
        return [
            'override_id' => $overrideId,
            'employee_id' => $employeeId,
            'component_id' => $componentId,
            'effective_from' => $effectiveFrom,
            'revision' => $revision,
            'mode' => $mode,
        ];
    }

    private function __construct() {}
}
