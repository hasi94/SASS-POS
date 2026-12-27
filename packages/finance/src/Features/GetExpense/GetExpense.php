<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\GetExpense;

/**
 * Read one expense by id, with its status trail and its payment (T-046 AC-54).
 * `expenseId` is the raw id from the request; a malformed one is
 * `invalid_expense_id`.
 */
final class GetExpense
{
    public function __construct(
        public readonly mixed $expenseId,
        public readonly ?string $actorId = null,
    ) {}
}
