<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Salaries;

use Flexipos\Payroll\Support\Money;

/**
 * An assignment as every read and the write's own result return it (T-048 AC-25,
 * AC-36; T-050 plan Ruling 8, R-6 / D-57).
 *
 * The basic salary is a four-decimal string, `salary_structure_id` and
 * `salary_structure_code` are both null when no structure is named, `reason` is
 * null when blank, `effective_from` is a `Y-m-d` string, and **no field depends
 * on the clock**: there is no "in force today" flag, because a row is in force on
 * a date the caller names, not on today's.
 */
final readonly class SalaryAssignmentView
{
    public function __construct(
        public string $assignmentId,
        public string $employeeId,
        public string $effectiveFrom,
        public int $revision,
        public ?string $structureId,
        public ?string $structureCode,
        public string $basicSalary,
        public string $payFrequency,
        public ?string $reason,
        public bool $superseded,
        public string $createdBy,
        public string $createdAt,
    ) {}

    /**
     * From a stored row of the shared select (it carries `salary_structure_code` and `superseded`).
     */
    public static function fromRow(object $row): self
    {
        return new self(
            (string) $row->id,
            (string) $row->employee_id,
            (string) $row->effective_from,
            (int) $row->revision,
            $row->salary_structure_id === null ? null : (string) $row->salary_structure_id,
            $row->salary_structure_code === null ? null : (string) $row->salary_structure_code,
            Money::format(Money::stored($row->basic_salary)),
            (string) $row->pay_frequency,
            $row->reason === null ? null : (string) $row->reason,
            (bool) $row->superseded,
            (string) $row->created_by,
            (string) $row->created_at,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'assignment_id' => $this->assignmentId,
            'employee_id' => $this->employeeId,
            'effective_from' => $this->effectiveFrom,
            'revision' => $this->revision,
            'salary_structure_id' => $this->structureId,
            'salary_structure_code' => $this->structureCode,
            'basic_salary' => $this->basicSalary,
            'pay_frequency' => $this->payFrequency,
            'reason' => $this->reason,
            'superseded' => $this->superseded,
            'created_by' => $this->createdBy,
            'created_at' => $this->createdAt,
        ];
    }
}
