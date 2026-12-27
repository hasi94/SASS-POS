<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\GetProfitAndLoss;

use Flexipos\Finance\Statements\StatementRow;

/**
 * A profit and loss (T-049 AC-36, AC-38, AC-56, D-35): typed, with no database
 * row in it. The three sections are lists (`[]` when empty); the five computed
 * lines are top-level objects of the same figure keys as a row (`current`, and
 * `comparison` and `change` when a comparison was asked).
 */
final readonly class GetProfitAndLossResult
{
    /**
     * @param  list<StatementRow>  $revenue
     * @param  list<StatementRow>  $costOfSales
     * @param  list<StatementRow>  $operatingExpenses
     * @param  array<string, array<string, string>>  $totals  `total_revenue`, `total_cost_of_sales`, `gross_profit`, `total_operating_expenses`, `net_profit`
     */
    public function __construct(
        public string $from,
        public string $to,
        public ?string $compareFrom,
        public ?string $compareTo,
        public ?string $branchId,
        public bool $includeZero,
        public ?bool $provisional,
        public array $revenue,
        public array $costOfSales,
        public array $operatingExpenses,
        public array $totals,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $rows = static fn (array $section): array => array_map(static fn (StatementRow $row): array => $row->toArray(), $section);

        return [
            'from' => $this->from,
            'to' => $this->to,
            'compare_from' => $this->compareFrom,
            'compare_to' => $this->compareTo,
            'branch_id' => $this->branchId,
            'include_zero' => $this->includeZero,
            'provisional' => $this->provisional,
            'revenue' => $rows($this->revenue),
            'cost_of_sales' => $rows($this->costOfSales),
            'operating_expenses' => $rows($this->operatingExpenses),
            ...$this->totals,
        ];
    }
}
