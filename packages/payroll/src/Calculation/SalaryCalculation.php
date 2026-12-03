<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Calculation;

/**
 * The immutable result of one calculation (T-048 AC-52): the contract the later
 * payroll tasks read, pinned in both directions by `SalaryCalculationShapeTest`.
 *
 * Every money field is a string with exactly four decimals. `net_negative` is
 * true exactly when `net` is below zero (a fact for payroll to hold, never a
 * refusal, AC-55). The basic salary is the field `basic`, not a line.
 */
final readonly class SalaryCalculation
{
    /**
     * @param  list<CalculatedLine>  $lines  earnings first, then deductions, each by component code
     */
    public function __construct(
        public string $employeeId,
        public string $date,
        public string $assignmentId,
        public ?string $structureId,
        public string $payFrequency,
        public int $roundingPlaces,
        public string $basic,
        public string $earningsTotal,
        public string $gross,
        public string $taxableGross,
        public string $deductionsTotal,
        public string $net,
        public bool $netNegative,
        public array $lines,
    ) {}

    /**
     * @return array{employee_id: string, date: string, assignment_id: string, structure_id: ?string, pay_frequency: string, rounding_places: int, basic: string, earnings_total: string, gross: string, taxable_gross: string, deductions_total: string, net: string, net_negative: bool, lines: list<array<string, mixed>>}
     */
    public function toArray(): array
    {
        return [
            'employee_id' => $this->employeeId,
            'date' => $this->date,
            'assignment_id' => $this->assignmentId,
            'structure_id' => $this->structureId,
            'pay_frequency' => $this->payFrequency,
            'rounding_places' => $this->roundingPlaces,
            'basic' => $this->basic,
            'earnings_total' => $this->earningsTotal,
            'gross' => $this->gross,
            'taxable_gross' => $this->taxableGross,
            'deductions_total' => $this->deductionsTotal,
            'net' => $this->net,
            'net_negative' => $this->netNegative,
            'lines' => array_map(static fn (CalculatedLine $line): array => $line->toArray(), $this->lines),
        ];
    }
}
