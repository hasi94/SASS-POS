<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\GetExpense;

use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Expenses\ExpenseInput;
use Flexipos\Finance\Expenses\ExpenseReads;
use Flexipos\Finance\Expenses\ExpenseRefusals;
use Flexipos\Finance\Expenses\ExpenseRows;
use Flexipos\Finance\Expenses\ExpenseView;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Support\Authorize;

/**
 * Read one expense (T-046 plan Ruling 14, AC-47, AC-54, AC-56, AC-57).
 *
 * `finance.expenses.view` first, then the id (a malformed one is
 * `invalid_expense_id`, not `expense_not_found`), then a plain read to tell an
 * unknown id (`expense_not_found`) from a stored one, then the view with
 * `replayed = false`: the expense, its category's code, the status trail, and,
 * once paid, the payment's facts and both entry numbers. A paid expense whose
 * movement or entry is corrupt raises rather than answers (AC-42). No
 * transaction, no lock and no audit row (AC-56).
 */
final class GetExpenseHandler
{
    public function __construct(
        private readonly Authorize $authorize,
        private readonly ExpenseRows $expenses,
        private readonly ExpenseReads $reads,
    ) {}

    /**
     * @throws FinanceRefused
     */
    public function handle(GetExpense $query): ExpenseView
    {
        $this->authorize->require($query->actorId, FinancePermissions::EXPENSES_VIEW);

        $id = ExpenseInput::expenseId($query->expenseId);

        if ($this->expenses->byIdUnlocked($id) === null) {
            throw ExpenseRefusals::notFound($id);
        }

        return $this->reads->viewUnlocked($id, false);
    }
}
