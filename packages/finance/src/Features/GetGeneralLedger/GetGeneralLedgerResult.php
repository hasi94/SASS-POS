<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\GetGeneralLedger;

use Flexipos\Finance\Statements\GeneralLedgerRow;
use Flexipos\Finance\Statements\LedgerAccount;

/**
 * One page of a general ledger (T-049 AC-26 to AC-29, AC-56, D-34): typed, with
 * no database row in it. The header (`account` and the balances) is the whole
 * range's on every page; the three cursor keys are null on the last page.
 */
final readonly class GetGeneralLedgerResult
{
    /**
     * @param  list<GeneralLedgerRow>  $rows
     */
    public function __construct(
        public LedgerAccount $account,
        public string $from,
        public string $to,
        public ?string $branchId,
        public string $openingBalance,
        public string $totalDebit,
        public string $totalCredit,
        public string $closingBalance,
        public ?bool $provisional,
        public array $rows,
        public ?string $nextAfterEntryDate,
        public ?string $nextAfterNumber,
        public ?int $nextAfterLineNo,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'account' => $this->account->toArray(),
            'from' => $this->from,
            'to' => $this->to,
            'branch_id' => $this->branchId,
            'opening_balance' => $this->openingBalance,
            'total_debit' => $this->totalDebit,
            'total_credit' => $this->totalCredit,
            'closing_balance' => $this->closingBalance,
            'provisional' => $this->provisional,
            'rows' => array_map(static fn (GeneralLedgerRow $row): array => $row->toArray(), $this->rows),
            'next_after_entry_date' => $this->nextAfterEntryDate,
            'next_after_number' => $this->nextAfterNumber,
            'next_after_line_no' => $this->nextAfterLineNo,
        ];
    }
}
