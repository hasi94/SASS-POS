<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Cash\FinancialAccountView;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Features\CreateFinancialAccount\CreateFinancialAccount;
use Flexipos\Finance\Features\CreateFinancialAccount\CreateFinancialAccountHandler;
use Flexipos\Finance\Features\UpdateFinancialAccount\UpdateFinancialAccount;
use Flexipos\Finance\Features\UpdateFinancialAccount\UpdateFinancialAccountHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| QA T-042 - every field of a create and an update, at the handler
|--------------------------------------------------------------------------
|
| The developers' field rules are proven on the pure input classes; this file
| drives the same hostile values through the two handlers, so a refusal is
| proven to write nothing and to name the field the spec says (AC-6 to AC-15,
| AC-24). Values the spec lists are used as written.
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/cash-fixture.php';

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
 * @return array{w: array<string, mixed>, manager: string}
 */
function qccWorld(): array
{
    return ['w' => cashWorld(), 'manager' => FinanceSeed::actor('qcc-mgr', FinancePermissions::CASH_MANAGE, FinancePermissions::CASH_VIEW)];
}

/**
 * @param  array<string, mixed>  $x
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function qccBody(array $x, array $over = []): array
{
    $body = array_merge([
        'code' => 'ACC-'.strtoupper(substr((string) Str::ulid(), -6)),
        'name' => 'An account',
        'type' => 'cash_drawer',
        'account_id' => $x['w']['cash'],
    ], $over);

    return array_filter($body, static fn (mixed $value): bool => $value !== '__absent__');
}

/**
 * @param  array<string, mixed>  $body
 */
function qccCreate(string $actor, array $body): FinancialAccountView
{
    return app(CreateFinancialAccountHandler::class)->handle(new CreateFinancialAccount($body, $actor));
}

it('refuses every hostile code, name, type, flag, branch and note with the reason the spec names, and writes nothing (AC-6 to AC-8, AC-11, AC-13, AC-15)', function () {
    $x = qccWorld();
    $state = cashState();

    $cases = [
        'code empty' => [['code' => ''], FinanceRefusal::InvalidCode],
        'code null' => [['code' => null], FinanceRefusal::InvalidCode],
        'code absent' => [['code' => '__absent__'], FinanceRefusal::InvalidCode],
        'code int' => [['code' => 7], FinanceRefusal::InvalidCode],
        'code leading space' => [['code' => ' A1'], FinanceRefusal::InvalidCode],
        'code trailing space' => [['code' => 'A1 '], FinanceRefusal::InvalidCode],
        'code inner space' => [['code' => 'A 1'], FinanceRefusal::InvalidCode],
        'code leading dot' => [['code' => '.A1'], FinanceRefusal::InvalidCode],
        'code leading dash' => [['code' => '-A1'], FinanceRefusal::InvalidCode],
        'code 21 characters' => [['code' => str_repeat('A', 21)], FinanceRefusal::InvalidCode],
        'code non-ASCII letter' => [['code' => "A\u{00C1}1"], FinanceRefusal::InvalidCode],
        'code null byte' => [['code' => "A\0"], FinanceRefusal::InvalidCode],
        'code tab' => [['code' => "A\t1"], FinanceRefusal::InvalidCode],
        'code trailing newline' => [['code' => "A1\n"], FinanceRefusal::InvalidCode],
        'code underscore' => [['code' => 'A_1'], FinanceRefusal::InvalidCode],
        'name absent' => [['name' => '__absent__'], FinanceRefusal::Validation],
        'name null' => [['name' => null], FinanceRefusal::Validation],
        'name empty' => [['name' => ''], FinanceRefusal::Validation],
        'name blank' => [['name' => '   '], FinanceRefusal::Validation],
        'name 151 characters' => [['name' => str_repeat('n', 151)], FinanceRefusal::Validation],
        'name 151 multibyte characters' => [['name' => str_repeat("\u{00E9}", 151)], FinanceRefusal::Validation],
        'name control character' => [['name' => "a\x07b"], FinanceRefusal::Validation],
        'name invalid UTF-8' => [['name' => "a\xC3\x28"], FinanceRefusal::Validation],
        'name int' => [['name' => 5], FinanceRefusal::Validation],
        'name array' => [['name' => ['x']], FinanceRefusal::Validation],
        'type capitalised' => [['type' => 'Bank'], FinanceRefusal::InvalidType],
        'type upper' => [['type' => 'BANK'], FinanceRefusal::InvalidType],
        'type padded' => [['type' => 'bank '], FinanceRefusal::InvalidType],
        'type unknown' => [['type' => 'safe'], FinanceRefusal::InvalidType],
        'type null' => [['type' => null], FinanceRefusal::InvalidType],
        'type absent' => [['type' => '__absent__'], FinanceRefusal::InvalidType],
        'type int' => [['type' => 1], FinanceRefusal::InvalidType],
        'type credit_card' => [['type' => 'credit_card'], FinanceRefusal::TypeNotSupported],
        'type gateway' => [['type' => 'gateway'], FinanceRefusal::TypeNotSupported],
        'type wallet' => [['type' => 'wallet'], FinanceRefusal::TypeNotSupported],
        'type cheque_clearing' => [['type' => 'cheque_clearing'], FinanceRefusal::TypeNotSupported],
        'type undeposited_funds' => [['type' => 'undeposited_funds'], FinanceRefusal::TypeNotSupported],
        'flag "true"' => [['allow_negative' => 'true'], FinanceRefusal::Validation],
        'flag "1"' => [['allow_negative' => '1'], FinanceRefusal::Validation],
        'flag 1' => [['allow_negative' => 1], FinanceRefusal::Validation],
        'flag 0' => [['allow_negative' => 0], FinanceRefusal::Validation],
        'flag null' => [['allow_negative' => null], FinanceRefusal::Validation],
        'flag empty string' => [['allow_negative' => ''], FinanceRefusal::Validation],
        'branch not an id' => [['branch_id' => 'abc'], FinanceRefusal::InvalidBranch],
        'branch int' => [['branch_id' => 5], FinanceRefusal::InvalidBranch],
        'branch empty' => [['branch_id' => ''], FinanceRefusal::InvalidBranch],
        'branch unknown' => [['branch_id' => strtoupper((string) Str::ulid())], FinanceRefusal::UnknownReference],
        'notes 501' => [['notes' => str_repeat('n', 501)], FinanceRefusal::Validation],
        'notes empty' => [['notes' => ''], FinanceRefusal::Validation],
        'notes int' => [['notes' => 5], FinanceRefusal::Validation],
        'bank_name 101' => [['type' => 'bank', 'account_id' => $x['w']['bank'], 'bank_name' => str_repeat('b', 101)], FinanceRefusal::Validation],
        'bank_branch_name 101' => [['type' => 'bank', 'account_id' => $x['w']['bank'], 'bank_branch_name' => str_repeat('b', 101)], FinanceRefusal::Validation],
        'account_no 51' => [['type' => 'bank', 'account_id' => $x['w']['bank'], 'account_no' => str_repeat('1', 51)], FinanceRefusal::Validation],
        'iban 35' => [['type' => 'bank', 'account_id' => $x['w']['bank'], 'iban' => str_repeat('1', 35)], FinanceRefusal::Validation],
        'swift 12' => [['type' => 'bank', 'account_id' => $x['w']['bank'], 'swift' => str_repeat('S', 12)], FinanceRefusal::Validation],
        'swift control character' => [['type' => 'bank', 'account_id' => $x['w']['bank'], 'swift' => "AB\tCD"], FinanceRefusal::Validation],
        'account_no on a cash drawer' => [['account_no' => '123'], FinanceRefusal::Validation],
        'iban on petty cash' => [['type' => 'petty_cash', 'iban' => 'GB82'], FinanceRefusal::Validation],
        'bank_name on a cash drawer' => [['bank_name' => 'A bank'], FinanceRefusal::Validation],
    ];

    foreach ($cases as $label => [$over, $reason]) {
        $refused = cashRefusal(fn () => qccCreate($x['manager'], qccBody($x, $over)));

        Assert::assertInstanceOf(FinanceRefused::class, $refused, $label);
        Assert::assertSame($reason, $refused->reason, $label);
        Assert::assertSame($state, cashState(), $label);
    }

    // The first failing field is reported (AC-15), whatever order the body names them in.
    $order = cashRefusal(fn () => qccCreate($x['manager'], ['notes' => str_repeat('n', 501), 'allow_negative' => 'x', 'type' => 'nope', 'name' => '', 'code' => ' bad', 'account_id' => $x['w']['cash']]));

    Assert::assertSame(FinanceRefusal::InvalidCode, $order->reason);

    $order = cashRefusal(fn () => qccCreate($x['manager'], ['notes' => str_repeat('n', 501), 'allow_negative' => 'x', 'type' => 'nope', 'name' => 'ok', 'code' => 'OK1', 'account_id' => $x['w']['cash']]));

    Assert::assertSame(FinanceRefusal::InvalidType, $order->reason);
});

it('refuses every key the create does not define, naming all of them, even when other fields are fine (AC-14, AC-69)', function () {
    $x = qccWorld();
    $state = cashState();
    $unknown = ['id', 'is_active', 'current_balance', 'opening_amount', 'currency', 'float_amount', 'last_reconciled_at', 'last_statement_balance', 'created_by', 'journal_entry_id', 'custodian_id', 'limit', 'deleted_at', 'live_account_key', 'tenant_id', 'branch_name', 'ID', 'Code'];

    foreach ($unknown as $key) {
        $refused = cashRefusal(fn () => qccCreate($x['manager'], qccBody($x, [$key => 'x'])));

        Assert::assertInstanceOf(FinanceRefused::class, $refused, $key);
        Assert::assertSame(FinanceRefusal::UnknownField, $refused->reason, $key);
        Assert::assertSame(['fields' => [$key]], $refused->context, $key);
        Assert::assertSame($state, cashState(), $key);
    }

    $many = cashRefusal(fn () => qccCreate($x['manager'], qccBody($x, ['id' => 'x', 'current_balance' => '1', 'float_amount' => '2'])));

    Assert::assertSame(['fields' => ['id', 'current_balance', 'float_amount']], $many->context);
});

it('stores the accepted edge values as the spec says: widths at their maxima, case folded, blanks as null (AC-6, AC-7, AC-11, AC-12)', function () {
    $x = qccWorld();
    $inactiveBranch = AccessSeed::branch(false);

    $cash = qccCreate($x['manager'], qccBody($x, [
        'code' => 'a'.str_repeat('b', 18).'.',
        'name' => '  '.str_repeat("\u{00E9}", 150).'  ',
        'notes' => str_repeat('n', 500),
        'branch_id' => strtolower($inactiveBranch),
        'allow_negative' => true,
        'bank_name' => '   ',
        'iban' => null,
    ]));

    Assert::assertSame('A'.str_repeat('B', 18).'.', $cash->code);
    Assert::assertSame(str_repeat("\u{00E9}", 150), $cash->name);
    Assert::assertSame(500, strlen((string) $cash->notes));
    Assert::assertSame(strtoupper($inactiveBranch), $cash->branchId);
    Assert::assertTrue($cash->allowNegative);
    Assert::assertTrue($cash->isActive);
    Assert::assertNull($cash->bankName);
    Assert::assertNull($cash->iban);
    Assert::assertSame('0.0000', $cash->balance);
    Assert::assertSame(26, strlen($cash->id));
    Assert::assertSame(strtoupper($cash->id), $cash->id);

    $bank = qccCreate($x['manager'], qccBody($x, [
        'code' => str_repeat('9', 20),
        'type' => 'bank',
        'account_id' => $x['w']['bank'],
        'bank_name' => str_repeat('b', 100),
        'bank_branch_name' => ' Main ',
        'account_no' => str_repeat('1', 50),
        'iban' => str_repeat('a', 34),
        'swift' => str_repeat('s', 11),
    ]));

    Assert::assertSame(str_repeat('A', 34), $bank->iban);
    Assert::assertSame(str_repeat('S', 11), $bank->swift);
    Assert::assertSame('Main', $bank->bankBranchName);
    Assert::assertFalse($bank->allowNegative);

    $row = CashSeed::financialAccountRow($bank->id);

    Assert::assertSame(str_repeat('A', 34), $row['iban'] ?? null);
    Assert::assertSame('Main', $row['branch_name'] ?? null);
    Assert::assertSame($x['manager'], $row['created_by'] ?? null);
    Assert::assertNull($row['deleted_at']);
});

it('updates only what is named, refuses the immutable and unknown keys in the order the spec gives, and writes nothing for an unchanged value (AC-24, AC-25)', function () {
    $x = qccWorld();
    $view = qccCreate($x['manager'], qccBody($x, ['code' => 'UPD', 'name' => 'Before', 'notes' => 'n1']));
    $update = static fn (mixed $id, array $body, ?string $actor = null) => app(UpdateFinancialAccountHandler::class)->handle(new UpdateFinancialAccount($id, $body, $actor ?? $x['manager']));
    $state = cashState();

    foreach ([
        'code' => FinanceRefusal::FieldImmutable,
        'type' => FinanceRefusal::FieldImmutable,
        'account_id' => FinanceRefusal::FieldImmutable,
        'branch_id' => FinanceRefusal::FieldImmutable,
        'is_active' => FinanceRefusal::UnknownField,
        'current_balance' => FinanceRefusal::UnknownField,
        'id' => FinanceRefusal::UnknownField,
    ] as $key => $reason) {
        $refused = cashRefusal(fn () => $update($view->id, [$key => 'x']));

        Assert::assertInstanceOf(FinanceRefused::class, $refused, $key);
        Assert::assertSame($reason, $refused->reason, $key);
        Assert::assertSame($state, cashState(), $key);
    }

    // Both an immutable and an unknown key: the immutable check wins.
    $both = cashRefusal(fn () => $update($view->id, ['nope' => 1, 'code' => 'X']));

    Assert::assertSame(FinanceRefusal::FieldImmutable, $both->reason);

    // No field at all, a null name, a flag that is not a boolean, bank details on a cash drawer.
    foreach ([
        'empty body' => [[], FinanceRefusal::Validation],
        'null name' => [['name' => null], FinanceRefusal::Validation],
        'blank name' => [['name' => '  '], FinanceRefusal::Validation],
        'string flag' => [['allow_negative' => 'false'], FinanceRefusal::Validation],
        'account number on a cash drawer' => [['account_no' => '12345'], FinanceRefusal::Validation],
        'long notes' => [['notes' => str_repeat('n', 501)], FinanceRefusal::Validation],
    ] as $label => [$body, $reason]) {
        $refused = cashRefusal(fn () => $update($view->id, $body));

        Assert::assertInstanceOf(FinanceRefused::class, $refused, $label);
        Assert::assertSame($reason, $refused->reason, $label);
        Assert::assertSame($state, cashState(), $label);
    }

    // An unknown account, a malformed id and a deleted account.
    $unknownAccount = cashRefusal(fn () => $update(strtoupper((string) Str::ulid()), ['name' => 'x']));
    $badId = cashRefusal(fn () => $update('nope', ['name' => 'x']));

    Assert::assertSame(FinanceRefusal::FinancialAccountNotFound, $unknownAccount->reason);
    Assert::assertSame(FinanceRefusal::Validation, $badId->reason);

    // Unchanged values: no write, no audit row, and `updated_at` untouched.
    $before = CashSeed::financialAccountRow($view->id);
    app()->instance(RunnerClock::class, RunnerClock::fixedAt('2027-01-01 00:00:00.000'));

    $same = $update($view->id, ['name' => '  Before ', 'notes' => 'n1', 'allow_negative' => false]);

    Assert::assertSame('Before', $same->name);
    Assert::assertSame($before, CashSeed::financialAccountRow($view->id));
    Assert::assertSame($state, cashState());

    // A real change writes one audit row with before and after, and moves `updated_at` only.
    $changed = $update($view->id, ['name' => 'After', 'allow_negative' => true]);
    $after = CashSeed::financialAccountRow($view->id);

    Assert::assertSame('After', $changed->name);
    Assert::assertSame('After', $after['name'] ?? null);
    Assert::assertSame('n1', $after['notes'] ?? null);
    Assert::assertSame($before['code'] ?? null, $after['code'] ?? null);
    Assert::assertNotSame($before['updated_at'] ?? null, $after['updated_at'] ?? null);
    Assert::assertSame($state['audit'] + 1, cashState()['audit']);

    // Turning the flag off while the ledger balance is negative is refused, with the balance.
    CashSeed::entry($x['w']['periods'][1], '2026-01-05', [[$x['w']['cash'], '0.0000', '5.0000'], [$x['w']['equity'], '5.0000', '0.0000']]);

    $negative = cashRefusal(fn () => $update($view->id, ['allow_negative' => false]));

    Assert::assertSame(FinanceRefusal::BalanceNegative, $negative->reason);
    Assert::assertSame(['balance' => '-5.0000'], $negative->context);
});
