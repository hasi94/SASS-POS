<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\ListBankTransactions;

use Flexipos\Finance\Cash\BankTransactionSummary;

/**
 * One keyset page of movement summaries (T-043 AC-52). Pass the two `nextAfter`
 * values back together to get the next page; both are null on the last page.
 */
final readonly class ListBankTransactionsResult
{
    /**
     * @param  list<BankTransactionSummary>  $rows
     */
    public function __construct(
        public array $rows,
        public ?string $nextAfterTransactionDate,
        public ?string $nextAfterBankTransactionId,
    ) {}
}
