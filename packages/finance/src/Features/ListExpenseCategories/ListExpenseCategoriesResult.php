<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\ListExpenseCategories;

use Flexipos\Finance\Expenses\ExpenseCategoryView;

/**
 * One page of expense categories, in the order `code`, `id`, and the cursor of
 * the next page, or nulls on the last page (T-046 AC-10).
 */
final readonly class ListExpenseCategoriesResult
{
    /**
     * @param  list<ExpenseCategoryView>  $rows
     */
    public function __construct(
        public array $rows,
        public ?string $nextAfterCode,
        public ?string $nextAfterId,
    ) {}
}
