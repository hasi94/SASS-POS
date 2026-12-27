<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Salaries;

/**
 * What `AssignSalary` returns: the assignment as stored and whether the call was
 * a replay of an earlier one (T-050 plan Ruling 5; the `PayComponentResult` shape).
 */
final readonly class SalaryAssignmentResult
{
    public function __construct(
        public SalaryAssignmentView $view,
        public bool $replayed,
    ) {}
}
