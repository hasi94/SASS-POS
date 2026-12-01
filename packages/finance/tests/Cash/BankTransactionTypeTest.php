<?php

namespace Flexipos\Finance\Tests\Cash;

use Flexipos\Contracts\Finance\FinancialAccountType;
use Flexipos\Finance\Cash\BankTransactionType;
use Flexipos\Finance\Cash\MovementDirection;
use Flexipos\Finance\Exceptions\FinanceRefusal;

/*
|--------------------------------------------------------------------------
| The movement types and their account rule (T-043 plan step A1; AC-1 to
| AC-5, AC-67; D-2 to D-4)
|--------------------------------------------------------------------------
|
| No database. The seven postable types, their direction and where each may
| be posted are a closed table: every case of `FinancialAccountType` is
| judged against every type, so a new account type or a new movement type
| cannot slip in unclassified.
*/

it('holds exactly the ten movement types, in order', function () {
    expect(array_map(static fn (BankTransactionType $type): string => $type->value, BankTransactionType::cases()))->toBe([
        'transfer_out', 'transfer_in', 'deposit', 'withdrawal', 'bank_charge', 'interest', 'adjustment', 'cash_in', 'cash_out',
        'expense_payment', // T-046
    ]);
});

it('says a type is a transfer for exactly the two legs, and the expense payment is neither a transfer nor postable (T-046 AC-65, AC-69)', function () {
    $transfers = array_values(array_filter(
        BankTransactionType::cases(),
        static fn (BankTransactionType $type): bool => $type->isTransfer(),
    ));

    expect(array_map(static fn (BankTransactionType $type): string => $type->value, $transfers))->toBe(['transfer_out', 'transfer_in'])
        ->and(BankTransactionType::ExpensePayment->isTransfer())->toBeFalse()
        ->and(BankTransactionType::ExpensePayment->isPostable())->toBeFalse()
        ->and(BankTransactionType::Deposit->isTransfer())->toBeFalse();
});

it('moves the expense payment out, allows it on no account type and refuses other() for it (T-046 AC-37)', function () {
    expect(BankTransactionType::ExpensePayment->direction())->toBe(MovementDirection::Out)
        ->and(fn () => BankTransactionType::ExpensePayment->other())->toThrow(\LogicException::class, 'expense_payment');

    foreach (FinancialAccountType::cases() as $account) {
        expect(BankTransactionType::ExpensePayment->allowedOn($account))->toBeFalse($account->value)
            ->and(BankTransactionType::allowedFor($account))->not->toContain('expense_payment');
    }
});

it('says a type is postable for exactly the seven single-account types (AC-1, AC-2)', function () {
    $postable = array_values(array_filter(
        BankTransactionType::cases(),
        static fn (BankTransactionType $type): bool => $type->isPostable(),
    ));

    expect(array_map(static fn (BankTransactionType $type): string => $type->value, $postable))->toBe([
        'deposit', 'withdrawal', 'bank_charge', 'interest', 'adjustment', 'cash_in', 'cash_out',
    ])->and(BankTransactionType::TransferOut->isPostable())->toBeFalse()
        ->and(BankTransactionType::TransferIn->isPostable())->toBeFalse();
});

it('gives each type its direction, and an adjustment none (AC-4, AC-5)', function (BankTransactionType $type, ?MovementDirection $direction) {
    expect($type->direction())->toBe($direction);
})->with([
    'deposit' => [BankTransactionType::Deposit, MovementDirection::In],
    'interest' => [BankTransactionType::Interest, MovementDirection::In],
    'cash_in' => [BankTransactionType::CashIn, MovementDirection::In],
    'transfer_in' => [BankTransactionType::TransferIn, MovementDirection::In],
    'withdrawal' => [BankTransactionType::Withdrawal, MovementDirection::Out],
    'bank_charge' => [BankTransactionType::BankCharge, MovementDirection::Out],
    'cash_out' => [BankTransactionType::CashOut, MovementDirection::Out],
    'transfer_out' => [BankTransactionType::TransferOut, MovementDirection::Out],
    'expense_payment' => [BankTransactionType::ExpensePayment, MovementDirection::Out],
    'adjustment' => [BankTransactionType::Adjustment, null],
]);

it('allows each type on exactly the account types the spec names (AC-3, D-3)', function () {
    $allowed = [
        'bank' => ['adjustment', 'bank_charge', 'deposit', 'interest', 'withdrawal'],
        'cash_drawer' => ['adjustment', 'cash_in', 'cash_out'],
        'petty_cash' => ['adjustment', 'cash_in', 'cash_out'],
    ];

    foreach (FinancialAccountType::cases() as $account) {
        $names = [];

        foreach (BankTransactionType::cases() as $type) {
            if ($type->allowedOn($account)) {
                $names[] = $type->value;
            }
        }

        sort($names);

        expect($names)->toBe($allowed[$account->value] ?? [], $account->value)
            ->and(array_values(array_intersect(BankTransactionType::allowedFor($account), $names)))->toHaveCount(count($names));
    }
});

it('lists the allowed types in case order for a refusal context (AC-3)', function () {
    expect(BankTransactionType::allowedFor(FinancialAccountType::Bank))->toBe(['deposit', 'withdrawal', 'bank_charge', 'interest', 'adjustment'])
        ->and(BankTransactionType::allowedFor(FinancialAccountType::CashDrawer))->toBe(['adjustment', 'cash_in', 'cash_out'])
        ->and(BankTransactionType::allowedFor(FinancialAccountType::PettyCash))->toBe(['adjustment', 'cash_in', 'cash_out'])
        ->and(BankTransactionType::allowedFor(FinancialAccountType::Gateway))->toBe([]);
});

it('allows no type on an account type the register does not accept', function (FinancialAccountType $account) {
    foreach (BankTransactionType::cases() as $type) {
        expect($type->allowedOn($account))->toBeFalse("{$type->value} on {$account->value}");
    }
})->with([
    'credit_card' => [FinancialAccountType::CreditCard],
    'gateway' => [FinancialAccountType::Gateway],
    'wallet' => [FinancialAccountType::Wallet],
    'cheque_clearing' => [FinancialAccountType::ChequeClearing],
    'undeposited_funds' => [FinancialAccountType::UndepositedFunds],
]);

it('never allows a transfer leg through the postable rule', function () {
    foreach ([BankTransactionType::TransferOut, BankTransactionType::TransferIn] as $leg) {
        foreach (FinancialAccountType::cases() as $account) {
            expect($leg->allowedOn($account))->toBeFalse();
        }
    }
});

it('keeps other() for the two transfer legs and refuses it on any other type', function () {
    expect(BankTransactionType::TransferOut->other())->toBe(BankTransactionType::TransferIn)
        ->and(BankTransactionType::TransferIn->other())->toBe(BankTransactionType::TransferOut);

    foreach (BankTransactionType::cases() as $type) {
        if ($type->isPostable()) {
            expect(fn () => $type->other())->toThrow(\LogicException::class, $type->value);
        }
    }
});

it('adds the eight refusal codes, each unique and snake case (AC-67)', function () {
    $codes = [
        'invalid_transaction_type' => FinanceRefusal::InvalidTransactionType,
        'transaction_type_not_supported' => FinanceRefusal::TransactionTypeNotSupported,
        'transaction_type_not_allowed' => FinanceRefusal::TransactionTypeNotAllowed,
        'invalid_direction' => FinanceRefusal::InvalidDirection,
        'counter_account_mismatch' => FinanceRefusal::CounterAccountMismatch,
        'invalid_bank_transaction_id' => FinanceRefusal::InvalidBankTransactionId,
        'bank_transaction_not_found' => FinanceRefusal::BankTransactionNotFound,
        'transaction_reconciled' => FinanceRefusal::TransactionReconciled,
    ];

    foreach ($codes as $string => $case) {
        expect($case->value)->toBe($string)->and(preg_match('/\A[a-z]+(_[a-z]+)*\z/', $case->value))->toBe(1);
    }

    $all = array_map(static fn (FinanceRefusal $case): string => $case->value, FinanceRefusal::cases());

    expect(count($all))->toBe(count(array_unique($all)));
});

it('documents every new refusal code with a docblock (AC-67)', function () {
    $source = (string) file_get_contents((new \ReflectionClass(FinanceRefusal::class))->getFileName());

    foreach (['InvalidTransactionType', 'TransactionTypeNotSupported', 'TransactionTypeNotAllowed', 'InvalidDirection', 'CounterAccountMismatch', 'InvalidBankTransactionId', 'BankTransactionNotFound', 'TransactionReconciled'] as $case) {
        expect(preg_match('/\*\/\s*case '.$case.' = /', $source))->toBe(1, $case);
    }
});
