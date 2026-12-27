<?php

namespace Flexipos\Finance\Tests\Expenses;

use Flexipos\Contracts\Finance\AccountSnapshot;
use Flexipos\Contracts\Finance\AccountSubtype;
use Flexipos\Contracts\Finance\AccountType;
use Flexipos\Contracts\Finance\ControlType;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Expenses\ExpenseAccountRule;

/*
|--------------------------------------------------------------------------
| Which ledger account an expense category may map (T-046 plan step B1;
| AC-4, Ruling 4)
|--------------------------------------------------------------------------
|
| Pure, over hand-built account snapshots. The rule compares three things on
| their own, the type, the subtype and the control type, and a rule comparing
| only the subtype must fail here (the T-043 C04 lesson): a row that is an
| asset carrying an allowed subtype name is refused, and an AP-controlled
| operating expense is refused.
*/

const EAR_ID = '01HZ0000000000000000000061';

function earAccount(AccountType $type, ?AccountSubtype $subtype, ControlType $control = ControlType::None): AccountSnapshot
{
    return new AccountSnapshot(EAR_ID, '6100', 'Rent', $type, $subtype, $type->normalBalance(), true, true, $control);
}

function earRefusal(AccountSnapshot $account, string $field = 'account_id'): ?FinanceRefused
{
    try {
        ExpenseAccountRule::assert($account, $field);
    } catch (FinanceRefused $refused) {
        return $refused;
    }

    return null;
}

/**
 * Every (type, subtype) pair the chart can hold, a null subtype for each type, plus every
 * type carrying every subtype name, so a rule that compares one of the three alone is caught.
 *
 * @return list<array{0: AccountType, 1: ?AccountSubtype}>
 */
function earEveryPair(): array
{
    $pairs = [];

    foreach (AccountType::cases() as $type) {
        $pairs[] = [$type, null];

        foreach (AccountSubtype::cases() as $subtype) {
            $pairs[] = [$type, $subtype];
        }
    }

    return $pairs;
}

function earLabel(AccountType $type, ?AccountSubtype $subtype): string
{
    return $type->value.'/'.($subtype === null ? 'null' : $subtype->value);
}

it('accepts an expense account of the operating and of the other subtype with control type none (AC-4)', function () {
    expect(earRefusal(earAccount(AccountType::Expense, AccountSubtype::OperatingExpense)))->toBeNull()
        ->and(earRefusal(earAccount(AccountType::Expense, AccountSubtype::OtherExpense)))->toBeNull();
});

it('refuses every other type and subtype pair, a null subtype and a wrong-type row carrying an allowed subtype name included (AC-4)', function () {
    $refused = 0;

    foreach (earEveryPair() as [$type, $subtype]) {
        $allowed = $type === AccountType::Expense
            && ($subtype === AccountSubtype::OperatingExpense || $subtype === AccountSubtype::OtherExpense);

        if ($allowed) {
            continue;
        }

        $why = earRefusal(earAccount($type, $subtype));

        expect($why?->reason)->toBe(FinanceRefusal::ExpenseAccountMismatch, earLabel($type, $subtype))
            ->and($why?->field)->toBe('account_id');

        $refused++;
    }

    // 5 types x (1 null + 18 subtypes) = 95 pairs, two of them allowed.
    expect($refused)->toBe(93);
});

it('refuses a cost-of-goods, a payroll expense, an asset and a revenue account by name (AC-4, D-4)', function (AccountType $type, AccountSubtype $subtype) {
    $why = earRefusal(earAccount($type, $subtype));

    expect($why?->reason)->toBe(FinanceRefusal::ExpenseAccountMismatch);
})->with([
    'cogs' => [AccountType::Expense, AccountSubtype::Cogs],
    'payroll expense' => [AccountType::Expense, AccountSubtype::PayrollExpense],
    'cash asset' => [AccountType::Asset, AccountSubtype::Cash],
    'sales revenue' => [AccountType::Revenue, AccountSubtype::Sales],
    'capital equity' => [AccountType::Equity, AccountSubtype::Capital],
    'asset carrying the operating subtype name' => [AccountType::Asset, AccountSubtype::OperatingExpense],
    'revenue carrying the other subtype name' => [AccountType::Revenue, AccountSubtype::OtherExpense],
]);

it('refuses every control type other than none on an allowed pair (AC-4)', function () {
    foreach ([AccountSubtype::OperatingExpense, AccountSubtype::OtherExpense] as $subtype) {
        foreach (ControlType::cases() as $control) {
            if ($control === ControlType::None) {
                continue;
            }

            $why = earRefusal(earAccount(AccountType::Expense, $subtype, $control));

            expect($why?->reason)->toBe(FinanceRefusal::ExpenseAccountMismatch, $subtype->value.'/'.$control->value)
                ->and($why?->context['control_type'] ?? null)->toBe($control->value);
        }
    }

    // Anti-vacuity: the same two accounts with control type none are accepted.
    expect(earRefusal(earAccount(AccountType::Expense, AccountSubtype::OperatingExpense)))->toBeNull();
});

it('names the account\'s own type, subtype and control type and the two allowed pairs in the context (AC-4)', function () {
    $why = earRefusal(earAccount(AccountType::Asset, AccountSubtype::Cash, ControlType::Cash));

    expect($why?->context)->toBe([
        'type' => 'asset',
        'subtype' => 'cash',
        'control_type' => 'cash',
        'allowed' => [
            ['type' => 'expense', 'subtype' => 'operating_expense'],
            ['type' => 'expense', 'subtype' => 'other_expense'],
        ],
    ]);

    $none = earRefusal(earAccount(AccountType::Expense, null));
    $context = $none->context ?? [];

    // A null subtype is reported as null, and the key is there.
    expect(array_key_exists('subtype', $context))->toBeTrue()
        ->and(array_key_exists('subtype', $context) ? $context['subtype'] : 'missing')->toBeNull();
});

it('names the field it is given, and says what is wrong in its message (AC-4)', function () {
    $why = earRefusal(earAccount(AccountType::Revenue, AccountSubtype::Sales), 'account');

    expect($why?->field)->toBe('account')
        ->and($why?->getMessage())->toContain('expense');
});
