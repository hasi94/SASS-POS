<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Salaries;

use Brick\Math\BigDecimal;
use Flexipos\Payroll\Support\Money;
use Flexipos\Payroll\Support\PayrollWriteFailed;
use Flexipos\Payroll\Support\Percent;
use Flexipos\Payroll\Support\TenantConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use InvalidArgumentException;

/**
 * The only class that writes `employee_salary_components` (T-050 plan Ruling 8;
 * T-048 AC-4, AC-35, source rule (a)). The table is append-only: one method, an
 * insert, **no update and no delete**. Called by `SetSalaryOverride` only. Not
 * final: tests subclass it to force a failure. The statement sits inside a
 * `try`, and a failure leaves as {@see PayrollWriteFailed}.
 *
 * The row is built in one place, {@see self::row()}: the amount column is set for
 * the mode `amount` only, the percent column for the mode `percent` only, and a
 * clear sets neither.
 */
class SalaryOverrideWriter
{
    public function __construct(private readonly TenantConnection $tenant) {}

    /**
     * Insert one override row.
     *
     * @param  array{id: string, employee_id: string, component_id: string, effective_from: string, revision: int, mode: string, value: ?BigDecimal, reason: ?string, created_by: string, created_at: string}  $fields
     */
    public function insert(array $fields): void
    {
        try {
            $this->table()->insert(self::row($fields));
        } catch (QueryException $failure) {
            throw PayrollWriteFailed::from($failure, 'employee_salary_components', 'insert');
        }
    }

    /**
     * The one place an override row is built: exactly one of `amount` and `percent` is set, or neither for a clear.
     *
     * @param  array{id: string, employee_id: string, component_id: string, effective_from: string, revision: int, mode: string, value: ?BigDecimal, reason: ?string, created_by: string, created_at: string}  $fields
     * @return array<string, mixed>
     */
    private static function row(array $fields): array
    {
        $mode = $fields['mode'];
        $value = $fields['value'];

        if ($mode !== 'amount' && $mode !== 'percent' && $mode !== 'clear') {
            throw new InvalidArgumentException('An override is an amount, a percent or a clear.');
        }

        if (($mode === 'clear') !== ($value === null)) {
            throw new InvalidArgumentException('An override has a value unless it is a clear.');
        }

        return [
            'id' => $fields['id'],
            'employee_id' => $fields['employee_id'],
            'component_id' => $fields['component_id'],
            'effective_from' => $fields['effective_from'],
            'revision' => $fields['revision'],
            'amount' => $mode === 'amount' ? Money::format(self::present($value)) : null,
            'percent' => $mode === 'percent' ? Percent::format(self::present($value)) : null,
            'reason' => $fields['reason'],
            'created_by' => $fields['created_by'],
            'created_at' => $fields['created_at'],
        ];
    }

    private static function present(?BigDecimal $value): BigDecimal
    {
        return $value ?? throw new InvalidArgumentException('An override has a value unless it is a clear.');
    }

    private function table(): Builder
    {
        return $this->tenant->get()->table('employee_salary_components');
    }
}
