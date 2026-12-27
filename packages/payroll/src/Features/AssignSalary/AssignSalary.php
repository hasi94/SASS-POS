<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Features\AssignSalary;

/**
 * Assign a salary to an employee from a date (T-048 AC-25). The body is validated by `SalaryAssignmentInput::parse`.
 */
final class AssignSalary
{
    /**
     * @param  array<array-key, mixed>  $fields  `assignment_id`, `employee_id`, `effective_from`, `salary_structure_id`, `basic_salary`, `pay_frequency`, `reason`
     */
    public function __construct(
        public readonly array $fields,
        public readonly ?string $actorId = null,
    ) {}
}
