<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\UpdateExpenseCategory;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Contracts\Finance\AccountRefused;
use Flexipos\Contracts\Finance\ChartOfAccounts;
use Flexipos\Finance\Accounts\AccountRows;
use Flexipos\Finance\Cash\LedgerAccountCheck;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Expenses\CategoryChanges;
use Flexipos\Finance\Expenses\CategoryInput;
use Flexipos\Finance\Expenses\ExpenseAccountRule;
use Flexipos\Finance\Expenses\ExpenseCategoryRefusals;
use Flexipos\Finance\Expenses\ExpenseCategoryRows;
use Flexipos\Finance\Expenses\ExpenseCategoryView;
use Flexipos\Finance\Expenses\ExpenseCategoryWriter;
use Flexipos\Finance\Expenses\ExpenseInput;
use Flexipos\Finance\Expenses\ExpenseRows;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Support\Authorize;
use Flexipos\Finance\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use LogicException;
use RuntimeException;

/**
 * Change the name or the account of an expense category (T-046 plan Ruling 5
 * "Update", AC-6, AC-62).
 *
 * **Order** (D-23, D-33): `finance.expenses.categories` first, then the actor,
 * then the category id (a malformed one is `validation` naming `category_id`,
 * before any body check), then the pure checks of
 * {@see CategoryInput::forUpdate()} (`field_immutable`, `not_updatable_here`,
 * `unknown_field`, an empty body, `name`, the shape of `account_id`), then the
 * database work.
 *
 * **The peek and the lock order.** A plain read of the category before the
 * transaction opens tells the handler which account it will have to lock
 * (Ruling 11 L0). Inside the transaction: L1, the stored account and the new
 * one, shared, unique and ascending (a lock is never taken over a row that did
 * not exist at the peek); L2, the category for update. Judging begins only after
 * L2: unknown is `expense_category_not_found`, deleted `expense_category_not_live`.
 * A category that did not exist at the peek, or whose account moved between the
 * peek and the lock, returns null from the transaction: the handler peeks again
 * and runs it once more, and a second miss is corrupt data, never a refusal.
 *
 * **The count of expenses is a plain read** made after the category's row lock:
 * a recording holds the category shared until it commits, so once this update
 * holds the row for update every recording that named it has committed, and a
 * plain read made after that lock sees it. It is the first plain read of the
 * transaction (lesson 6). An account may change only while no expense of any
 * status names the category (`category_has_expenses`); the new account is then
 * judged exactly as in a create.
 *
 * An update whose supplied values all equal the stored ones writes nothing: no
 * row change, no `updated_at` change, no audit row.
 */
final class UpdateExpenseCategoryHandler
{
    public const ACTION = 'expense_category_updated';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly ExpenseCategoryRows $rows,
        private readonly ExpenseCategoryWriter $writer,
        private readonly ExpenseRows $expenses,
        private readonly AccountRows $accounts,
        private readonly ChartOfAccounts $chart,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws FinanceRefused
     * @throws AccountRefused
     */
    public function handle(UpdateExpenseCategory $command): ExpenseCategoryView
    {
        $this->authorize->require($command->actorId, FinancePermissions::EXPENSES_CATEGORIES);

        $actorId = strtoupper($command->actorId ?? throw new LogicException('Authorization passed for a null actor.'));

        $id = ExpenseInput::categoryId($command->categoryId);
        $changes = CategoryInput::forUpdate($command->body);

        $attempt = fn (?object $peek): ?ExpenseCategoryView => $this->tenant->get()->transaction(
            fn (): ?ExpenseCategoryView => $this->update($id, $changes, $peek, $actorId),
            2,
        );

        $view = $attempt($this->rows->byIdUnlocked($id));

        // Nothing was written: the look-up missed a category that exists. One fresh look, one more attempt.
        $view ??= $attempt($this->rows->byIdUnlocked($id));

        return $view ?? throw new RuntimeException('The expense category ['.$id.'] was missed by its look-up twice, and then found under its lock.');
    }

    /**
     * Null means nothing was written and the look-up must be made again.
     */
    private function update(string $id, CategoryChanges $changes, ?object $peek, string $actorId): ?ExpenseCategoryView
    {
        $toLock = array_values(array_unique(array_filter([
            $peek === null ? null : (string) $peek->account_id,
            $changes->values['account_id'] ?? null,
        ])));

        sort($toLock, SORT_STRING);

        foreach ($toLock as $accountId) {
            $this->accounts->anySharedLock($accountId);
        }

        $row = ExpenseCategoryRefusals::live($this->rows->byIdForUpdate($id), $id);

        if ($peek === null || (string) $peek->account_id !== (string) $row->account_id) {
            return null;
        }

        $changed = [];
        $before = [];

        foreach ($changes->values as $field => $value) {
            if ((string) $row->{$field} !== $value) {
                $changed[$field] = $value;
                $before[$field] = (string) $row->{$field};
            }
        }

        if ($changed === []) {
            return ExpenseCategoryView::fromRow($row);
        }

        if (array_key_exists('account_id', $changed)) {
            $count = $this->expenses->countOfCategoryUnlocked($id);

            if ($count > 0) {
                throw FinanceRefused::because(
                    FinanceRefusal::CategoryHasExpenses,
                    'The account cannot change while an expense names the category.',
                    'account_id',
                    ['count' => $count],
                );
            }

            $account = LedgerAccountCheck::postable($this->chart, $changed['account_id'], 'account_id');
            ExpenseAccountRule::assert($account);
        }

        if ($this->writer->update($id, $changed, $this->clock->timestamp()) !== 1) {
            throw new RuntimeException('The expense category ['.$id.'] was not changed by its update, though it was locked live.');
        }

        $this->audit->record(
            FinancePermissions::MODULE,
            $actorId,
            self::ACTION,
            'expense_category',
            $id,
            $before,
            [...$changed, 'code' => (string) $row->code],
        );

        $fresh = $this->rows->byIdForUpdate($id) ?? throw new RuntimeException('The expense category ['.$id.'] vanished under its own lock.');

        return ExpenseCategoryView::fromRow($fresh);
    }
}
