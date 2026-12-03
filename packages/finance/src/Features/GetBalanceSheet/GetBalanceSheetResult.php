<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\GetBalanceSheet;

use Flexipos\Finance\Statements\StatementRow;

/**
 * A balance sheet (T-049 AC-42 to AC-44, AC-56, D-35): typed, with no database
 * row in it. The three sections are lists (`[]` when empty); the four totals are
 * plain four-decimal strings; `current_year_result` and `prior_years_result` sit
 * next to the equity list and are not rows in it. There is no branch key.
 */
final readonly class GetBalanceSheetResult
{
    /**
     * @param  list<StatementRow>  $assets
     * @param  list<StatementRow>  $liabilities
     * @param  list<StatementRow>  $equity
     * @param  array{total_assets: string, total_liabilities: string, total_equity: string, total_liabilities_and_equity: string}  $totals
     */
    public function __construct(
        public string $asAt,
        public bool $includeZero,
        public ?string $fiscalYearId,
        public ?bool $provisional,
        public array $assets,
        public array $liabilities,
        public array $equity,
        public ?string $currentYearResult,
        public string $priorYearsResult,
        public array $totals,
        public string $difference,
        public bool $isBalanced,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $rows = static fn (array $section): array => array_map(static fn (StatementRow $row): array => $row->toArray(), $section);

        return [
            'as_at' => $this->asAt,
            'include_zero' => $this->includeZero,
            'fiscal_year_id' => $this->fiscalYearId,
            'provisional' => $this->provisional,
            'assets' => $rows($this->assets),
            'liabilities' => $rows($this->liabilities),
            'equity' => $rows($this->equity),
            'current_year_result' => $this->currentYearResult,
            'prior_years_result' => $this->priorYearsResult,
            ...$this->totals,
            'difference' => $this->difference,
            'is_balanced' => $this->isBalanced,
        ];
    }
}
