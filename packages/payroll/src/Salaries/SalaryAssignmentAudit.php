<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Salaries;

/**
 * The audit `after` of an assignment (T-050 plan Ruling 10, AC-66 to AC-68):
 * exactly the identifying fields. **No parameter is a figure or a reason**
 * (source rule (h)): the basic salary and the reason never reach an audit row.
 */
final class SalaryAssignmentAudit
{
    /**
     * @return array{assignment_id: string, employee_id: string, effective_from: string, revision: int, salary_structure_id: ?string, pay_frequency: string}
     */
    public static function assigned(string $assignmentId, string $employeeId, string $effectiveFrom, int $revision, ?string $structureId, string $payFrequency): array
    {
        return [
            'assignment_id' => $assignmentId,
            'employee_id' => $employeeId,
            'effective_from' => $effectiveFrom,
            'revision' => $revision,
            'salary_structure_id' => $structureId,
            'pay_frequency' => $payFrequency,
        ];
    }

    private function __construct() {}
}
