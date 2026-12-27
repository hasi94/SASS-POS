<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Features\UpdateFinancialAccount;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Cash\FinancialAccountView;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Features\UpdateFinancialAccount\UpdateFinancialAccount;
use Flexipos\Finance\Features\UpdateFinancialAccount\UpdateFinancialAccountHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\FinanceRefusals;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-042 plan step D2 - UpdateFinancialAccount (AC-24, AC-25, AC-72, AC-73,
| AC-74, Q-4 a and b)
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/cash-fixture.php';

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
function ufaUpdate(?string $actor, mixed $id, array $body): FinancialAccountView
{
    return app(UpdateFinancialAccountHandler::class)->handle(new UpdateFinancialAccount($id, $body, $actor));
}

/**
 * A till and a bank account, written raw, with the world they map onto.
 *
 * @return array{w: array<string, mixed>, till: string, bank: string}
 */
function ufaWorld(): array
{
    $w = cashWorld();

    return [
        'w' => $w,
        'till' => CashSeed::financialAccount($w['cash'], ['code' => 'TILL', 'name' => 'Front till', 'allow_negative' => true, 'notes' => 'old note']),
        'bank' => CashSeed::financialAccount($w['bank'], [
            'code' => 'BANK', 'type' => 'bank', 'name' => 'Main bank', 'bank_name' => 'Sampath', 'account_no' => '123456789012', 'iban' => 'LK12ABCD', 'swift' => 'BCEYLKLX',
        ]),
    ];
}

it('changes only the four field groups, stamps updated_at and writes one audit row (AC-24, AC-72)', function () {
    $x = ufaWorld();
    $before = CashSeed::financialAccountRow($x['till']);

    $view = ufaUpdate($x['w']['actor'], $x['till'], ['name' => '  Front till (renamed) ', 'notes' => null, 'allow_negative' => false]);

    $after = CashSeed::financialAccountRow($x['till']);

    expect($after)->toBe(array_merge($before, [
        'name' => 'Front till (renamed)',
        'notes' => null,
        'allow_negative' => 0,
        'updated_at' => '2026-11-10 10:00:00.000',
    ]))->and($view->name)->toBe('Front till (renamed)')
        ->and($view->notes)->toBeNull()
        ->and($view->allowNegative)->toBeFalse()
        ->and($view->balance)->toBe('0.0000');

    $audit = FinanceSeed::onlyAuditRow();

    expect($audit)->toMatchArray([
        'module' => 'finance',
        'action' => 'financial_account_updated',
        'subject_type' => 'financial_account',
        'subject_id' => $x['till'],
        'actor_id' => $x['w']['actor'],
        'before' => null,
    ])->and($audit['after'])->toBe(['changes' => [
        'name' => ['before' => 'Front till', 'after' => 'Front till (renamed)'],
        'notes' => ['before' => 'old note', 'after' => null],
        'allow_negative' => ['before' => true, 'after' => false],
    ]]);
});

it('writes nothing, and no audit row, when every supplied value equals the stored one (Q-4 a)', function () {
    $x = ufaWorld();
    $before = CashSeed::financialAccountRow($x['till']);

    $view = ufaUpdate($x['w']['actor'], $x['till'], ['name' => 'Front till', 'allow_negative' => true]);

    expect(CashSeed::financialAccountRow($x['till']))->toBe($before)
        ->and($view->name)->toBe('Front till')
        ->and(cashState()['audit'])->toBe(0);
});

it('names every field that never changes before it looks at an unknown one, and refuses an empty body (AC-24, Q-4 b)', function () {
    $x = ufaWorld();
    $before = CashSeed::financialAccountRow($x['till']);

    $immutable = FinanceRefusals::expect(
        FinanceRefusal::FieldImmutable,
        fn () => ufaUpdate($x['w']['actor'], $x['till'], ['code' => 'X', 'type' => 'bank', 'account_id' => $x['w']['bank'], 'branch_id' => null, 'currency' => 'LKR']),
    );

    expect($immutable->context)->toBe(['fields' => ['code', 'type', 'account_id', 'branch_id']]);

    $unknown = FinanceRefusals::expect(FinanceRefusal::UnknownField, fn () => ufaUpdate($x['w']['actor'], $x['till'], ['name' => 'x', 'is_active' => false, 'balance' => '1']));

    expect($unknown->context)->toBe(['fields' => ['is_active', 'balance']]);

    FinanceRefusals::expect(FinanceRefusal::Validation, fn () => ufaUpdate($x['w']['actor'], $x['till'], []));

    expect(CashSeed::financialAccountRow($x['till']))->toBe($before)->and(cashState()['audit'])->toBe(0);
});

it('refuses an unknown, a malformed and a soft-deleted account, and renames an inactive one (AC-24)', function () {
    $x = ufaWorld();
    $inactive = CashSeed::financialAccount(FinanceSeed::account('1012', ['subtype' => 'cash']), ['code' => 'OFF', 'is_active' => false]);
    $gone = CashSeed::financialAccount(FinanceSeed::account('1013', ['subtype' => 'cash']), ['code' => 'GONE', 'deleted_at' => FinanceSeed::NOW]);

    expect(FinanceRefusals::expect(FinanceRefusal::FinancialAccountNotFound, fn () => ufaUpdate($x['w']['actor'], strtoupper((string) Str::ulid()), ['name' => 'x']))->field)->toBe('financial_account_id');
    FinanceRefusals::expect(FinanceRefusal::Validation, fn () => ufaUpdate($x['w']['actor'], 'not-an-id', ['name' => 'x']));
    FinanceRefusals::expect(FinanceRefusal::FinancialAccountNotLive, fn () => ufaUpdate($x['w']['actor'], $gone, ['name' => 'x']));

    $view = ufaUpdate($x['w']['actor'], $inactive, ['name' => 'Renamed while inactive']);

    expect($view->name)->toBe('Renamed while inactive')->and($view->isActive)->toBeFalse();
});

it('refuses turning allow_negative off while the balance is below zero, carrying the balance, and allows it at or above zero (AC-25)', function () {
    $x = ufaWorld();
    $period = $x['w']['periods'][3];

    // Debit the sales account, credit the till's ledger account: -5.0000.
    CashSeed::entry($period, '2026-03-02', [[$x['w']['sales'], '5.0000', '0.0000'], [$x['w']['cash'], '0.0000', '5.0000']]);
    $before = CashSeed::financialAccountRow($x['till']);

    $refused = FinanceRefusals::expect(FinanceRefusal::BalanceNegative, fn () => ufaUpdate($x['w']['actor'], $x['till'], ['allow_negative' => false]));

    expect($refused->context)->toBe(['balance' => '-5.0000'])
        ->and($refused->field)->toBe('allow_negative')
        ->and(CashSeed::financialAccountRow($x['till']))->toBe($before)
        ->and(cashState()['audit'])->toBe(0);

    // Turning it on is always allowed, and a name change is not held up by the balance.
    expect(ufaUpdate($x['w']['actor'], $x['till'], ['name' => 'Still negative', 'allow_negative' => true])->balance)->toBe('-5.0000');

    CashSeed::entry($period, '2026-03-03', [[$x['w']['cash'], '5.0000', '0.0000'], [$x['w']['sales'], '0.0000', '5.0000']]);

    expect(ufaUpdate($x['w']['actor'], $x['till'], ['allow_negative' => false])->allowNegative)->toBeFalse();
});

it('audits a bank detail by field name only and never by value (AC-73)', function () {
    $x = ufaWorld();

    ufaUpdate($x['w']['actor'], $x['bank'], ['account_no' => '999988887777', 'iban' => null, 'swift' => 'abcdlklx', 'bank_name' => 'Commercial']);

    $audit = FinanceSeed::onlyAuditRow();

    expect($audit['after'])->toBe(['changes' => [
        'account_no' => ['changed' => true],
        'iban' => ['changed' => true],
        'swift' => ['changed' => true],
        'bank_name' => ['before' => 'Sampath', 'after' => 'Commercial'],
    ]]);

    $everything = json_encode(FinanceSeed::audit(), JSON_THROW_ON_ERROR);

    foreach (['999988887777', '123456789012', 'LK12ABCD', 'BCEYLKLX', 'ABCDLKLX', 'abcdlklx'] as $secret) {
        expect(str_contains($everything, $secret))->toBeFalse("[{$secret}] reached an audit row");
    }

    expect(CashSeed::financialAccountRow($x['bank']))->toMatchArray(['account_no' => '999988887777', 'iban' => null, 'swift' => 'ABCDLKLX', 'bank_name' => 'Commercial']);
});

it('refuses a bank detail on a cash drawer or petty cash account, naming the field, and accepts clearing one (AC-12, AC-24)', function () {
    $x = ufaWorld();
    $before = CashSeed::financialAccountRow($x['till']);

    $refused = FinanceRefusals::expect(FinanceRefusal::Validation, fn () => ufaUpdate($x['w']['actor'], $x['till'], ['bank_name' => 'Sampath', 'iban' => 'LK12']));

    expect($refused->field)->toBe('bank_name')
        ->and(CashSeed::financialAccountRow($x['till']))->toBe($before);

    ufaUpdate($x['w']['actor'], $x['till'], ['iban' => '   ']);

    expect(CashSeed::financialAccountRow($x['till']))->toBe($before);
});

it('refuses without finance.cash.manage first, before the body is read or any cash table is touched (AC-70)', function () {
    $x = ufaWorld();
    $viewer = FinanceSeed::actor('viewer', FinancePermissions::CASH_VIEW);

    foreach ([$viewer, null] as $actor) {
        [$statements, $thrown] = cashStatements(fn () => ufaUpdate($actor, 'not-an-id', ['id' => 'x']));

        expect(($thrown instanceof FinanceRefused ? $thrown->reason : null))->toBe(FinanceRefusal::NotPermitted)
            ->and(cashStatementsOn($statements, 'financial_accounts'))->toBe([])
            ->and(cashStatementsOn($statements, 'journal_lines'))->toBe([]);
    }

    expect(cashState()['audit'])->toBe(0)->and($x['till'])->not->toBe('');
});
