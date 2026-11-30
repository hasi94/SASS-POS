<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\ListBankTransactions;

/**
 * List one financial account's movements, newest first, keyset-paged by
 * `(transaction_date, id)` (T-043 AC-52).
 *
 * Every value is `mixed`: a caller's account id, page size, cursor and filter
 * values are validated by the handler, never trusted by a type declaration that
 * would turn `"50"` into 50 before it could be refused.
 */
final class ListBankTransactions
{
    /**
     * @param  array<array-key, mixed>  $filters  `from`, `to`, `type`, `status`
     */
    public function __construct(
        public readonly mixed $financialAccountId,
        public readonly array $filters = [],
        public readonly mixed $pageSize = null,
        public readonly mixed $afterTransactionDate = null,
        public readonly mixed $afterBankTransactionId = null,
        public readonly ?string $actorId = null,
    ) {}
}
