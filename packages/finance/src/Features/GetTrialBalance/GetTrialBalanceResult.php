<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\GetTrialBalance;

use Flexipos\Finance\Statements\TrialBalanceRow;

/**
 * A trial balance (T-049 AC-18, AC-20, AC-56, D-34): typed, with no database
 * row in it. Every common key is always present (`as_at`, `from` and `to` are
 * null for the mode not asked); the totals are the mode's own and the other
 * mode's keys are absent.
 */
final readonly class GetTrialBalanceResult
{
    /**
     * @param  list<TrialBalanceRow>  $rows
     * @param  array<string, string>  $totals  `total_debit` and `total_credit`, or the six period totals
     */
    public function __construct(
        public ?string $asAt,
        public ?string $from,
        public ?string $to,
        public ?string $branchId,
        public bool $includeZero,
        public ?bool $provisional,
        public array $rows,
        public array $totals,
        public string $difference,
        public ?bool $isBalanced,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'as_at' => $this->asAt,
            'from' => $this->from,
            'to' => $this->to,
            'branch_id' => $this->branchId,
            'include_zero' => $this->includeZero,
            'paged' => false,
            'provisional' => $this->provisional,
            'rows' => array_map(static fn (TrialBalanceRow $row): array => $row->toArray(), $this->rows),
            ...$this->totals,
            'difference' => $this->difference,
            'is_balanced' => $this->isBalanced,
        ];
    }
}
