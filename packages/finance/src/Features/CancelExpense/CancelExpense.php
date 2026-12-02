<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\CancelExpense;

/**
 * Cancel an expense that has not been paid (T-046 AC-27, AC-28, AC-29, AC-31).
 * `body` is the decoded request: `expense_id` and `reason`; any other key,
 * `threshold`, `step`, `comment` or `approver_id` included, is refused as an
 * unknown field.
 */
final class CancelExpense
{
    /**
     * @param  array<array-key, mixed>  $body
     */
    public function __construct(
        public readonly array $body,
        public readonly ?string $actorId = null,
    ) {}
}
