<?php

namespace Flexipos\Finance\Tests\Cash;

use Flexipos\Contracts\Finance\AccountSnapshot;
use Flexipos\Contracts\Finance\AccountSubtype;
use Flexipos\Contracts\Finance\AccountType;
use Flexipos\Contracts\Finance\ControlType;
use Flexipos\Finance\Cash\BankTransactionType;
use Flexipos\Finance\Cash\CounterAccountRule;
use Flexipos\Finance\Cash\MovementDirection;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;

/*
|--------------------------------------------------------------------------
| The counter account rule (T-043 plan step A1; AC-14 to AC-18, D-5, D-6)
|--------------------------------------------------------------------------
|
| Pure, over hand-built account snapshots. The closed table is walked from
| both ends: every allowed pair is accepted for its rows, and every other
| (type, subtype) pair, with a null subtype included, is refused for every
| row. The control-type rule is judged on an otherwise allowed pair.
*/

const CAR_ID = '01HZ0000000000000000000051';

function carAccount(AccountType $type, ?AccountSubtype $subtype, ControlType $control = ControlType::None): AccountSnapshot
{
    return new AccountSnapshot(CAR_ID, '9999', 'Counter', $type, $subtype, $type->normalBalance(), true, true, $control);
}

function carLabel(AccountType $type, ?AccountSubtype $subtype): string
{
    return $type->value.'/'.($subtype === null ? 'null' : $subtype->value);
}

function carRefusal(BankTransactionType $type, MovementDirection $direction, AccountSnapshot $account): ?FinanceRefused
{
    try {
        CounterAccountRule::assert($type, $direction, $account);
    } catch (FinanceRefused $refused) {
        return $refused;
    }

    return null;
}

/**
 * The eight rows of the spec's table: the type, the direction and the pairs it allows.
 *
 * @return array<string, array{0: BankTransactionType, 1: MovementDirection, 2: list<array{0: AccountType, 1: AccountSubtype}>}>
 */
function carRows(): array
{
    $owner = [
        [AccountType::Equity, AccountSubtype::Capital],
        [AccountType::Liability, AccountSubtype::CurrentLiability],
        [AccountType::Liability, AccountSubtype::LongTermLiability],
    ];
    $income = [[AccountType::Revenue, AccountSubtype::OtherIncome]];
    $expense = [[AccountType::Expense, AccountSubtype::OperatingExpense], [AccountType::Expense, AccountSubtype::OtherExpense]];

    return [
        'deposit' => [BankTransactionType::Deposit, MovementDirection::In, $owner],
        'withdrawal' => [BankTransactionType::Withdrawal, MovementDirection::Out, $owner],
        'cash_in' => [BankTransactionType::CashIn, MovementDirection::In, $owner],
        'cash_out' => [BankTransactionType::CashOut, MovementDirection::Out, $owner],
        'interest' => [BankTransactionType::Interest, MovementDirection::In, $income],
        'bank_charge' => [BankTransactionType::BankCharge, MovementDirection::Out, $expense],
        'adjustment in' => [BankTransactionType::Adjustment, MovementDirection::In, $income],
        'adjustment out' => [BankTransactionType::Adjustment, MovementDirection::Out, $expense],
    ];
}

/**
 * Every (type, subtype) pair the chart can hold, plus a null subtype for each type.
 *
 * @return list<array{0: AccountType, 1: ?AccountSubtype}>
 */
function carEveryPair(): array
{
    $pairs = [];

    foreach (AccountType::cases() as $accountType) {
        $pairs[] = [$accountType, null];

        foreach ($accountType->subtypes() as $subtype) {
            $pairs[] = [$accountType, $subtype];
        }
    }

    return $pairs;
}

it('accepts every allowed pair for each of the eight rows (AC-15)', function () {
    foreach (carRows() as $name => [$type, $direction, $allowed]) {
        foreach ($allowed as [$accountType, $subtype]) {
            expect(carRefusal($type, $direction, carAccount($accountType, $subtype)))->toBeNull("{$name}: {$accountType->value}/{$subtype->value}");
        }
    }
});

it('refuses every other type and subtype pair for each row, a null subtype included (AC-15)', function () {
    foreach (carRows() as $name => [$type, $direction, $allowed]) {
        $refused = 0;

        foreach (carEveryPair() as [$accountType, $subtype]) {
            $isAllowed = false;

            foreach ($allowed as [$allowedType, $allowedSubtype]) {
                $isAllowed = $isAllowed || ($allowedType === $accountType && $allowedSubtype === $subtype);
            }

            if ($isAllowed) {
                continue;
            }

            $why = carRefusal($type, $direction, carAccount($accountType, $subtype));

            expect($why?->reason)->toBe(FinanceRefusal::CounterAccountMismatch, "{$name}: ".carLabel($accountType, $subtype))
                ->and($why?->field)->toBe('counter_account_id');

            $refused++;
        }

        expect($refused)->toBeGreaterThanOrEqual(20, $name);
    }
});

it('refuses every control type other than none, even on an allowed pair (AC-16)', function () {
    foreach (carRows() as $name => [$type, $direction, $allowed]) {
        [$accountType, $subtype] = $allowed[0];

        foreach (ControlType::cases() as $control) {
            if ($control === ControlType::None) {
                continue;
            }

            $why = carRefusal($type, $direction, carAccount($accountType, $subtype, $control));

            expect($why?->reason)->toBe(FinanceRefusal::CounterAccountMismatch, "{$name} on {$control->value}")
                ->and($why?->context['control_type'] ?? null)->toBe($control->value);
        }
    }
});

it('refuses an asset of any subtype and says it is a transfer (AC-17)', function () {
    foreach (carRows() as $name => [$type, $direction]) {
        foreach (AccountType::Asset->subtypes() as $subtype) {
            $why = carRefusal($type, $direction, carAccount(AccountType::Asset, $subtype));

            expect($why?->reason)->toBe(FinanceRefusal::CounterAccountMismatch, "{$name}: asset/{$subtype->value}")
                ->and($why?->getMessage())->toContain('transfer');
        }
    }

    // A cash or bank control account is both an asset and a control account: the transfer wording still applies.
    $control = carRefusal(BankTransactionType::Deposit, MovementDirection::In, carAccount(AccountType::Asset, AccountSubtype::Bank, ControlType::Bank));

    expect($control?->getMessage())->toContain('transfer');
});

it('carries the account\'s own values and the allowed pairs as the context (AC-15)', function () {
    $why = carRefusal(BankTransactionType::BankCharge, MovementDirection::Out, carAccount(AccountType::Revenue, AccountSubtype::Sales));

    expect($why?->context)->toBe([
        'type' => 'revenue',
        'subtype' => 'sales',
        'control_type' => 'none',
        'allowed' => [
            ['type' => 'expense', 'subtype' => 'operating_expense'],
            ['type' => 'expense', 'subtype' => 'other_expense'],
        ],
    ]);

    $none = carRefusal(BankTransactionType::Interest, MovementDirection::In, carAccount(AccountType::Equity, null));

    expect($none?->context['subtype'])->toBeNull();
});

it('names the field it is given', function () {
    $thrown = null;

    try {
        CounterAccountRule::assert(BankTransactionType::Deposit, MovementDirection::In, carAccount(AccountType::Revenue, AccountSubtype::Sales), 'other_field');
    } catch (FinanceRefused $refused) {
        $thrown = $refused;
    }

    expect($thrown?->field)->toBe('other_field');
});

it('has no rule for a transfer leg, which is never posted against a counter account', function () {
    foreach ([BankTransactionType::TransferOut, BankTransactionType::TransferIn] as $leg) {
        expect(fn () => CounterAccountRule::assert($leg, MovementDirection::In, carAccount(AccountType::Equity, AccountSubtype::Capital)))
            ->toThrow(\LogicException::class);
    }
});
