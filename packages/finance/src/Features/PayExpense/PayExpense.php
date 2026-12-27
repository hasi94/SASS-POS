<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\PayExpense;

/**
 * Pay an approved expense from a financial account (T-046 AC-32 to AC-47).
 *
 * `body` is the decoded request: `expense_payment_id` (the id the caller
 * generates, so a retry reuses it), `expense_id`, `financial_account_id`,
 * `payment_date` and an optional `reference`. There is no amount, method,
 * description or branch: the payment is always the whole amount of the
 * expense, and any other key is refused as an unknown field.
 */
final class PayExpense
{
    /**
     * @param  array<array-key, mixed>  $body
     */
    public function __construct(
        public readonly array $body,
        public readonly ?string $actorId = null,
    ) {}
}
