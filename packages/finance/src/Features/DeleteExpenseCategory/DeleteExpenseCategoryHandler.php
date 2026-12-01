<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\DeleteExpenseCategory;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Expenses\ExpenseCategoryRefusals;
use Flexipos\Finance\Expenses\ExpenseCategoryRows;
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
 * Soft-delete an expense category that no expense names (T-046 plan Ruling 5
 * "Delete", AC-8, AC-62).
 *
 * **Order** (D-23, D-33): `finance.expenses.categories` first, then the actor,
 * then the category id; then one transaction. Inside it: L1, the category row for
 * update; an unknown id is `expense_category_not_found` and a deleted category
 * `expense_category_not_live` (a second delete is refused so). Then the count of
 * expenses that name it, of every status (cancelled and rejected included, since
 * they still name it): any is `category_has_expenses`, naming `category_id` with
 * the count. The count is a **plain read** made after the category's row lock: a
 * recording holds the category shared until it commits, so once this delete holds
 * the row for update every recording that named it has committed, and a plain
 * read made after that lock sees it. It is the first plain read of the
 * transaction (lesson 6).
 *
 * The delete is soft: the code stays reserved, the category disappears from the
 * default list, and it is never restored or hard-deleted by this task.
 */
final class DeleteExpenseCategoryHandler
{
    public const ACTION = 'expense_category_deleted';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly ExpenseCategoryRows $rows,
        private readonly ExpenseCategoryWriter $writer,
        private readonly ExpenseRows $expenses,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws FinanceRefused
     */
    public function handle(DeleteExpenseCategory $command): void
    {
        $this->authorize->require($command->actorId, FinancePermissions::EXPENSES_CATEGORIES);

        $actorId = strtoupper($command->actorId ?? throw new LogicException('Authorization passed for a null actor.'));

        $id = ExpenseInput::categoryId($command->categoryId);

        $this->tenant->get()->transaction(function () use ($id, $actorId): void {
            $this->delete($id, $actorId);
        }, 2);
    }

    private function delete(string $id, string $actorId): void
    {
        $row = ExpenseCategoryRefusals::live($this->rows->byIdForUpdate($id), $id);

        $count = $this->expenses->countOfCategoryUnlocked($id);

        if ($count > 0) {
            throw FinanceRefused::because(
                FinanceRefusal::CategoryHasExpenses,
                'The expense category cannot be deleted while an expense names it.',
                'category_id',
                ['count' => $count],
            );
        }

        if ($this->writer->softDelete($id, $this->clock->timestamp()) !== 1) {
            throw new RuntimeException('The expense category ['.$id.'] was not deleted, though it was locked live.');
        }

        $this->audit->record(
            FinancePermissions::MODULE,
            $actorId,
            self::ACTION,
            'expense_category',
            $id,
            null,
            ['code' => (string) $row->code],
        );
    }
}
