<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\CancelExpense;

use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Expenses\DecisionDraft;
use Flexipos\Finance\Expenses\DecisionJudge;
use Flexipos\Finance\Expenses\ExpenseInput;
use Flexipos\Finance\Expenses\ExpenseReads;
use Flexipos\Finance\Expenses\ExpenseRefusals;
use Flexipos\Finance\Expenses\ExpenseRows;
use Flexipos\Finance\Expenses\ExpenseStatus;
use Flexipos\Finance\Expenses\ExpenseView;
use Flexipos\Finance\Expenses\ExpenseWriter;
use Flexipos\Finance\Features\ApproveExpense\ApproveExpenseHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Support\Authorize;
use Flexipos\Finance\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use LogicException;
use RuntimeException;

/**
 * Cancel an expense (T-046 plan Ruling 7, AC-27 to AC-29, AC-31, AC-62).
 *
 * The same shape as {@see ApproveExpenseHandler},
 * under the `finance.expenses.cancel` key, with a **reason** (required, trimmed,
 * 1 to 500 characters). An expense in `submitted` or `approved` may be cancelled
 * by anyone holding the key, **the recorder included**: no actor rule applies, so
 * the self-approval refusal is never made here. A `paid` expense is refused
 * `invalid_expense_status` (it is corrected by reversing its payment), and so are
 * `rejected`, `cancelled` with another reason, and `reversed`, all with `allowed`
 * listing `submitted` and `approved`. A repeated cancellation with the same
 * trimmed reason answers the replay. A cancelled expense is never revived and can
 * never be paid.
 *
 * The flip names the status the locked row was read in, so a cancellation racing
 * a payment (which takes the same row for update) leaves exactly one winner.
 */
final class CancelExpenseHandler
{
    public const ACTION = 'expense_cancelled';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly ExpenseRows $expenses,
        private readonly ExpenseWriter $writer,
        private readonly ExpenseReads $reads,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws FinanceRefused
     */
    public function handle(CancelExpense $command): ExpenseView
    {
        $this->authorize->require($command->actorId, FinancePermissions::EXPENSES_CANCEL);

        $actorId = strtoupper($command->actorId ?? throw new LogicException('Authorization passed for a null actor.'));

        $draft = ExpenseInput::forDecision(ExpenseInput::CANCEL, $command->body);

        $stored = $this->expenses->byIdUnlocked($draft->expenseId) ?? throw ExpenseRefusals::notFound($draft->expenseId);

        if (DecisionJudge::isReplay(ExpenseInput::CANCEL, $stored, $draft)) {
            return $this->reads->viewUnlocked($draft->expenseId, true);
        }

        return $this->tenant->get()->transaction(fn (): ExpenseView => $this->cancel($draft, $actorId), 2);
    }

    private function cancel(DecisionDraft $draft, string $actorId): ExpenseView
    {
        $row = $this->expenses->byIdForUpdate($draft->expenseId)
            ?? throw new RuntimeException('Expense ['.$draft->expenseId.'] vanished between its look-up and its lock, and no expense is ever deleted.');

        if (DecisionJudge::isReplay(ExpenseInput::CANCEL, $row, $draft)) {
            return $this->reads->viewUnlocked($draft->expenseId, true);
        }

        $from = ExpenseStatus::from((string) $row->status);
        $reason = (string) $draft->reason;

        if ($this->writer->cancel($draft->expenseId, $from, $actorId, $reason, $this->clock->timestamp()) !== 1) {
            throw new RuntimeException('Expense ['.$draft->expenseId.'] was not cancelled by its compare-and-set, though it was locked '.$from->value.'.');
        }

        $this->audit->record(
            FinancePermissions::MODULE,
            $actorId,
            self::ACTION,
            'expense',
            $draft->expenseId,
            ['status' => $from->value],
            ['status' => ExpenseStatus::Cancelled->value, 'reason' => $reason],
        );

        return $this->reads->viewUnlocked($draft->expenseId, false);
    }
}
