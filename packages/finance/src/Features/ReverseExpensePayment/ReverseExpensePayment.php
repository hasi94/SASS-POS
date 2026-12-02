<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\ReverseExpensePayment;

/**
 * Reverse the payment of an expense (T-046 AC-48 to AC-53).
 *
 * `body` is the decoded request: `expense_payment_id`, `reversal_date` and
 * `reason` (required, trimmed, 1 to 500 characters). Any other key is refused as
 * an unknown field.
 */
final class ReverseExpensePayment
{
    /**
     * @param  array<array-key, mixed>  $body
     */
    public function __construct(
        public readonly array $body,
        public readonly ?string $actorId = null,
    ) {}
}
