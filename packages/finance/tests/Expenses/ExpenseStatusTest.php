<?php

namespace Flexipos\Finance\Tests\Expenses;

use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Expenses\ExpensePaymentStatus;
use Flexipos\Finance\Expenses\ExpenseStatus;
use ReflectionClass;

/*
|--------------------------------------------------------------------------
| The expense statuses, their transitions and the eleven new refusal codes
| (T-046 plan step B1; AC-68, Ruling 3, spec section C)
|--------------------------------------------------------------------------
|
| No database. The lifecycle is a closed table: all thirty-six ordered pairs of
| statuses are judged against the six transitions the spec names, so a new
| status or a new transition cannot slip in unclassified.
*/

it('holds exactly the six expense statuses, in order', function () {
    expect(array_map(static fn (ExpenseStatus $status): string => $status->value, ExpenseStatus::cases()))->toBe([
        'submitted', 'approved', 'rejected', 'paid', 'cancelled', 'reversed',
    ]);
});

it('holds exactly the two payment statuses, in order', function () {
    expect(array_map(static fn (ExpensePaymentStatus $status): string => $status->value, ExpensePaymentStatus::cases()))->toBe([
        'paid', 'cancelled',
    ]);
});

it('allows exactly the six transitions of the lifecycle, over all thirty-six ordered pairs (AC-23 to AC-29, AC-49)', function () {
    $allowed = [
        'submitted>approved', 'submitted>rejected', 'submitted>cancelled',
        'approved>paid', 'approved>cancelled',
        'paid>reversed',
    ];

    $found = [];
    $pairs = 0;

    foreach (ExpenseStatus::cases() as $from) {
        foreach (ExpenseStatus::cases() as $to) {
            $pairs++;

            if ($from->canBecome($to)) {
                $found[] = $from->value.'>'.$to->value;
            }
        }
    }

    expect($pairs)->toBe(36)
        ->and($found)->toBe($allowed);
});

it('never lets a status become itself, and leaves the three final statuses with no way out', function () {
    foreach (ExpenseStatus::cases() as $status) {
        expect($status->canBecome($status))->toBeFalse($status->value);
    }

    foreach ([ExpenseStatus::Rejected, ExpenseStatus::Cancelled, ExpenseStatus::Reversed] as $final) {
        foreach (ExpenseStatus::cases() as $to) {
            expect($final->canBecome($to))->toBeFalse($final->value.'>'.$to->value);
        }
    }
});

it('adds the eleven refusal codes of AC-68, each unique, snake case and with its string', function () {
    $codes = [
        'invalid_expense_id' => FinanceRefusal::InvalidExpenseId,
        'expense_not_found' => FinanceRefusal::ExpenseNotFound,
        'invalid_expense_payment_id' => FinanceRefusal::InvalidExpensePaymentId,
        'expense_payment_not_found' => FinanceRefusal::ExpensePaymentNotFound,
        'invalid_expense_status' => FinanceRefusal::InvalidExpenseStatus,
        'self_approval_not_allowed' => FinanceRefusal::SelfApprovalNotAllowed,
        'expense_category_not_found' => FinanceRefusal::ExpenseCategoryNotFound,
        'expense_category_not_live' => FinanceRefusal::ExpenseCategoryNotLive,
        'expense_category_inactive' => FinanceRefusal::ExpenseCategoryInactive,
        'expense_account_mismatch' => FinanceRefusal::ExpenseAccountMismatch,
        'category_has_expenses' => FinanceRefusal::CategoryHasExpenses,
    ];

    expect($codes)->toHaveCount(11);

    foreach ($codes as $string => $case) {
        expect($case->value)->toBe($string)->and(preg_match('/\A[a-z]+(_[a-z]+)*\z/', $case->value))->toBe(1);
    }

    $all = array_map(static fn (FinanceRefusal $case): string => $case->value, FinanceRefusal::cases());

    expect(count($all))->toBe(count(array_unique($all)));
});

it('keeps every reused code AC-68 names, with the string its earlier task gave it', function () {
    $reused = [
        'insufficient_balance' => FinanceRefusal::InsufficientBalance,
        'idempotency_conflict' => FinanceRefusal::IdempotencyConflict,
        'already_reversed' => FinanceRefusal::AlreadyReversed,
        'reason_required' => FinanceRefusal::ReasonRequired,
        'invalid_reason' => FinanceRefusal::InvalidReason,
        'reversal_owned_by_source' => FinanceRefusal::ReversalOwnedBySource,
        'transaction_reconciled' => FinanceRefusal::TransactionReconciled,
        'unknown_field' => FinanceRefusal::UnknownField,
        'invalid_amount' => FinanceRefusal::InvalidAmount,
        'amount_not_positive' => FinanceRefusal::AmountNotPositive,
        'invalid_date' => FinanceRefusal::InvalidDate,
        'invalid_code' => FinanceRefusal::InvalidCode,
        'code_in_use' => FinanceRefusal::CodeInUse,
        'field_immutable' => FinanceRefusal::FieldImmutable,
        'not_updatable_here' => FinanceRefusal::NotUpdatableHere,
        'already_active' => FinanceRefusal::AlreadyActive,
        'already_inactive' => FinanceRefusal::AlreadyInactive,
        'invalid_branch' => FinanceRefusal::InvalidBranch,
        'unknown_reference' => FinanceRefusal::UnknownReference,
        'financial_account_not_found' => FinanceRefusal::FinancialAccountNotFound,
        'financial_account_not_live' => FinanceRefusal::FinancialAccountNotLive,
        'financial_account_inactive' => FinanceRefusal::FinancialAccountInactive,
    ];

    foreach ($reused as $string => $case) {
        expect($case->value)->toBe($string);
    }
});

it('documents every new refusal code with a docblock (AC-68)', function () {
    $source = (string) file_get_contents((new ReflectionClass(FinanceRefusal::class))->getFileName());

    foreach ([
        'InvalidExpenseId', 'ExpenseNotFound', 'InvalidExpensePaymentId', 'ExpensePaymentNotFound', 'InvalidExpenseStatus',
        'SelfApprovalNotAllowed', 'ExpenseCategoryNotFound', 'ExpenseCategoryNotLive', 'ExpenseCategoryInactive',
        'ExpenseAccountMismatch', 'CategoryHasExpenses',
    ] as $case) {
        expect(preg_match('/\*\/\s*case '.$case.' = /', $source))->toBe(1, $case);
    }
});
