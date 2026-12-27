<?php

namespace Flexipos\Finance\Tests\Expenses;

use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Expenses\CategoryChanges;
use Flexipos\Finance\Expenses\CategoryDraft;
use Flexipos\Finance\Expenses\CategoryInput;

/*
|--------------------------------------------------------------------------
| The pure checks of a category create and update, in request order (T-046
| plan step B2; AC-1 to AC-3, AC-5, AC-6, D-23, D-33, D-36)
|--------------------------------------------------------------------------
|
| No database. A refusal from `CategoryInput` has issued no statement. Order
| is the contract, so every adjacent pair of checks has a row where the
| earlier failure must beat the later one.
*/

const CAT_ACCOUNT = '01hz0000000000000000000071';

/**
 * @param  array<array-key, mixed>  $body
 */
function catCreateRefusal(array $body): ?FinanceRefused
{
    try {
        CategoryInput::forCreate($body);
    } catch (FinanceRefused $refused) {
        return $refused;
    }

    return null;
}

/**
 * @param  array<array-key, mixed>  $body
 */
function catUpdateRefusal(array $body): ?FinanceRefused
{
    try {
        CategoryInput::forUpdate($body);
    } catch (FinanceRefused $refused) {
        return $refused;
    }

    return null;
}

/**
 * @param  array<array-key, mixed>  $overrides
 * @return array<array-key, mixed>
 */
function catBody(array $overrides = []): array
{
    return array_merge(['code' => 'RENT', 'name' => 'Rent', 'account_id' => CAT_ACCOUNT], $overrides);
}

it('builds a draft with the code upper-cased, the name trimmed and the account id folded to upper case (AC-1 to AC-3)', function () {
    $draft = CategoryInput::forCreate(catBody(['code' => 'rent-01', 'name' => '  Office rent  ']));

    expect($draft)->toBeInstanceOf(CategoryDraft::class)
        ->and($draft->code)->toBe('RENT-01')
        ->and($draft->name)->toBe('Office rent')
        ->and($draft->accountId)->toBe('01HZ0000000000000000000071');
});

it('refuses a code that is not the financial account code rule, never trimming it (AC-2)', function (mixed $code) {
    $why = catCreateRefusal(catBody(['code' => $code]));

    expect($why?->reason)->toBe(FinanceRefusal::InvalidCode)->and($why?->field)->toBe('code');
})->with([
    'empty' => [''],
    '21 characters' => [str_repeat('A', 21)],
    'inner space' => ['RE NT'],
    'leading dot' => ['.RENT'],
    'leading dash' => ['-RENT'],
    'non-ascii letter' => ["RENT\u{00C9}"],
    'null byte' => ["REN\0T"],
    'tab' => ["REN\tT"],
    'newline' => ["RENT\n"],
    'leading space' => [' RENT'],
    'trailing space' => ['RENT '],
    'null' => [null],
    'integer' => [5],
]);

it('accepts a code of one and of twenty characters, folded to upper case (AC-2)', function () {
    expect(CategoryInput::forCreate(catBody(['code' => 'a']))->code)->toBe('A')
        ->and(CategoryInput::forCreate(catBody(['code' => str_repeat('a', 20)]))->code)->toBe(str_repeat('A', 20))
        ->and(CategoryInput::forCreate(catBody(['code' => '1.a-b']))->code)->toBe('1.A-B');
});

it('counts a name in characters and not bytes, and refuses a missing, blank or non-string one (AC-3)', function () {
    expect(CategoryInput::forCreate(catBody(['name' => str_repeat("\u{00E9}", 150)]))->name)->toBe(str_repeat("\u{00E9}", 150));

    foreach ([str_repeat("\u{00E9}", 151), '', "   \t ", null, 7, ['x'], "a\0b"] as $name) {
        $why = catCreateRefusal(catBody(['name' => $name]));

        expect($why?->reason)->toBe(FinanceRefusal::Validation)->and($why?->field)->toBe('name');
    }

    $body = catBody();
    unset($body['name']);

    expect(catCreateRefusal($body)?->field)->toBe('name');
});

it('refuses an account id that is not a 26-character ULID, naming the field (AC-4)', function (mixed $id) {
    $why = catCreateRefusal(catBody(['account_id' => $id]));

    expect($why?->reason)->toBe(FinanceRefusal::Validation)->and($why?->field)->toBe('account_id');
})->with([
    'short' => ['01HZ'],
    'null' => [null],
    'integer' => [12],
    'trailing newline' => ["01HZ0000000000000000000071\n"],
    'not base32' => ['01HZ000000000000000000007U'],
]);

it('names every forbidden key together in one unknown_field on a create (AC-1)', function () {
    $why = catCreateRefusal(catBody([
        'parent_id' => 'x', 'tax_group_id' => 'x', 'requires_receipt' => true, 'requires_approval' => true,
        'approval_threshold' => '1', 'workflow_definition_id' => 'x', 'budget_monthly' => '1', 'sort_order' => 1,
        'is_active' => false, 'id' => 'x', 'created_by' => 'x',
    ]));

    expect($why?->reason)->toBe(FinanceRefusal::UnknownField)
        ->and($why?->context['fields'] ?? null)->toBe([
            'parent_id', 'tax_group_id', 'requires_receipt', 'requires_approval', 'approval_threshold',
            'workflow_definition_id', 'budget_monthly', 'sort_order', 'is_active', 'id', 'created_by',
        ]);
});

it('judges the create checks in the AC-5 order: unknown keys, code, name, account shape', function () {
    $everythingWrong = ['code' => ' ', 'name' => '', 'account_id' => 'x', 'bogus' => 1];

    expect(catCreateRefusal($everythingWrong)?->reason)->toBe(FinanceRefusal::UnknownField);

    unset($everythingWrong['bogus']);

    expect(catCreateRefusal($everythingWrong)?->reason)->toBe(FinanceRefusal::InvalidCode);

    $everythingWrong['code'] = 'OK';

    expect(catCreateRefusal($everythingWrong)?->field)->toBe('name');

    $everythingWrong['name'] = 'OK';

    expect(catCreateRefusal($everythingWrong)?->field)->toBe('account_id');
});

it('builds an update from only the fields the body names, in the order they are checked (AC-6)', function () {
    $changes = CategoryInput::forUpdate(['account_id' => CAT_ACCOUNT, 'name' => '  Fuel ']);

    expect($changes)->toBeInstanceOf(CategoryChanges::class)
        ->and($changes->values)->toBe(['name' => 'Fuel', 'account_id' => '01HZ0000000000000000000071'])
        ->and($changes->namesAccount())->toBeTrue()
        ->and(CategoryInput::forUpdate(['name' => 'x'])->namesAccount())->toBeFalse()
        ->and(catUpdateRefusal(['account_id' => 'x', 'name' => ''])?->field)->toBe('name')
        ->and(CategoryInput::forUpdate(['name' => 'Fuel'])->values)->toBe(['name' => 'Fuel'])
        ->and(CategoryInput::forUpdate(['account_id' => CAT_ACCOUNT])->values)->toBe(['account_id' => '01HZ0000000000000000000071']);
});

it('refuses code on an update field_immutable, first, even beside an unknown key and is_active (AC-6, D-33)', function () {
    foreach ([['code' => 'X'], ['code' => 'X', 'bogus' => 1], ['bogus' => 1, 'code' => 'X'], ['code' => 'X', 'is_active' => true], ['code' => null]] as $body) {
        $why = catUpdateRefusal($body);

        expect($why?->reason)->toBe(FinanceRefusal::FieldImmutable)->and($why?->field)->toBe('code');
    }
});

it('refuses is_active on an update not_updatable_here, before an unknown key (AC-6)', function () {
    foreach ([['is_active' => false], ['is_active' => true, 'bogus' => 1], ['bogus' => 1, 'is_active' => true], ['is_active' => 'no']] as $body) {
        $why = catUpdateRefusal($body);

        expect($why?->reason)->toBe(FinanceRefusal::NotUpdatableHere)->and($why?->field)->toBe('is_active');
    }
});

it('refuses any other key on an update unknown_field, naming every offender, and an empty body validation (AC-6)', function () {
    $why = catUpdateRefusal(['name' => 'X', 'id' => 'x', 'parent_id' => 'y']);

    expect($why?->reason)->toBe(FinanceRefusal::UnknownField)
        ->and($why?->context['fields'] ?? null)->toBe(['id', 'parent_id']);

    $empty = catUpdateRefusal([]);

    expect($empty?->reason)->toBe(FinanceRefusal::Validation)->and($empty?->field)->toBeNull();
});

it('judges the update checks in the AC-6 order: immutable, not updatable, unknown, empty, name, account shape', function () {
    expect(catUpdateRefusal(['code' => 'X', 'is_active' => true, 'bogus' => 1, 'name' => '', 'account_id' => 'x'])?->reason)->toBe(FinanceRefusal::FieldImmutable)
        ->and(catUpdateRefusal(['is_active' => true, 'bogus' => 1, 'name' => '', 'account_id' => 'x'])?->reason)->toBe(FinanceRefusal::NotUpdatableHere)
        ->and(catUpdateRefusal(['bogus' => 1, 'name' => '', 'account_id' => 'x'])?->reason)->toBe(FinanceRefusal::UnknownField)
        ->and(catUpdateRefusal(['name' => '', 'account_id' => 'x'])?->field)->toBe('name')
        ->and(catUpdateRefusal(['name' => 'OK', 'account_id' => 'x'])?->field)->toBe('account_id');
});

it('checks name and account shape on an update only when the body names them (AC-6)', function () {
    expect(catUpdateRefusal(['name' => null])?->field)->toBe('name')
        ->and(catUpdateRefusal(['account_id' => null])?->field)->toBe('account_id')
        ->and(catUpdateRefusal(['name' => str_repeat('x', 151)])?->field)->toBe('name')
        ->and(catUpdateRefusal(['name' => 'Fuel']))->toBeNull();
});
