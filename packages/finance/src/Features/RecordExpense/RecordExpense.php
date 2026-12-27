<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\RecordExpense;

/**
 * Record an expense (T-046 AC-11 to AC-22).
 *
 * `body` is the decoded request: `expense_id` (the id the caller generates, so a
 * retry reuses it), `category_id`, `branch_id`, `expense_date`, `amount`,
 * `description` and an optional `reference`. Every value is validated by the
 * handler in one fixed order; a key the operation does not define, an attachment
 * or a receipt included, is refused as an unknown field.
 */
final class RecordExpense
{
    /**
     * @param  array<array-key, mixed>  $body
     */
    public function __construct(
        public readonly array $body,
        public readonly ?string $actorId = null,
    ) {}
}
