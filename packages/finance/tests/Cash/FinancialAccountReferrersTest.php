<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Cash;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Finance\AccountReferrer;
use Flexipos\Contracts\Finance\AccountReferrers;
use Flexipos\Contracts\Finance\DeclaresAccountReferrers;
use Flexipos\Finance\Accounts\ReferrerCensus;
use Flexipos\Finance\Cash\FinancialAccountReferrers;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Expenses\ExpenseCategoryReferrers;
use Flexipos\Finance\Features\DeactivateAccount\DeactivateAccount;
use Flexipos\Finance\Features\DeactivateAccount\DeactivateAccountHandler;
use Flexipos\Finance\Features\DeleteAccount\DeleteAccount;
use Flexipos\Finance\Features\DeleteAccount\DeleteAccountHandler;
use Flexipos\Finance\Features\UpdateAccount\UpdateAccount;
use Flexipos\Finance\Features\UpdateAccount\UpdateAccountHandler;
use Flexipos\Finance\FinanceServiceProvider;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\FinanceRefusals;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| What the financial accounts tell the chart about a ledger account (T-042
| plan step C3; AC-30)
|--------------------------------------------------------------------------
|
| The register is a referrer of the accounts it maps, in the shape catalog and
| customers already use, so T-032's own guards refuse while a holder exists.
| The cases here go through the real T-032 handlers with real bindings: the
| counts are made by the implementation under test, not by a fake.
|
| Recode is the one guard AC-30 names that no referrer can reach: T-032's
| `AccountRules::recode` refuses on postings alone (`code_locked`, AC-22), so a
| financial account with no posting on its ledger account does not block a
| recode, and one with postings does. That is the existing rule, unchanged.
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

const FARF_KIND = 'financial_accounts.account_id';

function farfDelete(string $actor, string $account): void
{
    app(DeleteAccountHandler::class)->handle(new DeleteAccount($account, $actor));
}

function farfDeactivate(string $actor, string $account): void
{
    app(DeactivateAccountHandler::class)->handle(new DeactivateAccount($account, $actor));
}

/**
 * @param  array<string, mixed>  $fields
 */
function farfUpdate(string $actor, string $account, array $fields): void
{
    app(UpdateAccountHandler::class)->handle(new UpdateAccount($account, $fields, $actor));
}

/**
 * A ledger account held by one live financial account.
 *
 * @return array{actor: string, ledger: string, holder: string}
 */
function farfHeld(): array
{
    $actor = FinanceSeed::admin();
    $ledger = FinanceSeed::account('1010', ['subtype' => 'cash']);

    return ['actor' => $actor, 'ledger' => $ledger, 'holder' => CashSeed::financialAccount($ledger, ['code' => 'TILL'])];
}

it('declares the referrer through the provider, in the DeclaresAccountReferrers shape', function () {
    $provider = app()->getProvider(FinanceServiceProvider::class);

    expect($provider)->toBeInstanceOf(DeclaresAccountReferrers::class)
        ->and($provider instanceof DeclaresAccountReferrers ? $provider->accountReferrers() : [])->toBe([FinancialAccountReferrers::class, ExpenseCategoryReferrers::class])
        ->and(app(FinancialAccountReferrers::class))->toBeInstanceOf(AccountReferrers::class)
        ->and(array_keys(app(ReferrerCensus::class)->kinds(FinanceSeed::account('1010'), false)))->toBe([]);
});

it('counts live and soft-deleted holders of a ledger account separately, under the one kind', function () {
    $ledger = FinanceSeed::account('1010', ['subtype' => 'cash']);

    expect(app(FinancialAccountReferrers::class)->referrersOf($ledger))->toEqual([new AccountReferrer(FARF_KIND, 0, 0)]);

    CashSeed::financialAccount($ledger, ['code' => 'OLD1', 'deleted_at' => FinanceSeed::NOW]);
    CashSeed::financialAccount($ledger, ['code' => 'OLD2', 'deleted_at' => FinanceSeed::NOW]);

    expect(app(FinancialAccountReferrers::class)->referrersOf($ledger))->toEqual([new AccountReferrer(FARF_KIND, 0, 2)]);

    CashSeed::financialAccount($ledger, ['code' => 'NOW']);

    $referrers = app(FinancialAccountReferrers::class)->referrersOf($ledger);

    expect($referrers)->toEqual([new AccountReferrer(FARF_KIND, 1, 2)])
        ->and($referrers[0]->total())->toBe(3)
        // Another ledger account's holder is not this one's.
        ->and(app(FinancialAccountReferrers::class)->referrersOf(FinanceSeed::account('1011')))->toEqual([new AccountReferrer(FARF_KIND, 0, 0)]);
});

it('takes every count under a shared lock, live and soft-deleted alike (AC-57)', function () {
    $ledger = FinanceSeed::account('1010', ['subtype' => 'cash']);

    $statements = cashCompiled(fn () => app(FinancialAccountReferrers::class)->referrersOf($ledger));

    expect($statements)->toHaveCount(2);

    foreach ($statements as $sql) {
        expect($sql)->toContain('`financial_accounts`')
            ->and($sql)->toContain('lock in share mode');
    }
});

it('AC-30: refuses to delete a ledger account a financial account holds, naming the kind and its counts', function () {
    ['actor' => $actor, 'ledger' => $ledger] = farfHeld();

    $refused = FinanceRefusals::expect(FinanceRefusal::InUse, fn () => farfDelete($actor, $ledger));

    expect($refused->context['referrers'])->toBe([FARF_KIND => ['live' => 1, 'deleted' => 0]])
        ->and(FinanceSeed::row($ledger)['deleted_at'])->toBeNull();
});

it('AC-30: refuses to deactivate a ledger account a live financial account holds', function () {
    ['actor' => $actor, 'ledger' => $ledger] = farfHeld();

    $refused = FinanceRefusals::expect(FinanceRefusal::InUse, fn () => farfDeactivate($actor, $ledger));

    expect($refused->context['referrers'] ?? null)->toBe([FARF_KIND => ['live' => 1, 'deleted' => 0]])
        ->and((int) FinanceSeed::row($ledger)['is_active'])->toBe(1);
});

it('AC-30: a soft-deleted holder blocks the delete and not the deactivation', function () {
    $actor = FinanceSeed::admin();
    $ledger = FinanceSeed::account('1010', ['subtype' => 'cash']);
    CashSeed::financialAccount($ledger, ['code' => 'GONE', 'deleted_at' => FinanceSeed::NOW]);

    $refused = FinanceRefusals::expect(FinanceRefusal::InUse, fn () => farfDelete($actor, $ledger));

    expect($refused->context['referrers'])->toBe([FARF_KIND => ['live' => 0, 'deleted' => 1]]);

    farfDeactivate($actor, $ledger);

    expect((int) FinanceSeed::row($ledger)['is_active'])->toBe(0);
});

it('AC-30: refuses to make the ledger account a header, retype it, change its subtype or its control type', function () {
    ['actor' => $actor, 'ledger' => $ledger] = farfHeld();

    FinanceRefusals::expect(FinanceRefusal::InUse, fn () => farfUpdate($actor, $ledger, ['is_postable' => false]), 'header');

    $retype = FinanceRefusals::expect(
        FinanceRefusal::TypeChangeRefused,
        fn () => farfUpdate($actor, $ledger, ['type' => 'expense', 'subtype' => 'operating_expense']),
        'retype',
    );

    $resubtype = FinanceRefusals::expect(
        FinanceRefusal::TypeChangeRefused,
        fn () => farfUpdate($actor, $ledger, ['subtype' => 'current_asset']),
        'subtype',
    );

    FinanceRefusals::expect(FinanceRefusal::ControlTypeLocked, fn () => farfUpdate($actor, $ledger, ['control_type' => 'cash']), 'control type');

    // The condition that failed first is the referrer: nothing else was wrong with the change.
    expect($retype->context['condition'] ?? null)->toBe('in_use')
        ->and($resubtype->context['condition'] ?? null)->toBe('in_use');

    $row = FinanceSeed::row($ledger);

    expect($row['type'])->toBe('asset')
        ->and($row['subtype'])->toBe('cash')
        ->and($row['control_type'])->toBe('none')
        ->and((int) $row['is_postable'])->toBe(1);
});

it('AC-30 control: with no holder at all, the very changes the guards refuse are accepted', function () {
    $actor = FinanceSeed::admin();
    $free = FinanceSeed::account('1010', ['subtype' => 'cash']);

    // No holder at all: the very changes the guards refuse above are accepted.
    farfUpdate($actor, $free, ['subtype' => 'current_asset']);

    expect(FinanceSeed::row($free)['subtype'])->toBe('current_asset');

    farfUpdate($actor, $free, ['is_postable' => false]);

    expect((int) FinanceSeed::row($free)['is_postable'])->toBe(0);
});

it('AC-30: recode is refused by T-032\'s own postings guard, and a holder alone does not block it', function () {
    ['actor' => $actor, 'ledger' => $ledger] = farfHeld();

    // The existing rule is "no code change once the account has postings" (AC-22); a referrer is not a posting.
    farfUpdate($actor, $ledger, ['code' => '1010A']);

    expect(FinanceSeed::row($ledger)['code'])->toBe('1010A');

    $year = FinanceSeed::fiscalYear('2026-01-01');
    $sales = FinanceSeed::account('4000', ['type' => 'revenue', 'normal_balance' => 'credit', 'subtype' => 'sales']);
    CashSeed::entry($year['periods'][3], '2026-03-10', [[$ledger, '5.0000', '0.0000'], [$sales, '0.0000', '5.0000']]);

    FinanceRefusals::expect(FinanceRefusal::CodeLocked, fn () => farfUpdate($actor, $ledger, ['code' => '1010B']));

    expect(FinanceSeed::row($ledger)['code'])->toBe('1010A');
});

it('AC-30: the referrer census names the kind with both counts for every T-032 guard that asks', function () {
    ['ledger' => $ledger] = farfHeld();
    CashSeed::financialAccount($ledger, ['code' => 'OLD', 'deleted_at' => FinanceSeed::NOW]);

    $census = app(ReferrerCensus::class);

    expect($census->kinds($ledger))->toBe([FARF_KIND => ['live' => 1, 'deleted' => 1]])
        ->and($census->kinds($ledger, true))->toBe([FARF_KIND => ['live' => 1, 'deleted' => 1]])
        ->and($census->total($ledger))->toBe(2)
        ->and($census->live($ledger))->toBe(1);
});
