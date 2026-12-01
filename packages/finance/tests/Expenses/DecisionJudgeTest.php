<?php

namespace Flexipos\Finance\Tests\Expenses;

use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Expenses\DecisionDraft;
use Flexipos\Finance\Expenses\DecisionJudge;
use Flexipos\Finance\Expenses\ExpenseInput;
use Flexipos\Finance\Expenses\ExpenseStatus;
use LogicException;

/*
|--------------------------------------------------------------------------
| The two judgements a decision shares (T-046 plan step E2; AC-24 to AC-27,
| AC-31, D-35)
|--------------------------------------------------------------------------
|
| Pure, over hand-built rows. The self-approval rule compares the two ids after
| upper-casing both: a lower-case spelling of the recorder's id is still the
| recorder (the byte-exact permission lookup means such a spelling cannot reach
| a handler on the stand-in, so the rule is proved here, on the row). The replay
| rule is walked over every status for each of the three decisions.
*/

const DJ_RECORDER = '01HZ000000000000000000EM01';
const DJ_OTHER = '01HZ000000000000000000EM02';

/**
 * @param  array<string, mixed>  $overrides
 */
function djRow(string $status, array $overrides = []): object
{
    return (object) array_merge([
        'status' => $status, 'created_by' => DJ_RECORDER, 'rejected_reason' => null, 'cancel_reason' => null,
    ], $overrides);
}

function djRefusal(callable $call): ?FinanceRefused
{
    try {
        $call();
    } catch (FinanceRefused $refused) {
        return $refused;
    }

    return null;
}

it('refuses the recorder an approval and a rejection, in either letter case, whatever the status (AC-24)', function () {
    foreach ([ExpenseInput::APPROVE, ExpenseInput::REJECT] as $kind) {
        foreach (ExpenseStatus::cases() as $status) {
            foreach ([DJ_RECORDER, strtolower(DJ_RECORDER)] as $actor) {
                foreach ([djRow($status->value), djRow($status->value, ['created_by' => strtolower(DJ_RECORDER)])] as $row) {
                    $why = djRefusal(fn () => DecisionJudge::refuseOwn($kind, $row, $actor));

                    expect($why?->reason)->toBe(FinanceRefusal::SelfApprovalNotAllowed, "{$kind} {$status->value}")
                        ->and($why?->field)->toBe('expense_id');
                }
            }
        }
    }
});

it('lets another employee decide, and never applies the rule to a cancellation (AC-24, AC-27)', function () {
    foreach ([ExpenseInput::APPROVE, ExpenseInput::REJECT] as $kind) {
        expect(djRefusal(fn () => DecisionJudge::refuseOwn($kind, djRow('submitted'), DJ_OTHER)))->toBeNull();
    }

    expect(djRefusal(fn () => DecisionJudge::refuseOwn(ExpenseInput::CANCEL, djRow('submitted'), DJ_RECORDER)))->toBeNull()
        ->and(djRefusal(fn () => DecisionJudge::refuseOwn(ExpenseInput::CANCEL, djRow('approved'), strtolower(DJ_RECORDER))))->toBeNull();
});

it('answers an approval of an approved expense as a replay, allows it from submitted and refuses every other status (AC-25)', function () {
    $draft = new DecisionDraft('X', null);

    foreach (ExpenseStatus::cases() as $status) {
        $row = djRow($status->value);

        if ($status === ExpenseStatus::Approved) {
            expect(DecisionJudge::isReplay(ExpenseInput::APPROVE, $row, $draft))->toBeTrue();
        } elseif ($status === ExpenseStatus::Submitted) {
            expect(DecisionJudge::isReplay(ExpenseInput::APPROVE, $row, $draft))->toBeFalse();
        } else {
            $why = djRefusal(fn () => DecisionJudge::isReplay(ExpenseInput::APPROVE, $row, $draft));

            expect($why?->reason)->toBe(FinanceRefusal::InvalidExpenseStatus, $status->value)
                ->and($why?->field)->toBe('expense_id')
                ->and($why?->context)->toBe(['status' => $status->value, 'allowed' => ['submitted']]);
        }
    }
});

it('answers a rejection of a rejected expense with the same reason as a replay, and refuses another reason or any other status (AC-26)', function () {
    $draft = new DecisionDraft('X', 'Not needed');

    expect(DecisionJudge::isReplay(ExpenseInput::REJECT, djRow('rejected', ['rejected_reason' => 'Not needed']), $draft))->toBeTrue()
        ->and(DecisionJudge::isReplay(ExpenseInput::REJECT, djRow('submitted'), $draft))->toBeFalse()
        ->and(djRefusal(fn () => DecisionJudge::isReplay(ExpenseInput::REJECT, djRow('rejected', ['rejected_reason' => 'Other']), $draft))?->reason)->toBe(FinanceRefusal::InvalidExpenseStatus);

    foreach ([ExpenseStatus::Approved, ExpenseStatus::Paid, ExpenseStatus::Cancelled, ExpenseStatus::Reversed] as $status) {
        $why = djRefusal(fn () => DecisionJudge::isReplay(ExpenseInput::REJECT, djRow($status->value), $draft));

        expect($why?->context)->toBe(['status' => $status->value, 'allowed' => ['submitted']], $status->value);
    }
});

it('allows a cancellation from submitted and approved, answers a repeat with the same reason, and refuses the rest naming both allowed statuses (AC-27)', function () {
    $draft = new DecisionDraft('X', 'Withdrawn');

    expect(DecisionJudge::isReplay(ExpenseInput::CANCEL, djRow('submitted'), $draft))->toBeFalse()
        ->and(DecisionJudge::isReplay(ExpenseInput::CANCEL, djRow('approved'), $draft))->toBeFalse()
        ->and(DecisionJudge::isReplay(ExpenseInput::CANCEL, djRow('cancelled', ['cancel_reason' => 'Withdrawn']), $draft))->toBeTrue()
        ->and(djRefusal(fn () => DecisionJudge::isReplay(ExpenseInput::CANCEL, djRow('cancelled', ['cancel_reason' => 'Another']), $draft))?->reason)->toBe(FinanceRefusal::InvalidExpenseStatus);

    foreach ([ExpenseStatus::Paid, ExpenseStatus::Rejected, ExpenseStatus::Reversed] as $status) {
        $why = djRefusal(fn () => DecisionJudge::isReplay(ExpenseInput::CANCEL, djRow($status->value), $draft));

        expect($why?->context)->toBe(['status' => $status->value, 'allowed' => ['submitted', 'approved']], $status->value);
    }
});

it('never lets a replay of one decision stand for another: an approved expense is not a replayed rejection or cancellation (AC-25 to AC-27)', function () {
    $draft = new DecisionDraft('X', 'Why');

    // An approved expense cannot be rejected; it can be cancelled (a new decision), not "replayed".
    expect(djRefusal(fn () => DecisionJudge::isReplay(ExpenseInput::REJECT, djRow('approved'), $draft))?->reason)->toBe(FinanceRefusal::InvalidExpenseStatus)
        ->and(DecisionJudge::isReplay(ExpenseInput::CANCEL, djRow('approved'), $draft))->toBeFalse()
        // A rejected expense is not a replayed cancellation, and the reason it carries is not read as a cancel reason.
        ->and(djRefusal(fn () => DecisionJudge::isReplay(ExpenseInput::CANCEL, djRow('rejected', ['rejected_reason' => 'Why']), $draft))?->reason)->toBe(FinanceRefusal::InvalidExpenseStatus);
});

it('refuses a kind it does not know with a LogicException', function () {
    expect(fn () => DecisionJudge::isReplay('pay', djRow('submitted'), new DecisionDraft('X', null)))->toThrow(LogicException::class);
});
