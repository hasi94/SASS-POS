<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Salaries;

use Flexipos\Payroll\Support\PayrollLimits;
use Flexipos\Payroll\Support\TenantConnection;
use Illuminate\Database\Query\Builder;

/**
 * Reads of the append-only override history (T-050 plan Ruling 8, AC-35, AC-43,
 * AC-59, AC-60).
 *
 * The same rules as {@see SalaryAssignmentRows}: every read is a plain read
 * named `*Unlocked`, no money column appears in a `where`, an `orderBy` or an
 * aggregate, and the mode of a row (amount, percent or clear) is derived in PHP
 * from which value column is null. The shared select joins the component for its
 * code and flags `superseded`: a greater revision at the same date for the same
 * employee and component.
 *
 * Not final: tests subclass it to make a look-up miss.
 */
class SalaryOverrideRows
{
    public function __construct(private readonly TenantConnection $tenant) {}

    public function byIdUnlocked(string $id): ?object
    {
        return $this->selected()->where('employee_salary_components.id', $id)->first();
    }

    /**
     * The key's row with the greatest date, then the greatest revision (the unique key, one statement).
     */
    public function latestOfKeyUnlocked(string $employeeId, string $componentId): ?object
    {
        return $this->selected()
            ->where('employee_salary_components.employee_id', $employeeId)
            ->where('employee_salary_components.component_id', $componentId)
            ->orderByDesc('employee_salary_components.effective_from')
            ->orderByDesc('employee_salary_components.revision')
            ->first();
    }

    /**
     * Every override in force on a date, one row per component, joined to its component: the greatest revision
     * at the greatest date not after it. Cleared rows are returned: the caller needs them to restore the
     * structure's value. One statement, whatever the history.
     *
     * @return list<object>
     */
    public function inForceWithComponentsUnlocked(string $employeeId, string $date): array
    {
        /** @var list<object> $rows */
        $rows = $this->table()
            ->join('pay_components', 'pay_components.id', '=', 'employee_salary_components.component_id')
            ->where('employee_salary_components.employee_id', $employeeId)
            ->where('employee_salary_components.effective_from', '<=', $date)
            ->whereRaw('not exists (select 1 from employee_salary_components n where n.employee_id = employee_salary_components.employee_id and n.component_id = employee_salary_components.component_id and n.effective_from <= ? and (n.effective_from > employee_salary_components.effective_from or (n.effective_from = employee_salary_components.effective_from and n.revision > employee_salary_components.revision)))', [$date])
            ->select([
                'employee_salary_components.id', 'employee_salary_components.component_id', 'employee_salary_components.effective_from',
                'employee_salary_components.revision', 'employee_salary_components.amount', 'employee_salary_components.percent',
                'pay_components.code', 'pay_components.name', 'pay_components.kind', 'pay_components.calculation',
                'pay_components.is_taxable', 'pay_components.is_active',
            ])
            ->get()
            ->all();

        return $rows;
    }

    /**
     * One page ordered by component code, then newest date, then newest revision; the window is inclusive at both
     * ends; one statement. The limit is one more than the page size, so the caller can tell whether another
     * page follows.
     *
     * @param  array{code: string, effective_from: string, revision: int}|null  $cursor
     * @return list<object>
     */
    public function pageUnlocked(string $employeeId, ?string $componentId, ?string $from, ?string $to, int $size, ?array $cursor): array
    {
        $query = $this->selected()->where('employee_salary_components.employee_id', $employeeId);

        if ($componentId !== null) {
            $query->where('employee_salary_components.component_id', $componentId);
        }

        if ($from !== null) {
            $query->where('employee_salary_components.effective_from', '>=', $from);
        }

        if ($to !== null) {
            $query->where('employee_salary_components.effective_from', '<=', $to);
        }

        if ($cursor !== null) {
            $query->where(static function (Builder $nested) use ($cursor): void {
                $nested->where('pay_components.code', '>', $cursor['code'])
                    ->orWhere(static function (Builder $sameCode) use ($cursor): void {
                        $sameCode->where('pay_components.code', $cursor['code'])
                            ->where(static function (Builder $later) use ($cursor): void {
                                $later->where('employee_salary_components.effective_from', '<', $cursor['effective_from'])
                                    ->orWhere(static function (Builder $tie) use ($cursor): void {
                                        $tie->where('employee_salary_components.effective_from', $cursor['effective_from'])
                                            ->where('employee_salary_components.revision', '<', $cursor['revision']);
                                    });
                            });
                    });
            });
        }

        /** @var list<object> $rows */
        $rows = $query
            ->orderBy('pay_components.code')
            ->orderByDesc('employee_salary_components.effective_from')
            ->orderByDesc('employee_salary_components.revision')
            ->limit(min($size, PayrollLimits::PAGE_MAX) + 1)
            ->get()
            ->all();

        return $rows;
    }

    /**
     * The shared select: the row, its component's code and whether a later revision of the same key and date exists.
     */
    private function selected(): Builder
    {
        return $this->table()
            ->join('pay_components', 'pay_components.id', '=', 'employee_salary_components.component_id')
            ->select('employee_salary_components.*')
            ->addSelect('pay_components.code as component_code')
            ->selectRaw('exists (select 1 from employee_salary_components n where n.employee_id = employee_salary_components.employee_id and n.component_id = employee_salary_components.component_id and n.effective_from = employee_salary_components.effective_from and n.revision > employee_salary_components.revision) as superseded');
    }

    private function table(): Builder
    {
        return $this->tenant->get()->table('employee_salary_components');
    }
}
