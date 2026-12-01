<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\ApproveExpense;

/**
 * Approve an expense recorded by someone else (T-046 AC-23 to AC-26, AC-28,
 * AC-31). `body` is the decoded request: `expense_id` only; any other key,
 * `reason`, `threshold`, `step`, `comment` or `approver_id` included, is refused
 * as an unknown field.
 */
final class ApproveExpense
{
    /**
     * @param  array<array-key, mixed>  $body
     */
    public function __construct(
        public readonly array $body,
        public readonly ?string $actorId = null,
    ) {}
}
