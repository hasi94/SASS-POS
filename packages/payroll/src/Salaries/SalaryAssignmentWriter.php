<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Salaries;

use Flexipos\Payroll\Support\PayrollWriteFailed;
use Flexipos\Payroll\Support\TenantConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;

/**
 * The only class that writes `employee_salary_assignments` (T-050 plan Ruling 8;
 * T-048 AC-4, AC-35, source rule (a)). The table is append-only: this class has
 * one method, an insert, and **no update and no delete**. Called by
 * `AssignSalary` only. Not final: tests subclass it to force a failure. The one
 * statement sits inside a `try`, and a failure leaves as {@see PayrollWriteFailed}
 * (a duplicate as a unique-key violation with no statement and no bindings).
 */
class SalaryAssignmentWriter
{
    public function __construct(private readonly TenantConnection $tenant) {}

    /**
     * Insert exactly this row.
     *
     * @param  array<string, mixed>  $row
     */
    public function insert(array $row): void
    {
        try {
            $this->table()->insert($row);
        } catch (QueryException $failure) {
            throw PayrollWriteFailed::from($failure, 'employee_salary_assignments', 'insert');
        }
    }

    private function table(): Builder
    {
        return $this->tenant->get()->table('employee_salary_assignments');
    }
}
