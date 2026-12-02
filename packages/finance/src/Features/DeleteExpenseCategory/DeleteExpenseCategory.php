<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\DeleteExpenseCategory;

/**
 * Soft-delete an expense category that no expense names (T-046 AC-8).
 * `categoryId` is the raw id from the request; a malformed one is `validation`
 * naming `category_id`, judged before anything else is read (D-33).
 */
final class DeleteExpenseCategory
{
    public function __construct(
        public readonly mixed $categoryId,
        public readonly ?string $actorId = null,
    ) {}
}
