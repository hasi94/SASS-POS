<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Salaries;

use Flexipos\Payroll\Support\PayrollLimits;
use Flexipos\Payroll\Support\TenantConnection;
use Illuminate\Database\Query\Builder;

/**
 * Reads of the append-only assignment history (T-050 plan Ruling 8, AC-35, AC-36,
 * AC-59, AC-60).
 *
 * **Every read is a plain read** named `*Unlocked` (source rule (j)): a salary
 * write judges only from plain reads made after its locks, and a read has no
 * lock to take. One shared select gives every method the same columns: the
 * assignment, the code of the structure it names (a left join, a soft-deleted
 * structure included) and `superseded`, an `exists` over the same employee and
 * date with a greater revision. **No money column appears in a `where`, an
 * `orderBy` or an aggregate**: every comparison of a figure is made in PHP on
 * exact decimals.
 *
 * Not final: tests subclass it to make a look-up miss.
 */
class SalaryAssignmentRows
{
    public function __construct(private readonly TenantConnection $tenant) {}

    /**
     * The row by id, any employee, any date, in its present state.
     */
    public function byIdUnlocked(string $id): ?object
    {
        return $this->selected()->where('employee_salary_assignments.id', $id)->first();
    }

    /**
     * The employee's row with the greatest date, then the greatest revision (the unique key, one statement).
     */
    public function latestUnlocked(string $employeeId): ?object
    {
        return $this->selected()
            ->where('employee_salary_assignments.employee_id', $employeeId)
            ->orderByDesc('employee_salary_assignments.effective_from')
            ->orderByDesc('employee_salary_assignments.revision')
            ->first();
    }

    /**
     * The row in force on a date: the greatest revision at the greatest date not after it.
     */
    public function inForceUnlocked(string $employeeId, string $date): ?object
    {
        return $this->selected()
            ->where('employee_salary_assignments.employee_id', $employeeId)
            ->where('employee_salary_assignments.effective_from', '<=', $date)
            ->orderByDesc('employee_salary_assignments.effective_from')
            ->orderByDesc('employee_salary_assignments.revision')
            ->first();
    }

    /**
     * One page, newest date first, then newest revision; the window is inclusive at both ends; one statement.
     * The caller asks for `size + 1` through the limit this method adds.
     *
     * @param  array{effective_from: string, revision: int}|null  $cursor
     * @return list<object>
     */
    public function pageUnlocked(string $employeeId, ?string $from, ?string $to, int $size, ?array $cursor): array
    {
        $query = $this->selected()->where('employee_salary_assignments.employee_id', $employeeId);

        if ($from !== null) {
            $query->where('employee_salary_assignments.effective_from', '>=', $from);
        }

        if ($to !== null) {
            $query->where('employee_salary_assignments.effective_from', '<=', $to);
        }

        if ($cursor !== null) {
            $query->where(static function (Builder $nested) use ($cursor): void {
                $nested->where('employee_salary_assignments.effective_from', '<', $cursor['effective_from'])
                    ->orWhere(static function (Builder $tie) use ($cursor): void {
                        $tie->where('employee_salary_assignments.effective_from', $cursor['effective_from'])
                            ->where('employee_salary_assignments.revision', '<', $cursor['revision']);
                    });
            });
        }

        /** @var list<object> $rows */
        $rows = $query
            ->orderByDesc('employee_salary_assignments.effective_from')
            ->orderByDesc('employee_salary_assignments.revision')
            ->limit(min($size, PayrollLimits::PAGE_MAX) + 1)
            ->get()
            ->all();

        return $rows;
    }

    /**
     * The shared select: the row, its structure's code and whether a later revision of the same date exists.
     */
    private function selected(): Builder
    {
        return $this->table()
            ->leftJoin('salary_structures', 'salary_structures.id', '=', 'employee_salary_assignments.salary_structure_id')
            ->select('employee_salary_assignments.*')
            ->addSelect('salary_structures.code as salary_structure_code')
            ->selectRaw('exists (select 1 from employee_salary_assignments n where n.employee_id = employee_salary_assignments.employee_id and n.effective_from = employee_salary_assignments.effective_from and n.revision > employee_salary_assignments.revision) as superseded');
    }

    private function table(): Builder
    {
        return $this->tenant->get()->table('employee_salary_assignments');
    }
}
