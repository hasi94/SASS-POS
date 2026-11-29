<?php

namespace Flexipos\Finance\Tests\Cash;

use Flexipos\Contracts\Finance\FinancialAccountType;
use Flexipos\Finance\Cash\FinancialAccountChanges;
use Flexipos\Finance\Cash\FinancialAccountDraft;
use Flexipos\Finance\Cash\FinancialAccountInput;
use Flexipos\Finance\Cash\Money;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;

/*
|--------------------------------------------------------------------------
| Pure checks of a financial account request (T-042 plan step B2; AC-6 to
| AC-8, AC-11 to AC-15, AC-17 to AC-20, AC-24, AC-69)
|--------------------------------------------------------------------------
|
| No database: everything that needs a stored row (code in use, the ledger
| account, the branch, the balance) is a handler's, under a lock.
*/

const FCA_ACCOUNT = '01HZ0000000000000000000001';
const FCA_BRANCH = '01HZ0000000000000000000002';
const FCA_OFFSET = '01HZ0000000000000000000003';

/**
 * A valid create body, with `$over` merged on top.
 *
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function fcaBody(array $over = []): array
{
    return array_merge([
        'code' => 'till-1',
        'name' => '  Front till ',
        'type' => 'cash_drawer',
        'account_id' => strtolower(FCA_ACCOUNT),
    ], $over);
}

/**
 * The refusal a create body gets, or null when it is accepted.
 *
 * @param  array<string, mixed>  $body
 */
function fcaCreateRefusal(array $body): ?FinanceRefused
{
    try {
        FinancialAccountInput::forCreate($body);
    } catch (FinanceRefused $refused) {
        return $refused;
    }

    return null;
}

/**
 * @param  array<string, mixed>  $body
 */
function fcaUpdateRefusal(array $body): ?FinanceRefused
{
    try {
        FinancialAccountInput::forUpdate($body);
    } catch (FinanceRefused $refused) {
        return $refused;
    }

    return null;
}

/**
 * The reason and field of a refusal, as one comparable pair.
 *
 * @return array{0: ?string, 1: ?string}
 */
function fcaWhy(?FinanceRefused $refused): array
{
    return [$refused?->reason->value, $refused?->field];
}

it('accepts a minimal body and folds every value it stores', function () {
    $draft = FinancialAccountInput::forCreate(fcaBody());

    expect($draft)->toBeInstanceOf(FinancialAccountDraft::class)
        ->and($draft->code)->toBe('TILL-1')
        ->and($draft->name)->toBe('Front till')
        ->and($draft->type)->toBe(FinancialAccountType::CashDrawer)
        ->and($draft->accountId)->toBe(FCA_ACCOUNT)
        ->and($draft->branchId)->toBeNull()
        ->and($draft->bankName)->toBeNull()
        ->and($draft->iban)->toBeNull()
        ->and($draft->allowNegative)->toBeFalse()
        ->and($draft->notes)->toBeNull()
        ->and($draft->openingBalance)->toBeNull()
        ->and($draft->openingDate)->toBeNull()
        ->and($draft->openingOffsetAccountId)->toBeNull()
        ->and($draft->hasOpening())->toBeFalse();
});

it('AC-6: folds every listed code to upper case and never trims', function (string $given, string $stored) {
    expect(FinancialAccountInput::forCreate(fcaBody(['code' => $given]))->code)->toBe($stored);
})->with([
    ['a', 'A'],
    ['0', '0'],
    ['till-1', 'TILL-1'],
    ['Cash.Main', 'CASH.MAIN'],
    ['ABCDEFGHIJKLMNOPQRST', 'ABCDEFGHIJKLMNOPQRST'],
]);

it('AC-6: refuses an ill-formed code as invalid_code naming code', function (mixed $code) {
    expect(fcaWhy(fcaCreateRefusal(fcaBody(['code' => $code]))))->toBe(['invalid_code', 'code']);
})->with([
    'empty' => [''],
    'twenty-one characters' => ['ABCDEFGHIJKLMNOPQRSTU'],
    'an inner space' => ['AB CD'],
    'a leading space' => [' AB'],
    'a trailing space' => ['AB '],
    'a leading dot' => ['.AB'],
    'a leading dash' => ['-AB'],
    'a non-ASCII letter' => ['ÅB'],
    'a null byte' => ["AB\0"],
    'a tab' => ["AB\t"],
    'a trailing newline' => ["AB\n"],
    'null' => [null],
    'an integer' => [5],
]);

it('AC-7: takes a 150-character multi-byte name, trims it and refuses the rest as validation', function () {
    $multibyte = str_repeat('é', 150);

    expect(FinancialAccountInput::forCreate(fcaBody(['name' => $multibyte]))->name)->toBe($multibyte);

    foreach ([str_repeat('é', 151), '', '   ', "a\x00b", "a\tb", "caf\xE9", null, 5] as $bad) {
        expect(fcaWhy(fcaCreateRefusal(fcaBody(['name' => $bad]))))->toBe(['validation', 'name']);
    }
});

it('AC-7: takes notes as null or 1 to 500 characters and refuses blank, over-length and control characters', function () {
    expect(FinancialAccountInput::forCreate(fcaBody(['notes' => null]))->notes)->toBeNull()
        ->and(FinancialAccountInput::forCreate(fcaBody(['notes' => ' Counter 2 ']))->notes)->toBe('Counter 2')
        ->and(FinancialAccountInput::forCreate(fcaBody(['notes' => str_repeat('n', 500)]))->notes)->toBe(str_repeat('n', 500));

    foreach ([str_repeat('n', 501), '', '   ', "a\nb", 5] as $bad) {
        expect(fcaWhy(fcaCreateRefusal(fcaBody(['notes' => $bad]))))->toBe(['validation', 'notes']);
    }
});

it('AC-8: refuses a type that is not exactly a lower-case documented value as invalid_type', function (mixed $type) {
    expect(fcaWhy(fcaCreateRefusal(fcaBody(['type' => $type]))))->toBe(['invalid_type', 'type']);
})->with([
    'upper case' => ['Bank'],
    'all upper case' => ['BANK'],
    'a trailing space' => ['bank '],
    'unknown' => ['savings'],
    'empty' => [''],
    'null' => [null],
    'an integer' => [3],
]);

it('AC-8: refuses the five documented but unsupported types as type_not_supported, and accepts the three supported', function () {
    foreach (['credit_card', 'gateway', 'wallet', 'cheque_clearing', 'undeposited_funds'] as $type) {
        expect(fcaWhy(fcaCreateRefusal(fcaBody(['type' => $type]))))->toBe(['type_not_supported', 'type']);
    }

    foreach (['cash_drawer' => FinancialAccountType::CashDrawer, 'petty_cash' => FinancialAccountType::PettyCash, 'bank' => FinancialAccountType::Bank] as $given => $case) {
        expect(FinancialAccountInput::forCreate(fcaBody(['type' => $given]))->type)->toBe($case);
    }
});

it('AC-9: refuses an account_id that is not a ULID as validation, and folds a good one', function () {
    foreach (['', 'short', FCA_ACCOUNT.'1', FCA_ACCOUNT."\n", null, 5] as $bad) {
        expect(fcaWhy(fcaCreateRefusal(fcaBody(['account_id' => $bad]))))->toBe(['validation', 'account_id']);
    }

    expect(fcaWhy(fcaCreateRefusal(fcaBody(['account_id' => null]))))->toBe(['validation', 'account_id'])
        ->and(FinancialAccountInput::forCreate(fcaBody(['account_id' => strtolower(FCA_ACCOUNT)]))->accountId)->toBe(FCA_ACCOUNT);
});

it('AC-11: takes a missing or null branch as company-wide, folds a ULID and refuses anything else as invalid_branch', function () {
    expect(FinancialAccountInput::forCreate(fcaBody())->branchId)->toBeNull()
        ->and(FinancialAccountInput::forCreate(fcaBody(['branch_id' => null]))->branchId)->toBeNull()
        ->and(FinancialAccountInput::forCreate(fcaBody(['branch_id' => strtolower(FCA_BRANCH)]))->branchId)->toBe(FCA_BRANCH);

    foreach (['', 'main', FCA_BRANCH.'1', FCA_BRANCH."\n", 5, true] as $bad) {
        expect(fcaWhy(fcaCreateRefusal(fcaBody(['branch_id' => $bad]))))->toBe(['invalid_branch', 'branch_id']);
    }
});

it('AC-12: trims bank details, stores blank as null and upper-cases iban and swift, for a bank account', function () {
    $draft = FinancialAccountInput::forCreate(fcaBody([
        'type' => 'bank', 'bank_name' => ' Sampath ', 'bank_branch_name' => '', 'account_no' => ' 123456789 ',
        'iban' => ' lk12 abcd ', 'swift' => 'bcey lklx',
    ]));

    expect($draft->bankName)->toBe('Sampath')
        ->and($draft->bankBranchName)->toBeNull()
        ->and($draft->accountNo)->toBe('123456789')
        ->and($draft->iban)->toBe('LK12 ABCD')
        ->and($draft->swift)->toBe('BCEY LKLX');
});

it('AC-12: refuses an over-length or control-character bank detail as validation naming it', function () {
    $cases = [
        'bank_name' => 101, 'bank_branch_name' => 101, 'account_no' => 51, 'iban' => 35, 'swift' => 12,
    ];

    foreach ($cases as $field => $tooLong) {
        expect(fcaWhy(fcaCreateRefusal(fcaBody(['type' => 'bank', $field => str_repeat('x', $tooLong)]))))->toBe(['validation', $field])
            ->and(fcaWhy(fcaCreateRefusal(fcaBody(['type' => 'bank', $field => "a\x00b"]))))->toBe(['validation', $field]);
    }

    // The widths themselves are accepted.
    foreach (['bank_name' => 100, 'bank_branch_name' => 100, 'account_no' => 50, 'iban' => 34, 'swift' => 11] as $field => $width) {
        expect(fcaCreateRefusal(fcaBody(['type' => 'bank', $field => str_repeat('x', $width)])))->toBeNull();
    }
});

it('AC-12: refuses a bank detail on a cash drawer or petty cash account as validation naming the field', function (string $type, string $field) {
    expect(fcaWhy(fcaCreateRefusal(fcaBody(['type' => $type, $field => 'x']))))->toBe(['validation', $field]);
})->with([
    ['cash_drawer', 'bank_name'],
    ['cash_drawer', 'bank_branch_name'],
    ['cash_drawer', 'account_no'],
    ['petty_cash', 'iban'],
    ['petty_cash', 'swift'],
]);

it('AC-13: takes allow_negative as a JSON boolean and nothing else', function () {
    expect(FinancialAccountInput::forCreate(fcaBody(['allow_negative' => true]))->allowNegative)->toBeTrue()
        ->and(FinancialAccountInput::forCreate(fcaBody(['allow_negative' => false]))->allowNegative)->toBeFalse();

    foreach (['true', '1', 0, 1, null] as $bad) {
        expect(fcaWhy(fcaCreateRefusal(fcaBody(['allow_negative' => $bad]))))->toBe(['validation', 'allow_negative']);
    }
});

it('AC-14: names every key the operation does not define in one unknown_field refusal', function () {
    $refused = fcaCreateRefusal(fcaBody([
        'id' => 'x', 'is_active' => true, 'current_balance' => '1.0000', 'currency' => 'LKR', 'float_amount' => 1.5,
        'last_reconciled_at' => null, 'last_statement_balance' => '0', 'created_by' => 'x', 'journal_entry_id' => 'x',
    ]));

    expect($refused?->reason)->toBe(FinanceRefusal::UnknownField)
        ->and($refused?->context['fields'] ?? null)->toBe([
            'id', 'is_active', 'current_balance', 'currency', 'float_amount', 'last_reconciled_at',
            'last_statement_balance', 'created_by', 'journal_entry_id',
        ])
        ->and($refused?->field)->toBe('id');
});

it('AC-14: refuses an unknown key before it looks at any value', function () {
    // The code is also bad, but the unknown key is named first.
    expect(fcaCreateRefusal(fcaBody(['code' => '', 'bogus' => 1]))?->reason)->toBe(FinanceRefusal::UnknownField);
});

it('AC-15: reports the first failing field in the order code, name, type, account_id, branch_id, bank details, allow_negative, notes, opening', function (array $first, array $second, string $field) {
    // Each of the two bodies fails on its own field; together the earlier one wins.
    expect(fcaWhy(fcaCreateRefusal(fcaBody($second))))->not->toBe([null, null]);
    expect(fcaWhy(fcaCreateRefusal(fcaBody($first))))->not->toBe([null, null]);
    expect(fcaCreateRefusal(fcaBody($first + $second))?->field)->toBe($field);
})->with([
    'code before name' => [['code' => ''], ['name' => ''], 'code'],
    'name before type' => [['name' => ''], ['type' => 'x'], 'name'],
    'type before account_id' => [['type' => 'x'], ['account_id' => 'x'], 'type'],
    'account_id before branch_id' => [['account_id' => 'x'], ['branch_id' => 'x'], 'account_id'],
    'branch_id before bank details' => [['branch_id' => 'x'], ['type' => 'bank', 'bank_name' => str_repeat('x', 101)], 'branch_id'],
    'bank details before allow_negative' => [['type' => 'bank', 'iban' => str_repeat('x', 35)], ['allow_negative' => 1], 'iban'],
    'allow_negative before notes' => [['allow_negative' => 1], ['notes' => ''], 'allow_negative'],
    'notes before opening' => [['notes' => ''], ['opening_balance' => 'x'], 'notes'],
]);

it('AC-15: checks the five bank details in the documented order', function () {
    $tooLong = ['bank_name' => 101, 'bank_branch_name' => 101, 'account_no' => 51, 'iban' => 35, 'swift' => 12];
    $body = ['type' => 'bank'];

    foreach ($tooLong as $field => $width) {
        $body[$field] = str_repeat('x', $width);
    }

    expect(fcaCreateRefusal(fcaBody($body))?->field)->toBe('bank_name');

    foreach (array_keys($tooLong) as $field) {
        expect(fcaCreateRefusal(fcaBody($body))?->field)->toBe($field);
        unset($body[$field]);
    }
});

it('AC-16 and AC-20: parses a positive opening balance with its date and offset into the draft', function () {
    $draft = FinancialAccountInput::forCreate(fcaBody([
        'opening_balance' => '1250.5', 'opening_date' => '2026-03-01', 'opening_offset_account_id' => strtolower(FCA_OFFSET),
    ]));

    expect($draft->hasOpening())->toBeTrue()
        ->and($draft->openingBalance === null ? null : Money::format($draft->openingBalance))->toBe('1250.5000')
        ->and($draft->openingDate)->toBe('2026-03-01')
        ->and($draft->openingOffsetAccountId)->toBe(FCA_OFFSET);
});

it('AC-20: refuses an opening balance that is not a plain non-negative decimal string as invalid_amount, null included (Q-4 c)', function (mixed $value) {
    expect(fcaWhy(fcaCreateRefusal(fcaBody(['opening_balance' => $value, 'opening_date' => '2026-03-01', 'opening_offset_account_id' => FCA_OFFSET]))))
        ->toBe(['invalid_amount', 'opening_balance']);
})->with([
    'an integer' => [1],
    'a float' => [1.5],
    'null' => [null],
    'a negative' => ['-5'],
    'negative zero' => ['-0'],
    'an exponent' => ['1e3'],
    'a thousands comma' => ['1,000'],
    'a leading plus' => ['+1'],
    'a space' => [' 1'],
    'five decimals' => ['1.00001'],
    'a 15-digit integer part' => ['123456789012345'],
]);

it('AC-17: takes an absent, "0" or "0.0000" opening balance as no opening, and refuses a date or offset supplied beside it', function () {
    foreach ([[], ['opening_balance' => '0'], ['opening_balance' => '0.0000']] as $none) {
        $draft = FinancialAccountInput::forCreate(fcaBody($none));

        expect($draft->hasOpening())->toBeFalse()
            ->and($draft->openingBalance)->toBeNull();

        expect(fcaWhy(fcaCreateRefusal(fcaBody($none + ['opening_date' => '2026-03-01']))))->toBe(['validation', 'opening_date'])
            ->and(fcaWhy(fcaCreateRefusal(fcaBody($none + ['opening_offset_account_id' => FCA_OFFSET]))))->toBe(['validation', 'opening_offset_account_id']);
    }
});

it('AC-18: refuses a missing or malformed opening date as invalid_date and a missing or malformed offset as validation', function () {
    $base = ['opening_balance' => '10', 'opening_date' => '2026-03-01', 'opening_offset_account_id' => FCA_OFFSET];

    foreach ([null, '', '2026-02-30', '2026-1-1', '2026-03-01 00:00:00', 5] as $bad) {
        expect(fcaWhy(fcaCreateRefusal(fcaBody(['opening_date' => $bad] + $base))))->toBe(['invalid_date', 'opening_date']);
    }

    $withoutDate = $base;
    unset($withoutDate['opening_date']);

    expect(fcaWhy(fcaCreateRefusal(fcaBody($withoutDate))))->toBe(['invalid_date', 'opening_date']);

    foreach ([null, '', 'x', FCA_OFFSET."\n", 5] as $bad) {
        expect(fcaWhy(fcaCreateRefusal(fcaBody(['opening_offset_account_id' => $bad] + $base))))->toBe(['validation', 'opening_offset_account_id']);
    }

    $withoutOffset = $base;
    unset($withoutOffset['opening_offset_account_id']);

    expect(fcaWhy(fcaCreateRefusal(fcaBody($withoutOffset))))->toBe(['validation', 'opening_offset_account_id']);
});

// ---------------------------------------------------------------- update

it('AC-24: an update takes only the supplied fields of the five groups, shaped like a create', function () {
    $changes = FinancialAccountInput::forUpdate([
        'name' => ' Back till ', 'notes' => null, 'allow_negative' => true, 'bank_name' => ' B ', 'bank_branch_name' => '',
        'account_no' => '123', 'iban' => 'lk1', 'swift' => 'abc',
    ]);

    expect($changes)->toBeInstanceOf(FinancialAccountChanges::class)
        ->and($changes->values)->toBe([
            'name' => 'Back till', 'notes' => null, 'allow_negative' => true, 'bank_name' => 'B',
            'bank_branch_name' => null, 'account_no' => '123', 'iban' => 'LK1', 'swift' => 'ABC',
        ])
        ->and($changes->columns())->toBe([
            'name' => 'Back till', 'notes' => null, 'allow_negative' => true, 'bank_name' => 'B',
            'branch_name' => null, 'account_no' => '123', 'iban' => 'LK1', 'swift' => 'ABC',
        ])
        ->and($changes->touchesBankDetails())->toBeTrue();

    $only = FinancialAccountInput::forUpdate(['allow_negative' => false]);

    expect($only->values)->toBe(['allow_negative' => false])
        ->and($only->touchesBankDetails())->toBeFalse()
        ->and($only->setsBankDetails())->toBeFalse()
        ->and($changes->setsBankDetails())->toBeTrue();

    // A null or blank detail clears the column: it is named, but it sets nothing.
    $clears = FinancialAccountInput::forUpdate(['iban' => null, 'swift' => '  ']);

    expect($clears->values)->toBe(['iban' => null, 'swift' => null])
        ->and($clears->touchesBankDetails())->toBeTrue()
        ->and($clears->setsBankDetails())->toBeFalse();
});

it('AC-24: refuses each of code, type, account_id and branch_id as field_immutable, naming every one', function () {
    $refused = fcaUpdateRefusal(['branch_id' => null, 'name' => 'x', 'code' => 'A', 'type' => 'bank', 'account_id' => FCA_ACCOUNT]);

    expect($refused?->reason)->toBe(FinanceRefusal::FieldImmutable)
        ->and($refused?->context['fields'] ?? null)->toBe(['branch_id', 'code', 'type', 'account_id'])
        ->and($refused?->field)->toBe('branch_id');

    foreach (['code', 'type', 'account_id', 'branch_id'] as $field) {
        expect(fcaWhy(fcaUpdateRefusal([$field => 'x'])))->toBe(['field_immutable', $field]);
    }
});

it('Q-4 b: an update naming both an immutable and an unknown key is refused field_immutable first', function () {
    expect(fcaUpdateRefusal(['bogus' => 1, 'code' => 'A'])?->reason)->toBe(FinanceRefusal::FieldImmutable);
});

it('AC-24: refuses any other unknown key as unknown_field, naming them all, and an empty body as validation', function () {
    $refused = fcaUpdateRefusal(['name' => 'x', 'is_active' => false, 'currency' => 'LKR']);

    expect($refused?->reason)->toBe(FinanceRefusal::UnknownField)
        ->and($refused?->context['fields'] ?? null)->toBe(['is_active', 'currency'])
        ->and(fcaWhy(fcaUpdateRefusal([])))->toBe(['validation', null]);
});

it('AC-24: refuses a bad supplied field of an update with the same code a create gives', function () {
    expect(fcaWhy(fcaUpdateRefusal(['name' => ''])))->toBe(['validation', 'name'])
        ->and(fcaWhy(fcaUpdateRefusal(['name' => null])))->toBe(['validation', 'name'])
        ->and(fcaWhy(fcaUpdateRefusal(['allow_negative' => 'true'])))->toBe(['validation', 'allow_negative'])
        ->and(fcaWhy(fcaUpdateRefusal(['notes' => str_repeat('n', 501)])))->toBe(['validation', 'notes'])
        ->and(fcaWhy(fcaUpdateRefusal(['iban' => str_repeat('x', 35)])))->toBe(['validation', 'iban']);
});

it('AC-80: the closed refusal vocabulary holds every code the spec names, each with its snake_case string and a docblock', function () {
    $named = [
        'invalid_type', 'type_not_supported', 'ledger_account_mismatch', 'ledger_account_in_use', 'field_immutable',
        'balance_negative', 'balance_not_zero', 'has_movements', 'invalid_transfer_id', 'same_account',
        'invalid_amount', 'amount_not_positive', 'insufficient_balance', 'idempotency_conflict', 'transfer_not_found',
        'already_reversed', 'transfer_reconciled', 'invalid_reason', 'financial_account_not_found',
        'financial_account_not_live', 'financial_account_inactive', 'invalid_branch', 'unknown_reference', 'unknown_field',
    ];
    $values = array_map(fn (FinanceRefusal $case): string => $case->value, FinanceRefusal::cases());

    expect(array_values(array_diff($named, $values)))->toBe([])
        // No string appears twice: no code is reused for a second meaning.
        ->and(count($values))->toBe(count(array_unique($values)));

    foreach (FinanceRefusal::cases() as $case) {
        expect(preg_match('/\A[a-z]+(?:_[a-z]+)*\z/', $case->value))->toBe(1, $case->name);
    }

    foreach ($named as $value) {
        $case = FinanceRefusal::from($value);
        $doc = (new \ReflectionEnumBackedCase(FinanceRefusal::class, $case->name))->getDocComment();

        expect($doc)->not->toBeFalse($value);
    }
});
