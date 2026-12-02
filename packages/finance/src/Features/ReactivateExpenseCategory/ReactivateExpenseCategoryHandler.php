<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\ReactivateExpenseCategory;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Contracts\Finance\AccountRefused;
use Flexipos\Contracts\Finance\ChartOfAccounts;
use Flexipos\Finance\Accounts\AccountRows;
use Flexipos\Finance\Cash\LedgerAccountCheck;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Expenses\ExpenseAccountRule;
use Flexipos\Finance\Expenses\ExpenseCategoryRefusals;
use Flexipos\Finance\Expenses\ExpenseCategoryRows;
use Flexipos\Finance\Expenses\ExpenseCategoryView;
use Flexipos\Finance\Expenses\ExpenseCategoryWriter;
use Flexipos\Finance\Expenses\ExpenseInput;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Support\Authorize;
use Flexipos\Finance\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use LogicException;
use RuntimeException;

/**
 * Switch an expense category back on (T-046 plan Ruling 5 "Reactivate", AC-7,
 * AC-62).
 *
 * **Order** (D-23, D-33): `finance.expenses.categories` first, then the actor,
 * then the category id; then a plain peek of the category, before the
 * transaction opens, to learn which account to lock. Inside the transaction: L1,
 * the peeked account under a shared lock (a lock is never taken over a row that
 * did not exist at the peek); L2, the category for update. An unknown id is
 * `expense_category_not_found`, a deleted category `expense_category_not_live`,
 * an active one `already_active`. A category that did not exist at the peek, or
 * whose account moved between the peek and the lock, returns null from the
 * transaction: the handler peeks again and runs it once more, and a second miss
 * is corrupt data, never a refusal.
 *
 * The category's account is judged again exactly as in a create: it may have
 * been retyped or retired since the category was switched off, and a reactivation
 * is not a back door past that. The refusals come back naming `account_id`.
 */
final class ReactivateExpenseCategoryHandler
{
    public const ACTION = 'expense_category_reactivated';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly ExpenseCategoryRows $rows,
        private readonly ExpenseCategoryWriter $writer,
        private readonly AccountRows $accounts,
        private readonly ChartOfAccounts $chart,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws FinanceRefused
     * @throws AccountRefused
     */
    public function handle(ReactivateExpenseCategory $command): ExpenseCategoryView
    {
        $this->authorize->require($command->actorId, FinancePermissions::EXPENSES_CATEGORIES);

        $actorId = strtoupper($command->actorId ?? throw new LogicException('Authorization passed for a null actor.'));

        $id = ExpenseInput::categoryId($command->categoryId);

        $attempt = fn (?object $peek): ?ExpenseCategoryView => $this->tenant->get()->transaction(
            fn (): ?ExpenseCategoryView => $this->reactivate($id, $peek, $actorId),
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
    private function reactivate(string $id, ?object $peek, string $actorId): ?ExpenseCategoryView
    {
        if ($peek !== null) {
            $this->accounts->anySharedLock((string) $peek->account_id);
        }

        $row = ExpenseCategoryRefusals::live($this->rows->byIdForUpdate($id), $id);

        if ((bool) $row->is_active) {
            throw FinanceRefused::because(
                FinanceRefusal::AlreadyActive,
                'The expense category is already active.',
                'category_id',
            );
        }

        if ($peek === null || (string) $peek->account_id !== (string) $row->account_id) {
            return null;
        }

        $account = LedgerAccountCheck::postable($this->chart, (string) $row->account_id, 'account_id');
        ExpenseAccountRule::assert($account);

        if ($this->writer->setActive($id, true, $this->clock->timestamp()) !== 1) {
            throw new RuntimeException('The expense category ['.$id.'] was not switched on, though it was locked live and inactive.');
        }

        $this->audit->record(
            FinancePermissions::MODULE,
            $actorId,
            self::ACTION,
            'expense_category',
            $id,
            ['is_active' => false],
            ['code' => (string) $row->code, 'is_active' => true],
        );

        $fresh = $this->rows->byIdForUpdate($id) ?? throw new RuntimeException('The expense category ['.$id.'] vanished under its own lock.');

        return ExpenseCategoryView::fromRow($fresh);
    }
}
