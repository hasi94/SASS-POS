<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\RejectExpense;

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
 * Reject an expense (T-046 plan Ruling 7, AC-24, AC-26, AC-28, AC-31, AC-62).
 *
 * The same shape as {@see ApproveExpenseHandler},
 * under the same `finance.expenses.approve` key, with a **reason**: required,
 * trimmed, 1 to 500 characters (`reason_required`, `invalid_reason`), recorded
 * with the rejecter and the time, and carried in the audit row. A repeated
 * rejection with the same trimmed reason answers the replay; a different reason,
 * or any status other than `submitted`, is `invalid_expense_status` with
 * `{status, allowed}`. The recorder never rejects its own expense, judged before
 * the replay and the status (AC-24). A rejected expense is never approved, paid or
 * revived.
 */
final class RejectExpenseHandler
{
    public const ACTION = 'expense_rejected';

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
    public function handle(RejectExpense $command): ExpenseView
    {
        $this->authorize->require($command->actorId, FinancePermissions::EXPENSES_APPROVE);

        $actorId = strtoupper($command->actorId ?? throw new LogicException('Authorization passed for a null actor.'));

        $draft = ExpenseInput::forDecision(ExpenseInput::REJECT, $command->body);

        $stored = $this->expenses->byIdUnlocked($draft->expenseId) ?? throw ExpenseRefusals::notFound($draft->expenseId);

        DecisionJudge::refuseOwn(ExpenseInput::REJECT, $stored, $actorId);

        if (DecisionJudge::isReplay(ExpenseInput::REJECT, $stored, $draft)) {
            return $this->reads->viewUnlocked($draft->expenseId, true);
        }

        return $this->tenant->get()->transaction(fn (): ExpenseView => $this->reject($draft, $actorId), 2);
    }

    private function reject(DecisionDraft $draft, string $actorId): ExpenseView
    {
        $row = $this->expenses->byIdForUpdate($draft->expenseId)
            ?? throw new RuntimeException('Expense ['.$draft->expenseId.'] vanished between its look-up and its lock, and no expense is ever deleted.');

        if (DecisionJudge::isReplay(ExpenseInput::REJECT, $row, $draft)) {
            return $this->reads->viewUnlocked($draft->expenseId, true);
        }

        $reason = (string) $draft->reason;

        if ($this->writer->reject($draft->expenseId, $actorId, $reason, $this->clock->timestamp()) !== 1) {
            throw new RuntimeException('Expense ['.$draft->expenseId.'] was not rejected by its compare-and-set, though it was locked submitted.');
        }

        $this->audit->record(
            FinancePermissions::MODULE,
            $actorId,
            self::ACTION,
            'expense',
            $draft->expenseId,
            ['status' => ExpenseStatus::Submitted->value],
            ['status' => ExpenseStatus::Rejected->value, 'reason' => $reason],
        );

        return $this->reads->viewUnlocked($draft->expenseId, false);
    }
}
