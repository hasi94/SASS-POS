<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Support;

/**
 * The independent reference of a salary on a date, read from the raw rows
 * (T-048 AC-35, AC-57; T-050 plan steps M2).
 *
 * **It shares nothing with the code under test**: its own pick of the row in
 * force, its own clear and replace rules, then {@see PayrollOracle} for the
 * arithmetic. It imports nothing from the package's salary, calculation or
 * feature namespaces.
 *
 * Not final, and its rules are methods: the sweeps subclass it with one rule
 * broken to show that the comparison reports the break.
 */
class SalaryReference
{
    /**
     * The result in the shape the calculation returns, or null when no salary is in force.
     *
     * @return array<string, mixed>|null
     */
    public function calculate(string $employeeId, string $date, int $places = 2): ?array
    {
        $assignment = $this->pickAssignment($this->rows('employee_salary_assignments', 'employee_id', $employeeId), $date);

        if ($assignment === null) {
            return null;
        }

        $values = [];

        if ($assignment['salary_structure_id'] !== null) {
            foreach ($this->rows('salary_structure_components', 'structure_id', (string) $assignment['salary_structure_id']) as $line) {
                $values[(string) $line['component_id']] = ['source' => 'structure', 'amount' => $line['amount'], 'percent' => $line['percent']];
            }
        }

        $byComponent = [];

        foreach ($this->rows('employee_salary_components', 'employee_id', $employeeId) as $row) {
            $byComponent[(string) $row['component_id']][] = $row;
        }

        foreach ($byComponent as $component => $rows) {
            $override = $this->pickOverride($rows, $date);

            if ($override === null || ($override['amount'] === null && $override['percent'] === null)) {
                continue;
            }

            $values[(string) $component] = $this->applyOverride($values[(string) $component] ?? null, $override);
        }

        $components = [];

        foreach ($values as $component => $value) {
            $stored = PayrollSeed::row('pay_components', (string) $component);
            $components[(string) $stored['code']] = [
                'component_id' => (string) $component,
                'code' => (string) $stored['code'],
                'name' => (string) $stored['name'],
                'kind' => (string) $stored['kind'],
                'calculation' => (string) $stored['calculation'],
                'is_taxable' => (bool) $stored['is_taxable'],
                'source' => $value['source'],
                'amount' => $value['amount'] === null ? null : self::money($value['amount']),
                'percent' => $value['percent'] === null ? null : self::money($value['percent']),
            ];
        }

        $input = [];

        foreach ($components as $code => $line) {
            $input[] = ['code' => (string) $code, 'kind' => $line['kind'], 'calculation' => $line['calculation'], 'taxable' => $line['is_taxable'], 'amount' => $line['amount'], 'percent' => $line['percent']];
        }

        $figures = (new PayrollOracle)->calculate(self::money($assignment['basic_salary']), $places, $input);
        $lines = [];

        foreach ($figures['lines'] as $line) {
            $meta = $components[$line['code']];
            $lines[] = [
                'component_id' => $meta['component_id'], 'code' => $meta['code'], 'name' => $meta['name'], 'kind' => $meta['kind'],
                'calculation' => $meta['calculation'], 'is_taxable' => $meta['is_taxable'], 'source' => $meta['source'],
                'percent' => $line['percent'], 'base_amount' => $line['base_amount'], 'amount' => $line['amount'],
            ];
        }

        return $this->finish([
            'employee_id' => $employeeId,
            'date' => $date,
            'assignment_id' => (string) $assignment['id'],
            'structure_id' => $assignment['salary_structure_id'] === null ? null : (string) $assignment['salary_structure_id'],
            'pay_frequency' => (string) $assignment['pay_frequency'],
            'rounding_places' => $places,
            'basic' => $figures['basic'],
            'earnings_total' => $figures['earnings_total'],
            'gross' => $figures['gross'],
            'taxable_gross' => $figures['taxable_gross'],
            'deductions_total' => $figures['deductions_total'],
            'net' => $figures['net'],
            'net_negative' => $figures['net_negative'],
            'lines' => $lines,
        ]);
    }

    /**
     * The assignment row in force: the greatest revision at the greatest date not after it.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>|null
     */
    public function pickAssignment(array $rows, string $date): ?array
    {
        return self::newest($rows, $date);
    }

    /**
     * The override row in force for one component, a cleared one included.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>|null
     */
    public function pickOverride(array $rows, string $date): ?array
    {
        return self::newest($rows, $date);
    }

    /**
     * An override replaces a mapped component's value or adds the component.
     *
     * @param  array{source: string, amount: mixed, percent: mixed}|null  $mapped
     * @param  array<string, mixed>  $override
     * @return array{source: string, amount: mixed, percent: mixed}
     */
    protected function applyOverride(?array $mapped, array $override): array
    {
        return ['source' => $mapped === null ? 'employee' : 'override', 'amount' => $override['amount'], 'percent' => $override['percent']];
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    protected function finish(array $result): array
    {
        return $result;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>|null
     */
    private static function newest(array $rows, string $date): ?array
    {
        $found = null;

        foreach ($rows as $row) {
            if ((string) $row['effective_from'] > $date) {
                continue;
            }

            if ($found === null || [(string) $row['effective_from'], (int) $row['revision']] > [(string) $found['effective_from'], (int) $found['revision']]) {
                $found = $row;
            }
        }

        return $found;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(string $table, string $column, string $value): array
    {
        return array_values(array_filter(PayrollSeed::rows($table), static fn (array $row): bool => (string) $row[$column] === $value));
    }

    private static function money(mixed $value): string
    {
        return sprintf('%.4F', (float) $value);
    }
}
