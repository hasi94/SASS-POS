<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\ListExpenses;

use Flexipos\Finance\Expenses\ExpenseSummary;

/**
 * One page of expense summaries, newest first, and the cursor of the next page,
 * or nulls on the last page (T-046 AC-55). It carries no total and no running
 * figure.
 */
final readonly class ListExpensesResult
{
    /**
     * @param  list<ExpenseSummary>  $rows
     */
    public function __construct(
        public array $rows,
        public ?string $nextAfterDate,
        public ?string $nextAfterId,
    ) {}
}
