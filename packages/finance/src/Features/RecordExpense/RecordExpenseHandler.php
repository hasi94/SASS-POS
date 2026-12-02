<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\RecordExpense;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Contracts\Organization\BranchDirectory;
use Flexipos\Contracts\Organization\BranchState;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Expenses\ExpenseCategoryRows;
use Flexipos\Finance\Expenses\ExpenseDraft;
use Flexipos\Finance\Expenses\ExpenseInput;
use Flexipos\Finance\Expenses\ExpenseReads;
use Flexipos\Finance\Expenses\ExpenseRecord;
use Flexipos\Finance\Expenses\ExpenseRows;
use Flexipos\Finance\Expenses\ExpenseStatus;
use Flexipos\Finance\Expenses\ExpenseView;
use Flexipos\Finance\Expenses\ExpenseWriter;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Support\Authorize;
use Flexipos\Finance\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Database\UniqueConstraintViolationException;
use LogicException;

/**
 * Record an expense (T-046 plan Ruling 6, AC-11 to AC-22, AC-62).
 *
 * **Order** (D-23, AC-19): `finance.expenses.record` first, then the actor, then
 * the pure checks of {@see ExpenseInput::forRecord()} in request order, which
 * issue no statement; then the **replay look-up**, outside any transaction; then
 * one transaction, in which: the category row is read under a shared lock (L1,
 * Ruling 11), which a category update or delete must wait for, so the category
 * cannot change under a recording; then the look-up is made **again**, a plain
 * read, the first consistent read of the transaction (lesson 1: a same-id loser
 * whose winner committed while it waited is answered before any category check,
 * even if the category was deactivated after the winner); then the category's
 * existence, liveness and activity, the branch's existence, the insert and the
 * audit row.
 *
 * **A replay** (an expense with this id already stored, the payload equal at
 * category, branch, date, amount, reference and description) answers the stored
 * expense in its present state with `replayed = true`, writes nothing, and runs
 * neither the category nor the branch check, so it still succeeds after the
 * category was deactivated or the branch removed (AC-20). A different payload
 * under the same id is `idempotency_conflict` naming `expense_id` (AC-21). Two
 * requests of equal content under two ids are two expenses.
 *
 * **The primary key is the backstop** behind both looks: a duplicate-key error is
 * caught outside the transaction (already rolled back), the expense is read
 * again, and the winner is answered; a violation no stored expense explains is
 * rethrown rather than guessed at (AC-22).
 *
 * Nothing is posted: no entry, no movement, no payment, no number (AC-11, AC-30).
 */
final class RecordExpenseHandler
{
    public const ACTION = 'expense_recorded';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly ExpenseRows $expenses,
        private readonly ExpenseCategoryRows $categories,
        private readonly ExpenseWriter $writer,
        private readonly ExpenseReads $reads,
        private readonly BranchDirectory $branches,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws FinanceRefused
     */
    public function handle(RecordExpense $command): ExpenseView
    {
        $this->authorize->require($command->actorId, FinancePermissions::EXPENSES_RECORD);

        $actorId = strtoupper($command->actorId ?? throw new LogicException('Authorization passed for a null actor.'));

        $draft = ExpenseInput::forRecord($command->body);

        $stored = $this->expenses->byIdUnlocked($draft->expenseId);

        if ($stored !== null) {
            return $this->answer($stored, $draft);
        }

        try {
            return $this->tenant->get()->transaction(fn (): ExpenseView => $this->record($draft, $actorId), 2);
        } catch (UniqueConstraintViolationException $violation) {
            $winner = $this->expenses->byIdUnlocked($draft->expenseId);

            if ($winner === null) {
                throw $violation;
            }

            return $this->answer($winner, $draft);
        }
    }

    private function record(ExpenseDraft $draft, string $actorId): ExpenseView
    {
        $category = $this->categories->byIdSharedLock($draft->categoryId);

        $winner = $this->expenses->byIdUnlocked($draft->expenseId);

        if ($winner !== null) {
            return $this->answer($winner, $draft);
        }

        $this->assertCategoryUsable($category, $draft->categoryId);
        $this->assertBranchKnown($draft->branchId);

        $now = $this->clock->timestamp();

        $this->writer->insert([
            'id' => $draft->expenseId,
            'category_id' => $draft->categoryId,
            'branch_id' => $draft->branchId,
            'expense_date' => $draft->expenseDate,
            'amount' => $draft->amountStored(),
            'reference' => $draft->reference,
            'description' => $draft->description,
            'status' => ExpenseStatus::Submitted->value,
            'created_by' => $actorId,
            'approved_by' => null,
            'approved_at' => null,
            'rejected_by' => null,
            'rejected_at' => null,
            'rejected_reason' => null,
            'cancelled_by' => null,
            'cancelled_at' => null,
            'cancel_reason' => null,
            'posted_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // The description is free text and is never audited (AC-62).
        $this->audit->record(
            FinancePermissions::MODULE,
            $actorId,
            self::ACTION,
            'expense',
            $draft->expenseId,
            null,
            [
                'category_id' => $draft->categoryId,
                'branch_id' => $draft->branchId,
                'expense_date' => $draft->expenseDate,
                'amount' => $draft->amountStored(),
                'reference' => $draft->reference,
            ],
        );

        return $this->reads->viewUnlocked($draft->expenseId, false);
    }

    /**
     * The stored expense as the answer to a request with its id: the present view
     * when the payload is the same, `idempotency_conflict` when it is not.
     */
    private function answer(object $stored, ExpenseDraft $draft): ExpenseView
    {
        if (! ExpenseRecord::recordMatches($stored, $draft)) {
            throw FinanceRefused::because(
                FinanceRefusal::IdempotencyConflict,
                'An expense with this id exists with a different payload.',
                'expense_id',
                ['expense_id' => $draft->expenseId],
            );
        }

        return $this->reads->viewUnlocked($draft->expenseId, true);
    }

    /**
     * The category must exist, be live and be active (AC-13). Judged on the row
     * read under the shared lock, and after the replay look-up.
     *
     * @throws FinanceRefused
     */
    private function assertCategoryUsable(?object $category, string $id): void
    {
        $refusal = match (true) {
            $category === null => [FinanceRefusal::ExpenseCategoryNotFound, 'There is no expense category with that id.'],
            $category->deleted_at !== null => [FinanceRefusal::ExpenseCategoryNotLive, 'The expense category has been deleted.'],
            ! (bool) $category->is_active => [FinanceRefusal::ExpenseCategoryInactive, 'The expense category is inactive and takes no new expense.'],
            default => null,
        };

        if ($refusal !== null) {
            throw FinanceRefused::because($refusal[0], $refusal[1], 'category_id', ['category_id' => $id]);
        }
    }

    /**
     * An inactive branch is live and accepted; an unknown or soft-deleted one is
     * not (AC-14).
     *
     * @throws FinanceRefused
     */
    private function assertBranchKnown(string $branchId): void
    {
        if ($this->branches->state($branchId) !== BranchState::Unknown) {
            return;
        }

        throw FinanceRefused::because(
            FinanceRefusal::UnknownReference,
            'There is no live branch with that id.',
            'branch_id',
        );
    }
}
