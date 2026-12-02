<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Features\DeactivateExpenseCategory\DeactivateExpenseCategory;
use Flexipos\Finance\Features\DeactivateExpenseCategory\DeactivateExpenseCategoryHandler;
use Flexipos\Finance\Features\DeleteExpenseCategory\DeleteExpenseCategory;
use Flexipos\Finance\Features\DeleteExpenseCategory\DeleteExpenseCategoryHandler;
use Flexipos\Finance\Features\ReactivateExpenseCategory\ReactivateExpenseCategory;
use Flexipos\Finance\Features\ReactivateExpenseCategory\ReactivateExpenseCategoryHandler;
use Flexipos\Finance\Features\UpdateExpenseCategory\UpdateExpenseCategory;
use Flexipos\Finance\Features\UpdateExpenseCategory\UpdateExpenseCategoryHandler;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\ExpenseSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| QA T-046 - expense categories (AC-1 to AC-10), written from the spec
|--------------------------------------------------------------------------
|
| The account rule over every kind of account, the code and name rules, the
| unknown keys, the order of the checks, update, deactivate, reactivate and delete
| with their state rules, and the audit rows. Every refusal asserts that nothing
| was written, through one snapshot of the three expense tables, the movement table
| and the journal.
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/qa-expense-fixture.php';

beforeEach(function () {
    AccessTenantFixture::boot();
    financeEnterTenant();
    app()->instance(RunnerClock::class, RunnerClock::fixedAt('2026-11-10 10:00:00.000'));
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * @param  array<array-key, mixed>  $body
 */
function qecUpdate(?string $actor, mixed $id, array $body): mixed
{
    return app(UpdateExpenseCategoryHandler::class)->handle(new UpdateExpenseCategory($id, $body, $actor));
}

function qecDeactivate(?string $actor, mixed $id): mixed
{
    return app(DeactivateExpenseCategoryHandler::class)->handle(new DeactivateExpenseCategory($id, $actor));
}

function qecReactivate(?string $actor, mixed $id): mixed
{
    return app(ReactivateExpenseCategoryHandler::class)->handle(new ReactivateExpenseCategory($id, $actor));
}

function qecDelete(?string $actor, mixed $id): void
{
    app(DeleteExpenseCategoryHandler::class)->handle(new DeleteExpenseCategory($id, $actor));
}

// ------------------------------------------------------------------ AC-4: the account rule over every kind of account

it('accepts exactly the two expense subtypes with no control type, and refuses every other kind of account with expense_account_mismatch naming account_id (AC-4)', function () {
    $x = qexWorld();
    $kinds = [
        // [type, subtype, control, expected]
        'operating' => ['expense', 'operating_expense', 'none', 'ok'],
        'other' => ['expense', 'other_expense', 'none', 'ok'],
        'cogs' => ['expense', 'cogs', 'none', 'expense_account_mismatch@account_id'],
        'payroll' => ['expense', 'payroll_expense', 'none', 'expense_account_mismatch@account_id'],
        'expense without subtype' => ['expense', null, 'none', 'expense_account_mismatch@account_id'],
        'asset cash' => ['asset', 'cash', 'none', 'expense_account_mismatch@account_id'],
        'asset without subtype' => ['asset', null, 'none', 'expense_account_mismatch@account_id'],
        'revenue with an expense subtype' => ['revenue', 'operating_expense', 'none', 'expense_account_mismatch@account_id'],
        'liability with an expense subtype' => ['liability', 'other_expense', 'none', 'expense_account_mismatch@account_id'],
        'equity with an expense subtype' => ['equity', 'operating_expense', 'none', 'expense_account_mismatch@account_id'],
        'revenue other income' => ['revenue', 'other_income', 'none', 'expense_account_mismatch@account_id'],
    ];

    $controlNumber = 0;

    foreach (['cash', 'bank', 'inventory', 'ar', 'tax_payable', 'tax_receivable', 'grni', 'payroll_payable', 'retained_earnings'] as $control) {
        // A control type may be held by one live account only, so the two allowed subtypes alternate over the ten control types
        // and each pair is refused for its control type alone.
        $subtype = $controlNumber++ % 2 === 0 ? 'operating_expense' : 'other_expense';
        $kinds[$subtype.' under control '.$control] = ['expense', $subtype, $control, 'expense_account_mismatch@account_id'];
    }

    $n = 0;
    $outcomes = [];

    foreach ($kinds as $label => [$type, $subtype, $control, $expected]) {
        $n++;
        $account = FinanceSeed::account('QX'.$n, ['type' => $type, 'subtype' => $subtype, 'control_type' => $control]);
        $before = qexSnapshot();

        [$outcome, $thrown] = qexTry(fn () => qexCreateCategory($x['manager'], ['code' => 'K'.$n, 'name' => 'Kind '.$n, 'account_id' => $account]));
        $outcomes[$label] = $outcome;

        if ($expected === 'ok') {
            continue;
        }

        expect($outcome)->toBe($expected, $label);
        expect(qexSnapshot())->toBe($before, $label.': a refusal writes nothing');

        // The context is the account's own three values and the allowed list.
        expect($thrown)->toBeInstanceOf(FinanceRefused::class);
        expect(qexContext($thrown)['type'])->toBe($type, $label)
            ->and(qexContext($thrown)['subtype'])->toBe($subtype, $label)
            ->and(qexContext($thrown)['control_type'])->toBe($control, $label)
            ->and(qexContext($thrown)['allowed'])->toBe([
                ['type' => 'expense', 'subtype' => 'operating_expense'],
                ['type' => 'expense', 'subtype' => 'other_expense'],
            ]);
    }

    // The world's own operating expense account under the accounts-payable control type.
    expect(qexTry(fn () => qexCreateCategory($x['manager'], ['code' => 'APC', 'name' => 'ap', 'account_id' => $x['ap']]))[0])->toBe('expense_account_mismatch@account_id');

    expect($outcomes['operating'])->toBe('ok')
        ->and($outcomes['other'])->toBe('ok')
        ->and(FinanceSeed::connection()->table('expense_categories')->count())->toBe(2);
});

it('returns the chart refusal for an unknown, deleted, inactive or header account, naming account_id, and judges the rule only on a postable one (AC-4, AC-5)', function () {
    $x = qexWorld();
    $cases = [
        'unknown' => [strtoupper((string) Str::ulid()), 'account_not_found@account_id'],
        'deleted' => [FinanceSeed::account('QD1', ['type' => 'expense', 'subtype' => 'operating_expense', 'deleted_at' => FinanceSeed::NOW]), 'account_not_live@account_id'],
        'inactive' => [FinanceSeed::account('QD2', ['type' => 'expense', 'subtype' => 'operating_expense', 'is_active' => false]), 'account_inactive@account_id'],
        'header' => [FinanceSeed::header('QD3', ['type' => 'expense', 'subtype' => 'operating_expense']), 'account_not_postable@account_id'],
        // The wrong kind AND inactive: the chart's refusal comes first, the rule second.
        'wrong kind and inactive' => [FinanceSeed::account('QD4', ['type' => 'asset', 'subtype' => 'cash', 'is_active' => false]), 'account_inactive@account_id'],
    ];

    foreach ($cases as $label => [$account, $expected]) {
        $before = qexSnapshot();

        expect(qexTry(fn () => qexCreateCategory($x['manager'], ['code' => 'C'.strlen($label), 'name' => 'n', 'account_id' => $account]))[0])->toBe($expected, $label);
        expect(qexSnapshot())->toBe($before, $label);
    }
});

it('accepts a system account and an account that already has postings, and lets several categories map one account (AC-4, D-4)', function () {
    $x = qexWorld();
    $system = FinanceSeed::account('QS1', ['type' => 'expense', 'subtype' => 'operating_expense', 'is_system' => true]);
    $used = FinanceSeed::account('QS2', ['type' => 'expense', 'subtype' => 'other_expense']);
    CashSeed::entry($x['periods'][1], '2026-01-11', [[$used, '5.0000', '0.0000'], [$x['equity'], '0.0000', '5.0000']]);

    foreach ([['SYS', $system], ['USED', $used], ['USED2', $used], ['SYS2', $system]] as [$code, $account]) {
        expect(qexCreateCategory($x['manager'], ['code' => $code, 'name' => $code, 'account_id' => $account])->accountId)->toBe($account);
    }

    expect(FinanceSeed::connection()->table('expense_categories')->count())->toBe(4);
});

// ------------------------------------------------------------------ AC-1: the row, the view and the audit

it('creates one category with a server ULID, active, created by the actor, and writes only that row and one audit row (AC-1, AC-62)', function () {
    $x = qexWorld();
    $before = qexSnapshot();

    $view = qexCreateCategory($x['manager'], ['code' => 'fuel', 'name' => '  Fuel and oil  ', 'account_id' => strtolower($x['operating'])]);
    $after = qexSnapshot();

    expect($view->categoryId)->toMatch('/\A[0-9A-HJKMNP-TV-Z]{26}\z/')
        ->and($view->code)->toBe('FUEL')
        ->and($view->name)->toBe('Fuel and oil')
        ->and($view->accountId)->toBe($x['operating'])
        ->and($view->isActive)->toBeTrue()
        ->and($view->createdBy)->toBe($x['manager'])
        ->and($view->deletedAt)->toBeNull();

    $row = ExpenseSeed::row('expense_categories', $view->categoryId);
    expect($row)->not->toBeNull()
        ->and($row['code'])->toBe('FUEL')
        ->and((bool) $row['is_active'])->toBeTrue()
        ->and($row['created_by'])->toBe($x['manager'])
        ->and($row['deleted_at'])->toBeNull()
        ->and($row['created_at'])->toBe($row['updated_at']);

    // Nothing else moved: no expense, no payment, no movement, no entry, no number; one audit row.
    expect($after['expenses'])->toBe($before['expenses'])
        ->and($after['payments'])->toBe($before['payments'])
        ->and($after['movements'])->toBe($before['movements'])
        ->and($after['entries'])->toBe($before['entries'])
        ->and($after['next'])->toBe($before['next'])
        ->and($after['audit'])->toBe($before['audit'] + 1);

    $audit = qexAudit();
    $row = $audit[array_key_last($audit)];
    expect($row['action'])->toBe('expense_category_created')
        ->and($row['subject_type'])->toBe('expense_category')
        ->and($row['subject_id'])->toBe($view->categoryId)
        ->and($row['actor_id'])->toBe($x['manager'])
        ->and($row['before'])->toBeNull()
        ->and($row['after'])->toBe(['code' => 'FUEL', 'name' => 'Fuel and oil', 'account_id' => $x['operating']]);
});

it('refuses every key a category does not have, naming all of them together, before it looks at any value (AC-1)', function () {
    $x = qexWorld();
    $forbidden = ['parent_id', 'tax_group_id', 'requires_receipt', 'requires_approval', 'approval_threshold', 'workflow_definition_id', 'budget_monthly', 'sort_order', 'is_active', 'id', 'created_by'];
    $before = qexSnapshot();

    // Bad values behind: the unknown keys are judged first.
    $body = ['code' => '', 'name' => null, 'account_id' => 'nope'];

    foreach ($forbidden as $key) {
        $body[$key] = 'x';
    }

    [$outcome, $thrown] = qexTry(fn () => qexCreateCategory($x['manager'], $body));

    expect($outcome)->toBe('unknown_field@parent_id')
        ->and(qexContext($thrown)['fields'])->toBe($forbidden)
        ->and(qexSnapshot())->toBe($before);

    foreach ($forbidden as $key) {
        expect(qexTry(fn () => qexCreateCategory($x['manager'], ['code' => 'OK', 'name' => 'n', 'account_id' => $x['operating'], $key => true]))[0])->toBe('unknown_field@'.$key);
    }
});

// ------------------------------------------------------------------ AC-2: the code

it('applies the financial account code rule: upper-cased, never trimmed, 1 to 20 characters of the narrow alphabet (AC-2)', function (mixed $code, string $expected) {
    $x = qexWorld();
    $before = qexSnapshot();

    [$outcome] = qexTry(fn () => qexCreateCategory($x['manager'], ['code' => $code, 'name' => 'n', 'account_id' => $x['operating']]));

    if ($expected === 'invalid_code@code') {
        expect($outcome)->toBe($expected)
            ->and(qexSnapshot())->toBe($before);

        return;
    }

    expect($outcome)->toBe('ok')
        ->and(FinanceSeed::connection()->table('expense_categories')->value('code'))->toBe($expected);
})->with([
    'plain' => ['RENT', 'RENT'],
    'lower case folded' => ['rent', 'RENT'],
    'mixed case folded' => ['rEnT-1.b', 'RENT-1.B'],
    'digit first' => ['0A', '0A'],
    'single character' => ['7', '7'],
    'inner dot and dash' => ['A.B-C', 'A.B-C'],
    '20 characters' => [str_repeat('a', 20), str_repeat('A', 20)],
    '21 characters' => [str_repeat('A', 21), 'invalid_code@code'],
    'empty' => ['', 'invalid_code@code'],
    'inner space' => ['A B', 'invalid_code@code'],
    'leading space' => [' A', 'invalid_code@code'],
    'trailing space' => ['A ', 'invalid_code@code'],
    'trailing newline' => ["A\n", 'invalid_code@code'],
    'leading dot' => ['.A', 'invalid_code@code'],
    'leading dash' => ['-A', 'invalid_code@code'],
    'underscore' => ['A_B', 'invalid_code@code'],
    'slash' => ['A/B', 'invalid_code@code'],
    'accented letter' => ['É1', 'invalid_code@code'],
    'full-width letter' => ['Ａ1', 'invalid_code@code'],
    'arabic-indic digit' => ['٣', 'invalid_code@code'],
    'null byte' => ["A\0", 'invalid_code@code'],
    'tab' => ["A\tB", 'invalid_code@code'],
    'null' => [null, 'invalid_code@code'],
    'integer' => [5, 'invalid_code@code'],
    'array' => [['A'], 'invalid_code@code'],
    'bool' => [true, 'invalid_code@code'],
]);

it('refuses a code another category holds, in any letter case, live or soft-deleted, naming the holder, while an account or a financial account may share it (AC-2, D-36)', function () {
    $x = qexWorld();
    $live = qexCategory($x, 'RENT');
    $gone = qexCategory($x, 'OLD', ['deleted_at' => FinanceSeed::NOW]);
    $before = qexSnapshot();

    foreach ([['rent', $live], ['Rent', $live], ['RENT', $live], ['old', $gone], ['OLD', $gone]] as [$code, $holder]) {
        [$outcome, $thrown] = qexTry(fn () => qexCreateCategory($x['manager'], ['code' => $code, 'name' => 'n', 'account_id' => $x['operating']]));

        expect($outcome)->toBe('code_in_use@code', $code)
            ->and(qexContext($thrown))->toBe(['holder_id' => $holder], $code);
    }

    expect(qexSnapshot())->toBe($before);

    // Namespaces of their own: an account code ('6100') and a financial account code ('BANK') are free as category codes.
    expect(qexCreateCategory($x['manager'], ['code' => '6100', 'name' => 'n', 'account_id' => $x['operating']])->code)->toBe('6100')
        ->and(qexCreateCategory($x['manager'], ['code' => 'bank', 'name' => 'n', 'account_id' => $x['operating']])->code)->toBe('BANK');
});

// ------------------------------------------------------------------ AC-3: the name

it('trims the name and judges it by characters, 1 to 150, with the text rules (AC-3)', function (mixed $name, ?string $stored) {
    $x = qexWorld();
    $before = qexSnapshot();

    [$outcome] = qexTry(fn () => qexCreateCategory($x['manager'], ['code' => 'N1', 'name' => $name, 'account_id' => $x['operating']]));

    if ($stored === null) {
        expect($outcome)->toBe('validation@name')
            ->and(qexSnapshot())->toBe($before);

        return;
    }

    expect($outcome)->toBe('ok')
        ->and(FinanceSeed::connection()->table('expense_categories')->value('name'))->toBe($stored);
})->with([
    'plain' => ['Fuel', 'Fuel'],
    'trimmed, spaces and Unicode separators' => ["  Fuel \u{00A0}\u{3000}", 'Fuel'],
    'trailing newline is a control character, judged before the trim' => ["Fuel\n", null],
    '150 multibyte characters' => [str_repeat('é', 150), str_repeat('é', 150)],
    '151 multibyte characters' => [str_repeat('é', 151), null],
    '150 ASCII characters' => [str_repeat('a', 150), str_repeat('a', 150)],
    '151 ASCII characters' => [str_repeat('a', 151), null],
    'empty' => ['', null],
    'blank' => ["  \t ", null],
    'null' => [null, null],
    'integer' => [5, null],
    'array' => [['x'], null],
    'tab inside' => ["a\tb", null],
    'null byte' => ["a\0b", null],
    'invalid UTF-8' => ["a\xffb", null],
]);

it('lets two categories share a name (AC-3)', function () {
    $x = qexWorld();

    qexCreateCategory($x['manager'], ['code' => 'A1', 'name' => 'Same', 'account_id' => $x['operating']]);
    qexCreateCategory($x['manager'], ['code' => 'A2', 'name' => 'Same', 'account_id' => $x['other']]);

    expect(FinanceSeed::connection()->table('expense_categories')->where('name', 'Same')->count())->toBe(2);
});

it('reports the first failing check of a create: key, actor, unknown keys, code, name, account shape, then the account, then the code holder (AC-5, D-23)', function () {
    $x = qexWorld();
    $holder = qexCategory($x, 'TAKEN');
    $ok = ['code' => 'FRESH', 'name' => 'n', 'account_id' => $x['operating']];

    // Every stage broken, then one stage fixed at a time, in the order of the spec.
    $chain = array_map(
        static fn (array $body): string => qexTry(fn () => qexCreateCategory($x['manager'], $body))[0],
        [
            ['code' => 'TAKEN!', 'name' => '', 'account_id' => 'bad', 'extra' => 1],
            ['code' => 'TAKEN!', 'name' => '', 'account_id' => 'bad'],
            ['code' => 'TAKEN', 'name' => '', 'account_id' => 'bad'],
            ['code' => 'TAKEN', 'name' => 'ok', 'account_id' => 'bad'],
        ],
    );

    expect($chain)->toBe(['unknown_field@extra', 'invalid_code@code', 'validation@name', 'validation@account_id']);

    // The key comes before everything: a caller without it gets not_permitted whatever the body.
    expect(qexTry(fn () => qexCreateCategory($x['viewer'], ['nonsense' => 1]))[0])->toBe('not_permitted@-');
    // A body whose code is taken, whose account is a revenue account: the account rule comes before the code holder.
    $revenue = FinanceSeed::account('QR1', ['type' => 'revenue', 'subtype' => 'other_income']);
    expect(qexTry(fn () => qexCreateCategory($x['manager'], ['code' => 'TAKEN', 'name' => 'n', 'account_id' => $revenue]))[0])->toBe('expense_account_mismatch@account_id');
    expect(qexTry(fn () => qexCreateCategory($x['manager'], ['code' => 'TAKEN', 'name' => 'n', 'account_id' => $x['operating']]))[0])->toBe('code_in_use@code')
        ->and(qexCreateCategory($x['manager'], $ok)->code)->toBe('FRESH')
        ->and($holder)->not->toBeNull();
});

// ------------------------------------------------------------------ AC-6: update

it('updates only name and account_id, keeps the rest, and the order of the checks is the spec order (AC-6)', function () {
    $x = qexWorld();
    $id = qexCategory($x, 'RENT', ['name' => 'Rent']);
    $before = qexSnapshot();

    // The id is judged before the body; code beats unknown; is_active has its own refusal; any other key is unknown.
    $cases = [
        'malformed id and a bad body' => [['id' => 'zz', 'body' => ['code' => 'X']], 'validation@category_id'],
        'code' => [['id' => $id, 'body' => ['code' => 'NEW']], 'field_immutable@code'],
        'code with an unknown key' => [['id' => $id, 'body' => ['bogus' => 1, 'code' => 'NEW']], 'field_immutable@code'],
        'is_active' => [['id' => $id, 'body' => ['is_active' => false]], 'not_updatable_here@is_active'],
        'unknown key' => [['id' => $id, 'body' => ['name' => 'x', 'colour' => 'red']], 'unknown_field@colour'],
        'empty body' => [['id' => $id, 'body' => []], 'validation@-'],
        'blank name' => [['id' => $id, 'body' => ['name' => ' ']], 'validation@name'],
        'bad name before bad account' => [['id' => $id, 'body' => ['account_id' => 'bad', 'name' => '']], 'validation@name'],
        'bad account shape' => [['id' => $id, 'body' => ['account_id' => 'bad']], 'validation@account_id'],
        'unknown category' => [['id' => strtoupper((string) Str::ulid()), 'body' => ['name' => 'x']], 'expense_category_not_found@category_id'],
    ];

    foreach ($cases as $label => [$call, $expected]) {
        expect(qexTry(fn () => qecUpdate($x['manager'], $call['id'], $call['body']))[0])->toBe($expected, $label);
    }

    expect(qexSnapshot())->toBe($before);

    $view = qecUpdate($x['manager'], strtolower($id), ['name' => '  Renamed  ']);
    expect($view->name)->toBe('Renamed')
        ->and($view->code)->toBe('RENT')
        ->and($view->accountId)->toBe($x['operating']);
});

it('changes the account only while no expense of any status names the category, judging the new account as a create does (AC-6)', function () {
    $x = qexWorld();
    $id = qexCategory($x, 'RENT');
    $cogs = FinanceSeed::account('QC1', ['type' => 'expense', 'subtype' => 'cogs']);

    // Unused: the new account is judged by the rule.
    expect(qexTry(fn () => qecUpdate($x['manager'], $id, ['account_id' => $cogs]))[0])->toBe('expense_account_mismatch@account_id')
        ->and(qecUpdate($x['manager'], $id, ['account_id' => $x['other']])->accountId)->toBe($x['other']);

    // Once any expense names it, in every status, the account is fixed and the count is reported.
    foreach (['submitted', 'approved', 'rejected', 'paid', 'cancelled', 'reversed'] as $i => $status) {
        $category = qexCategory($x, 'U'.$i);
        ExpenseSeed::expense($category, $x['branch'], $x['recorder'], ['status' => $status]);

        $before = qexSnapshot();
        [$outcome, $thrown] = qexTry(fn () => qecUpdate($x['manager'], $category, ['account_id' => $x['other']]));

        expect($outcome)->toBe('category_has_expenses@account_id', $status)
            ->and(qexContext($thrown))->toBe(['count' => 1], $status)
            ->and(qexSnapshot())->toBe($before, $status);

        // The name may still change, and the same account is a no-op that succeeds.
        expect(qecUpdate($x['manager'], $category, ['name' => 'Still renamable '.$i])->name)->toBe('Still renamable '.$i)
            ->and(qecUpdate($x['manager'], $category, ['account_id' => $x['operating']])->accountId)->toBe($x['operating']);
    }

    // The count names how many expenses.
    $many = qexCategory($x, 'MANY');
    ExpenseSeed::expense($many, $x['branch'], $x['recorder']);
    ExpenseSeed::expense($many, $x['branch'], $x['recorder']);
    ExpenseSeed::expense($many, $x['branch'], $x['recorder'], ['status' => 'cancelled']);

    expect(qexContext(qexTry(fn () => qecUpdate($x['manager'], $many, ['account_id' => $x['other']]))[1]))->toBe(['count' => 3]);
});

it('writes nothing for an update whose values equal the stored ones: no row change, no updated_at change, no audit row (AC-6)', function () {
    $x = qexWorld();
    $id = qexCategory($x, 'RENT', ['name' => 'Rent']);
    $before = qexSnapshot();

    $view = qecUpdate($x['manager'], $id, ['name' => ' Rent ', 'account_id' => strtolower($x['operating'])]);

    expect($view->name)->toBe('Rent')
        ->and(qexSnapshot())->toBe($before);
});

it('refuses an update of a deleted category and of an inactive one only as the rules say: an inactive category may be renamed (AC-6, AC-7)', function () {
    $x = qexWorld();
    $inactive = qexCategory($x, 'OFF', ['is_active' => false]);
    $gone = qexCategory($x, 'GONE', ['deleted_at' => FinanceSeed::NOW]);

    expect(qecUpdate($x['manager'], $inactive, ['name' => 'Renamed while off'])->isActive)->toBeFalse()
        ->and(qexTry(fn () => qecUpdate($x['manager'], $gone, ['name' => 'x']))[0])->toBe('expense_category_not_live@category_id');
});

it('writes one audit row per update, with the changed fields before and after and the code, and no description (AC-6, AC-62)', function () {
    $x = qexWorld();
    $id = qexCategory($x, 'RENT', ['name' => 'Rent']);

    qecUpdate($x['manager'], $id, ['account_id' => $x['other'], 'name' => 'Premises']);

    $audit = qexAudit();
    $row = $audit[array_key_last($audit)];

    expect($row['action'])->toBe('expense_category_updated')
        ->and($row['subject_type'])->toBe('expense_category')
        ->and($row['subject_id'])->toBe($id)
        ->and($row['before'])->toBe(['name' => 'Rent', 'account_id' => $x['operating']])
        ->and($row['after'])->toBe(['name' => 'Premises', 'account_id' => $x['other'], 'code' => 'RENT']);
});

// ------------------------------------------------------------------ AC-7, AC-8: deactivate, reactivate, delete

it('deactivates and reactivates with already_inactive and already_active, re-judging the account on reactivation, and a deleted category refuses both (AC-7)', function () {
    $x = qexWorld();
    $id = qexCategory($x, 'RENT');

    expect(qexTry(fn () => qecReactivate($x['manager'], $id))[0])->toBe('already_active@category_id')
        ->and(qecDeactivate($x['manager'], $id)->isActive)->toBeFalse()
        ->and(qexTry(fn () => qecDeactivate($x['manager'], $id))[0])->toBe('already_inactive@category_id');

    // The account was since moved to cost of goods by a raw edit: reactivation re-judges it.
    FinanceSeed::connection()->table('accounts')->where('id', $x['operating'])->update(['subtype' => 'cogs']);
    $before = qexSnapshot();

    expect(qexTry(fn () => qecReactivate($x['manager'], $id))[0])->toBe('expense_account_mismatch@account_id')
        ->and(qexSnapshot())->toBe($before);

    FinanceSeed::connection()->table('accounts')->where('id', $x['operating'])->update(['subtype' => 'operating_expense']);

    // Or deactivated, or deleted, or turned into a header.
    foreach ([['is_active', false, 'account_inactive@account_id'], ['deleted_at', FinanceSeed::NOW, 'account_not_live@account_id'], ['is_postable', false, 'account_not_postable@account_id']] as [$column, $value, $expected]) {
        FinanceSeed::connection()->table('accounts')->where('id', $x['operating'])->update([$column => $value]);
        expect(qexTry(fn () => qecReactivate($x['manager'], $id))[0])->toBe($expected, $column);
        FinanceSeed::connection()->table('accounts')->where('id', $x['operating'])->update([$column => $column === 'deleted_at' ? null : true]);
    }

    expect(qecReactivate($x['manager'], $id)->isActive)->toBeTrue();

    $gone = qexCategory($x, 'GONE', ['deleted_at' => FinanceSeed::NOW]);

    expect(qexTry(fn () => qecDeactivate($x['manager'], $gone))[0])->toBe('expense_category_not_live@category_id')
        ->and(qexTry(fn () => qecReactivate($x['manager'], $gone))[0])->toBe('expense_category_not_live@category_id')
        ->and(qexTry(fn () => qecDeactivate($x['manager'], strtoupper((string) Str::ulid())))[0])->toBe('expense_category_not_found@category_id');
});

it('judges a malformed category id first on deactivate, reactivate, delete and update, before anything is read (AC-6, AC-7, AC-8, D-33)', function (string $operation) {
    $x = qexWorld();
    $before = qexSnapshot();

    foreach (['', 'abc', 123, null, ['x'], str_repeat('A', 27), "01HZ0000000000000000000E21\n"] as $bad) {
        $outcome = qexTry(fn () => match ($operation) {
            'deactivate' => qecDeactivate($x['manager'], $bad),
            'reactivate' => qecReactivate($x['manager'], $bad),
            'delete' => qecDelete($x['manager'], $bad),
            default => qecUpdate($x['manager'], $bad, ['name' => 'x']),
        })[0];

        expect($outcome)->toBe('validation@category_id', $operation.' '.json_encode($bad));
    }

    expect(qexSnapshot())->toBe($before);
})->with(['deactivate', 'reactivate', 'delete', 'update']);

it('deletes an unused category softly, keeps its code reserved and out of the default list, and refuses a second delete (AC-8)', function () {
    $x = qexWorld();
    $id = qexCategory($x, 'RENT');
    $other = qexCategory($x, 'KEEP');

    qecDelete($x['manager'], $id);
    $row = ExpenseSeed::row('expense_categories', $id);

    expect($row['deleted_at'])->not->toBeNull()
        ->and(ExpenseSeed::row('expense_categories', $other)['deleted_at'])->toBeNull()
        ->and(qexTry(fn () => qecDelete($x['manager'], $id))[0])->toBe('expense_category_not_live@category_id')
        ->and(qexTry(fn () => qexCreateCategory($x['manager'], ['code' => 'rent', 'name' => 'n', 'account_id' => $x['operating']]))[0])->toBe('code_in_use@code');

    $audit = array_values(array_filter(qexAudit(), static fn (array $r): bool => $r['action'] === 'expense_category_deleted'));
    expect($audit)->toHaveCount(1)
        ->and($audit[0]['subject_id'])->toBe($id)
        ->and($audit[0]['after'])->toBe(['code' => 'RENT']);
});

it('refuses to delete a category any expense names, whatever its status, with the count, and writes nothing (AC-8)', function () {
    $x = qexWorld();

    foreach (['submitted', 'approved', 'rejected', 'paid', 'cancelled', 'reversed'] as $i => $status) {
        // One expense is enough to refuse: the boundary is one, not two.
        $category = qexCategory($x, 'D'.$i);
        ExpenseSeed::expense($category, $x['branch'], $x['recorder'], ['status' => $status]);
        $before = qexSnapshot();

        [$outcome, $thrown] = qexTry(fn () => qecDelete($x['manager'], $category));

        expect($outcome)->toBe('category_has_expenses@category_id', $status)
            ->and(qexContext($thrown))->toBe(['count' => 1], $status)
            ->and(qexSnapshot())->toBe($before, $status);
    }

    // The count names every expense, of any status.
    $many = qexCategory($x, 'MANY');
    ExpenseSeed::expense($many, $x['branch'], $x['recorder'], ['status' => 'cancelled']);
    ExpenseSeed::expense($many, $x['branch'], $x['recorder'], ['status' => 'rejected']);

    expect(qexContext(qexTry(fn () => qecDelete($x['manager'], $many))[1]))->toBe(['count' => 2]);
});

it('lets an inactive category carry its existing expenses through approve and pay, and refuses only a new record against it (AC-7, D-4)', function () {
    $x = qexWorld();
    $category = qexCategory($x, 'RENT');
    $recorded = qexRecord($x['recorder'], qexRecordBody($x, $category))->expenseId;

    qecDeactivate($x['manager'], $category);

    expect(qexTry(fn () => qexRecord($x['recorder'], qexRecordBody($x, $category)))[0])->toBe('expense_category_inactive@category_id');

    qexApprove($x['approver'], $recorded);
    $paid = qexPay($x['payer'], qexPayBody($recorded, $x['faBank']));

    expect($paid->status)->toBe('paid');
});

it('judges every category write on the key first: a caller with another expense key gets not_permitted whatever the id or body (AC-61)', function () {
    $x = qexWorld();
    $id = qexCategory($x, 'RENT');
    $before = qexSnapshot();

    foreach (['recorder', 'approver', 'canceller', 'payer', 'reverser', 'viewer'] as $who) {
        foreach ([
            fn () => qexCreateCategory($x[$who], ['junk' => 1]),
            fn () => qecUpdate($x[$who], 'junk', ['junk' => 1]),
            fn () => qecDeactivate($x[$who], 'junk'),
            fn () => qecReactivate($x[$who], 'junk'),
            fn () => qecDelete($x[$who], 'junk'),
            fn () => qecDelete($x[$who], $id),
        ] as $call) {
            expect(qexTry($call)[0])->toBe('not_permitted@-', $who);
        }
    }

    expect(qexSnapshot())->toBe($before);
});

it('writes exactly one audit row per category operation, with the action, the subject and the values the spec lists and never more (AC-62, AC-63)', function () {
    $x = qexWorld();
    $id = qexCategory($x, 'RENT', ['name' => 'Rent']);
    $rows = [];
    $step = function (callable $operation) use (&$rows): void {
        $before = FinanceSeed::connection()->table('audit_logs')->count();
        $operation();
        $now = qexAudit();

        expect($now)->toHaveCount($before + 1);

        $rows[] = $now[array_key_last($now)];
    };

    $step(fn () => qecDeactivate($x['manager'], $id));
    $step(fn () => qecReactivate($x['manager'], $id));
    $step(fn () => qecUpdate($x['manager'], $id, ['name' => 'Premises']));
    $step(fn () => qecDelete($x['manager'], $id));

    expect(array_column($rows, 'action'))->toBe(['expense_category_deactivated', 'expense_category_reactivated', 'expense_category_updated', 'expense_category_deleted']);

    foreach ($rows as $row) {
        expect($row['module'])->toBe('finance')
            ->and($row['subject_type'])->toBe('expense_category')
            ->and($row['subject_id'])->toBe($id)
            ->and($row['actor_id'])->toBe($x['manager']);
    }

    expect($rows[0]['before'])->toBe(['is_active' => true])
        ->and($rows[0]['after'])->toBe(['code' => 'RENT', 'is_active' => false])
        ->and($rows[1]['before'])->toBe(['is_active' => false])
        ->and($rows[1]['after'])->toBe(['code' => 'RENT', 'is_active' => true])
        ->and($rows[2]['before'])->toBe(['name' => 'Rent'])
        ->and($rows[2]['after'])->toBe(['name' => 'Premises', 'code' => 'RENT'])
        ->and($rows[3]['after'])->toBe(['code' => 'RENT']);

    // A refusal, a no-op and a read write none.
    $before = FinanceSeed::connection()->table('audit_logs')->count();
    qexTry(fn () => qecDelete($x['manager'], $id));
    qexTry(fn () => qecDeactivate($x['manager'], 'bad'));

    expect(FinanceSeed::connection()->table('audit_logs')->count())->toBe($before);
});
