<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\GetExpenseCategory;

use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Expenses\ExpenseCategoryRows;
use Flexipos\Finance\Expenses\ExpenseCategoryView;
use Flexipos\Finance\Expenses\ExpenseInput;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Support\Authorize;

/**
 * Read one expense category (T-046 plan Ruling 5 "Get / List", AC-10, AC-56).
 *
 * `finance.expenses.view` first, then the id (a malformed one is `validation`
 * naming `category_id`), then one plain read: an unknown id is
 * `expense_category_not_found`, and a soft-deleted category **is returned**, with
 * its deletion mark. No transaction, no lock and no audit row (AC-56).
 */
final class GetExpenseCategoryHandler
{
    public function __construct(
        private readonly Authorize $authorize,
        private readonly ExpenseCategoryRows $rows,
    ) {}

    /**
     * @throws FinanceRefused
     */
    public function handle(GetExpenseCategory $query): ExpenseCategoryView
    {
        $this->authorize->require($query->actorId, FinancePermissions::EXPENSES_VIEW);

        $id = ExpenseInput::categoryId($query->categoryId);
        $row = $this->rows->byIdUnlocked($id);

        if ($row === null) {
            throw FinanceRefused::because(
                FinanceRefusal::ExpenseCategoryNotFound,
                'There is no expense category with that id.',
                'category_id',
                ['category_id' => $id],
            );
        }

        return ExpenseCategoryView::fromRow($row);
    }
}
