<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\ReactivateExpenseCategory;

/**
 * Switch an expense category back on (T-046 AC-7). `categoryId` is the raw id
 * from the request; a malformed one is `validation` naming `category_id`,
 * judged before anything else is read (D-33).
 */
final class ReactivateExpenseCategory
{
    public function __construct(
        public readonly mixed $categoryId,
        public readonly ?string $actorId = null,
    ) {}
}
