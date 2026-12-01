<?php

declare(strict_types=1);

namespace Flexipos\Finance\Expenses;

use Flexipos\Finance\Exceptions\FinanceRefused;
use LogicException;

/**
 * The two judgements an approval, a rejection and a cancellation share (T-046
 * plan Ruling 7; AC-24 to AC-27, AC-31, D-35).
 *
 * Pure: it judges a stored expense row and a draft, and asks the database for
 * nothing. A handler calls it **twice**, on the row read outside any lock and
 * again on the row read under its lock, in the same order both times (the
 * replay, then the status), which is what lets a lost race be answered from the
 * winner's row (AC-29).
 *
 * - {@see self::refuseOwn()}: an approval or a rejection by the employee who
 *   recorded the expense is `self_approval_not_allowed`, whatever the status,
 *   comparing the two ids after upper-casing both (AC-24). It is judged before
 *   the replay, so the recorder cannot learn an expense's state from the answer.
 * - {@see self::isReplay()}: the same decision is answered, not refused. An
 *   approval of an `approved` expense; a rejection of a `rejected` one with the
 *   same trimmed reason; a cancellation of a `cancelled` one with the same
 *   trimmed reason. Any other status the operation does not allow is
 *   `invalid_expense_status` with `{status, allowed}`.
 */
final class DecisionJudge
{
    private function __construct() {}

    /**
     * @throws FinanceRefused self_approval_not_allowed
     */
    public static function refuseOwn(string $kind, object $row, string $actorId): void
    {
        if ($kind === ExpenseInput::CANCEL) {
            return;
        }

        if (strtoupper($actorId) === strtoupper((string) $row->created_by)) {
            throw ExpenseRefusals::selfApproval();
        }
    }

    /**
     * Whether the request repeats a decision that was already made (answer the
     * stored expense), or may go on to make it (false); anything else is refused.
     *
     * @throws FinanceRefused invalid_expense_status
     * @throws LogicException for a kind this class does not know
     */
    public static function isReplay(string $kind, object $row, DecisionDraft $draft): bool
    {
        $status = ExpenseStatus::from((string) $row->status);

        $allowed = match ($kind) {
            ExpenseInput::APPROVE, ExpenseInput::REJECT => [ExpenseStatus::Submitted],
            ExpenseInput::CANCEL => [ExpenseStatus::Submitted, ExpenseStatus::Approved],
            default => throw new LogicException("[{$kind}] is not a decision."),
        };

        $same = match ($kind) {
            ExpenseInput::APPROVE => $status === ExpenseStatus::Approved,
            ExpenseInput::REJECT => $status === ExpenseStatus::Rejected && (string) $row->rejected_reason === $draft->reason,
            default => $status === ExpenseStatus::Cancelled && (string) $row->cancel_reason === $draft->reason,
        };

        if ($same) {
            return true;
        }

        if (in_array($status, $allowed, true)) {
            return false;
        }

        throw ExpenseRefusals::invalidStatus($status, $allowed);
    }
}
