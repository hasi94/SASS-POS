<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\ReverseBankTransaction;

/**
 * Reverse a bank transaction of any of the seven types (T-043 AC-39 to AC-48).
 *
 * `body` is the decoded request: `bank_transaction_id`, `reversal_date` and
 * `reason`. A key the operation does not define is refused as an unknown field.
 */
final class ReverseBankTransaction
{
    /**
     * @param  array<array-key, mixed>  $body
     */
    public function __construct(
        public readonly array $body,
        public readonly ?string $actorId = null,
    ) {}
}
