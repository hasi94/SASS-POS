<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\GetExpenseCategory;

/**
 * Read one expense category by id (T-046 AC-10). `categoryId` is the raw id from
 * the request; a malformed one is `validation` naming `category_id`.
 */
final class GetExpenseCategory
{
    public function __construct(
        public readonly mixed $categoryId,
        public readonly ?string $actorId = null,
    ) {}
}
