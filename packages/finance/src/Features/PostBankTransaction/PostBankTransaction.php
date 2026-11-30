<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\PostBankTransaction;

/**
 * Post one single-account bank transaction (T-043 AC-1 to AC-38): a deposit,
 * withdrawal, bank charge, interest, adjustment, cash in or cash out against one
 * financial account and one counter ledger account.
 *
 * `body` is the decoded request: `bank_transaction_id` (the caller's ULID,
 * resent on a retry), `financial_account_id`, `type`, `amount` (the positive
 * magnitude), `transaction_date`, `counter_account_id`, and optionally
 * `reference` and `description`; an adjustment also needs `direction` and a
 * `description`. Every value is validated by the handler in one fixed order; a
 * key the operation does not define is refused as an unknown field.
 */
final class PostBankTransaction
{
    /**
     * @param  array<array-key, mixed>  $body
     */
    public function __construct(
        public readonly array $body,
        public readonly ?string $actorId = null,
    ) {}
}
