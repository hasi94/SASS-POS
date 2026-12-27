<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\ListFinancialAccounts;

use Flexipos\Finance\Cash\FinancialAccountView;

/**
 * One keyset page of financial accounts, each with its current balance (T-042
 * AC-37). Pass `nextAfterCode` and `nextAfterId` back together to get the next
 * page; both are null on the last page.
 */
final readonly class ListFinancialAccountsResult
{
    /**
     * @param  list<FinancialAccountView>  $rows
     */
    public function __construct(
        public array $rows,
        public ?string $nextAfterCode,
        public ?string $nextAfterId,
    ) {}
}
