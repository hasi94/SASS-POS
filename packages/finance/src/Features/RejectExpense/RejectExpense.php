<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\RejectExpense;

/**
 * Reject an expense recorded by someone else (T-046 AC-24, AC-26, AC-28,
 * AC-31). `body` is the decoded request: `expense_id` and `reason`; any other
 * key, `threshold`, `step`, `comment` or `approver_id` included, is refused as an
 * unknown field.
 */
final class RejectExpense
{
    /**
     * @param  array<array-key, mixed>  $body
     */
    public function __construct(
        public readonly array $body,
        public readonly ?string $actorId = null,
    ) {}
}
