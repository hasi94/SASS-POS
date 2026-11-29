<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Features\GetFinancialAccount;

use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Cash\FinancialAccountView;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Features\GetFinancialAccount\GetFinancialAccount;
use Flexipos\Finance\Features\GetFinancialAccount\GetFinancialAccountHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\FinanceRefusals;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-042 plan step D3 - GetFinancialAccount (AC-32, AC-33, AC-36, AC-70)
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/cash-fixture.php';

beforeEach(function () {
    AccessTenantFixture::boot();
    financeEnterTenant();
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

function gfaGet(?string $actor, mixed $id, mixed $asOf = null): FinancialAccountView
{
    return app(GetFinancialAccountHandler::class)->handle(new GetFinancialAccount($id, $asOf, $actor));
}

/**
 * A bank account with details and two postings on its ledger account.
 *
 * @return array{w: array<string, mixed>, bank: string, branch: string}
 */
function gfaWorld(): array
{
    $w = cashWorld();
    $branch = AccessSeed::branch();
    $bank = CashSeed::financialAccount($w['bank'], [
        'code' => 'BANK', 'type' => 'bank', 'name' => 'Main bank', 'branch_id' => strtoupper($branch), 'bank_name' => 'Sampath', 'branch_name' => 'Fort',
        'account_no' => '123456789012', 'iban' => 'LK12ABCD0123456789', 'swift' => 'BCEYLKLX', 'notes' => 'Salary account', 'allow_negative' => true,
    ]);

    CashSeed::entry($w['periods'][3], '2026-03-02', [[$w['bank'], '10.0000', '0.0000'], [$w['sales'], '0.0000', '10.0000']]);
    CashSeed::entry($w['periods'][3], '2026-03-20', [[$w['bank'], '5.5000', '0.0000'], [$w['sales'], '0.0000', '5.5000']]);

    return ['w' => $w, 'bank' => $bank, 'branch' => $branch];
}

it('returns the account with its stored fields and its balance (AC-32)', function () {
    $x = gfaWorld();

    $view = gfaGet($x['w']['actor'], strtolower($x['bank']));

    expect($view)->toBeInstanceOf(FinancialAccountView::class)
        ->and($view->id)->toBe($x['bank'])
        ->and($view->code)->toBe('BANK')
        ->and($view->name)->toBe('Main bank')
        ->and($view->type->value)->toBe('bank')
        ->and($view->ledgerAccountId)->toBe($x['w']['bank'])
        ->and($view->branchId)->toBe(strtoupper($x['branch']))
        ->and($view->bankName)->toBe('Sampath')
        ->and($view->bankBranchName)->toBe('Fort')
        ->and($view->isActive)->toBeTrue()
        ->and($view->allowNegative)->toBeTrue()
        ->and($view->notes)->toBe('Salary account')
        ->and($view->createdAt)->toBe(FinanceSeed::NOW)
        ->and($view->deletedAt)->toBeNull()
        ->and($view->balance)->toBe('15.5000')
        ->and($view->balanceAsOf)->toBeNull();
});

it('masks account_no and iban for a caller who only holds view, and shows them in full with manage (AC-32, D-14)', function () {
    $x = gfaWorld();
    $viewer = FinanceSeed::actor('viewer', FinancePermissions::CASH_VIEW);
    $manager = FinanceSeed::actor('manager', FinancePermissions::CASH_VIEW, FinancePermissions::CASH_MANAGE);

    $masked = gfaGet($viewer, $x['bank']);
    $full = gfaGet($manager, $x['bank']);

    expect($masked->accountNo)->toBe('********9012')
        ->and($masked->iban)->toBe('**************6789')
        ->and($masked->swift)->toBe('BCEYLKLX')
        ->and($full->accountNo)->toBe('123456789012')
        ->and($full->iban)->toBe('LK12ABCD0123456789');
});

it('reads the balance up to and including balance_as_of, and refuses a malformed date before any read (AC-33, AC-36)', function () {
    $x = gfaWorld();

    expect(gfaGet($x['w']['actor'], $x['bank'], '2026-03-01')->balance)->toBe('0.0000')
        ->and(gfaGet($x['w']['actor'], $x['bank'], '2026-03-02')->balance)->toBe('10.0000')
        ->and(gfaGet($x['w']['actor'], $x['bank'], '2026-03-19')->balance)->toBe('10.0000')
        ->and(gfaGet($x['w']['actor'], $x['bank'], '2026-03-20')->balance)->toBe('15.5000')
        ->and(gfaGet($x['w']['actor'], $x['bank'], '2030-01-01')->balance)->toBe('15.5000')
        ->and(gfaGet($x['w']['actor'], $x['bank'], '2026-03-19')->balanceAsOf)->toBe('2026-03-19');

    foreach (['2026-02-30', '2026-3-1', '2026-03-01 10:00:00', 20260301, ''] as $bad) {
        [$statements, $thrown] = cashStatements(fn () => gfaGet($x['w']['actor'], $x['bank'], $bad));

        expect($thrown)->toBeInstanceOf(FinanceRefused::class)
            ->and($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::InvalidDate)
            ->and(cashStatementsOn($statements, 'financial_accounts'))->toBe([])
            ->and(cashStatementsOn($statements, 'journal_lines'))->toBe([]);
    }
});

it('shows a soft-deleted account with its deleted_at, and refuses an unknown or malformed id (AC-32)', function () {
    $x = gfaWorld();
    $gone = CashSeed::financialAccount(FinanceSeed::account('1013', ['subtype' => 'cash']), ['code' => 'GONE', 'deleted_at' => '2026-05-01 00:00:00.000']);

    expect(gfaGet($x['w']['actor'], $gone)->deletedAt)->toBe('2026-05-01 00:00:00.000');

    expect(FinanceRefusals::expect(FinanceRefusal::FinancialAccountNotFound, fn () => gfaGet($x['w']['actor'], strtoupper((string) Str::ulid())))->field)->toBe('financial_account_id');
    FinanceRefusals::expect(FinanceRefusal::Validation, fn () => gfaGet($x['w']['actor'], 'nope'));
});

it('needs finance.cash.view, and no other key grants it (AC-32, AC-70)', function () {
    $x = gfaWorld();
    $others = FinanceSeed::actor('others', FinancePermissions::CASH_MANAGE, FinancePermissions::CASH_TRANSFER, FinancePermissions::CASH_REVERSE, FinancePermissions::JOURNAL_VIEW, FinancePermissions::ACCOUNTS_VIEW);

    foreach ([$others, FinanceSeed::nobody(), null] as $actor) {
        [$statements, $thrown] = cashStatements(fn () => gfaGet($actor, 'not-an-id', 'not-a-date'));

        expect($thrown)->toBeInstanceOf(FinanceRefused::class)
            ->and($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::NotPermitted)
            ->and(cashStatementsOn($statements, 'financial_accounts'))->toBe([])
            ->and(cashStatementsOn($statements, 'journal_lines'))->toBe([]);
    }

    expect($x['bank'])->not->toBe('');
});
