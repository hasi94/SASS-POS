<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\ApproveExpense;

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
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Support\Authorize;
use Flexipos\Finance\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use LogicException;
use RuntimeException;

/**
 * Approve an expense (T-046 plan Ruling 7, AC-23 to AC-26, AC-28, AC-31, AC-62).
 *
 * **Order** (D-23, AC-31): `finance.expenses.approve` first, then the actor, then
 * the pure checks of {@see ExpenseInput::forDecision()} (unknown keys, then the
 * expense id); then the expense is read **outside any lock**: unknown is
 * `expense_not_found`; then the self-approval rule (the recorder never approves,
 * whatever the status, before any replay answer); then the replay (an expense
 * already `approved` is answered with `replayed = true`, writing nothing); then
 * the status (`invalid_expense_status` with `{status, allowed}`, safe to refuse
 * outside the transaction because a status only moves forward, D-35). Then one
 * transaction, in which the row is read **under its lock** and the replay and the
 * status are judged again, in the same order, so a lost race is answered from the
 * winner's row (AC-29). The flip is a compare-and-set that must change exactly one
 * row, else a `RuntimeException` rolls everything back.
 *
 * A decision locks the expense row and nothing else (Ruling 11). Nothing is posted:
 * no entry, no movement, no payment (AC-23, AC-30).
 */
final class ApproveExpenseHandler
{
    public const ACTION = 'expense_approved';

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
    public function handle(ApproveExpense $command): ExpenseView
    {
        $this->authorize->require($command->actorId, FinancePermissions::EXPENSES_APPROVE);

        $actorId = strtoupper($command->actorId ?? throw new LogicException('Authorization passed for a null actor.'));

        $draft = ExpenseInput::forDecision(ExpenseInput::APPROVE, $command->body);

        $stored = $this->expenses->byIdUnlocked($draft->expenseId) ?? throw ExpenseRefusals::notFound($draft->expenseId);

        DecisionJudge::refuseOwn(ExpenseInput::APPROVE, $stored, $actorId);

        if (DecisionJudge::isReplay(ExpenseInput::APPROVE, $stored, $draft)) {
            return $this->reads->viewUnlocked($draft->expenseId, true);
        }

        return $this->tenant->get()->transaction(fn (): ExpenseView => $this->approve($draft, $actorId), 2);
    }

    private function approve(DecisionDraft $draft, string $actorId): ExpenseView
    {
        $row = $this->expenses->byIdForUpdate($draft->expenseId)
            ?? throw new RuntimeException('Expense ['.$draft->expenseId.'] vanished between its look-up and its lock, and no expense is ever deleted.');

        if (DecisionJudge::isReplay(ExpenseInput::APPROVE, $row, $draft)) {
            return $this->reads->viewUnlocked($draft->expenseId, true);
        }

        if ($this->writer->approve($draft->expenseId, $actorId, $this->clock->timestamp()) !== 1) {
            throw new RuntimeException('Expense ['.$draft->expenseId.'] was not approved by its compare-and-set, though it was locked submitted.');
        }

        $this->audit->record(
            FinancePermissions::MODULE,
            $actorId,
            self::ACTION,
            'expense',
            $draft->expenseId,
            ['status' => ExpenseStatus::Submitted->value],
            ['status' => ExpenseStatus::Approved->value],
        );

        return $this->reads->viewUnlocked($draft->expenseId, false);
    }
}
