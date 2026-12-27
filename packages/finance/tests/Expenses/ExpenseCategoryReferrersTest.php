<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Expenses;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Finance\AccountReferrer;
use Flexipos\Contracts\Finance\AccountReferrers;
use Flexipos\Finance\Accounts\ReferrerCensus;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Expenses\ExpenseCategoryReferrers;
use Flexipos\Finance\Features\DeactivateAccount\DeactivateAccount;
use Flexipos\Finance\Features\DeactivateAccount\DeactivateAccountHandler;
use Flexipos\Finance\Features\DeleteAccount\DeleteAccount;
use Flexipos\Finance\Features\DeleteAccount\DeleteAccountHandler;
use Flexipos\Finance\Features\UpdateAccount\UpdateAccount;
use Flexipos\Finance\Features\UpdateAccount\UpdateAccountHandler;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\ExpenseSeed;
use Flexipos\Finance\Tests\Support\FinanceRefusals;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| What the expense categories tell the chart about a ledger account (T-046
| plan step C2; AC-9)
|--------------------------------------------------------------------------
|
| The category is a referrer of the expense account it maps, in the shape
| catalog, customers and the register already use, so T-032's own guards refuse
| while a category exists. The cases here go through the real T-032 handlers
| with real bindings: the counts are made by the implementation under test, not
| by a fake. The provider declaration is pinned in `FinancialAccountReferrersTest`.
|
| A live category blocks delete, deactivate, header, type, subtype and
| control-type changes; a soft-deleted one blocks delete only. Recode is the one
| guard no referrer can reach: T-032's `AccountRules::recode` refuses on
| postings alone, so it follows the chart's own rule unchanged.
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/expense-fixture.php';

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

const ECR_KIND = 'expense_categories.account_id';

function ecrDelete(string $actor, string $account): void
{
    app(DeleteAccountHandler::class)->handle(new DeleteAccount($account, $actor));
}

function ecrDeactivate(string $actor, string $account): void
{
    app(DeactivateAccountHandler::class)->handle(new DeactivateAccount($account, $actor));
}

/**
 * @param  array<string, mixed>  $fields
 */
function ecrUpdate(string $actor, string $account, array $fields): void
{
    app(UpdateAccountHandler::class)->handle(new UpdateAccount($account, $fields, $actor));
}

/**
 * An expense account mapped by one live category.
 *
 * @return array{actor: string, account: string, category: string}
 */
function ecrMapped(): array
{
    $actor = FinanceSeed::admin();
    $account = FinanceSeed::account('6100', ['type' => 'expense', 'subtype' => 'operating_expense']);

    return ['actor' => $actor, 'account' => $account, 'category' => ExpenseSeed::category($account, ['code' => 'RENT'])];
}

it('is an account referrer the container builds', function () {
    expect(app(ExpenseCategoryReferrers::class))->toBeInstanceOf(AccountReferrers::class)
        ->and(array_keys(app(ReferrerCensus::class)->kinds(FinanceSeed::account('6100', ['type' => 'expense', 'subtype' => 'operating_expense']), false)))->toBe([]);
});

it('counts live and soft-deleted categories of an account separately, under the one kind (AC-9)', function () {
    $account = FinanceSeed::account('6100', ['type' => 'expense', 'subtype' => 'operating_expense']);

    expect(app(ExpenseCategoryReferrers::class)->referrersOf($account))->toEqual([new AccountReferrer(ECR_KIND, 0, 0)]);

    ExpenseSeed::category($account, ['code' => 'OLD1', 'deleted_at' => FinanceSeed::NOW]);
    ExpenseSeed::category($account, ['code' => 'OLD2', 'deleted_at' => FinanceSeed::NOW]);

    expect(app(ExpenseCategoryReferrers::class)->referrersOf($account))->toEqual([new AccountReferrer(ECR_KIND, 0, 2)]);

    ExpenseSeed::category($account, ['code' => 'NOW']);
    // Several categories may map the same account (AC-4): a second live one is counted too.
    ExpenseSeed::category($account, ['code' => 'NOW2']);

    $referrers = app(ExpenseCategoryReferrers::class)->referrersOf($account);

    expect($referrers)->toEqual([new AccountReferrer(ECR_KIND, 2, 2)])
        ->and($referrers[0]->total())->toBe(4)
        // Another account's category is not this one's.
        ->and(app(ExpenseCategoryReferrers::class)->referrersOf(FinanceSeed::account('6900', ['type' => 'expense', 'subtype' => 'other_expense'])))
        ->toEqual([new AccountReferrer(ECR_KIND, 0, 0)]);
});

it('takes every count under a shared lock, live and soft-deleted alike (AC-57)', function () {
    $account = FinanceSeed::account('6100', ['type' => 'expense', 'subtype' => 'operating_expense']);

    $statements = cashCompiled(fn () => app(ExpenseCategoryReferrers::class)->referrersOf($account));

    expect($statements)->toHaveCount(2);

    foreach ($statements as $sql) {
        expect($sql)->toContain('`expense_categories`')
            ->and($sql)->toContain('lock in share mode');
    }
});

it('plans the count on the account index, not a scan (AC-9, stand-in only)', function () {
    $account = FinanceSeed::account('6100', ['type' => 'expense', 'subtype' => 'operating_expense']);
    $log = [];

    FinanceSeed::connection()->listen(function ($query) use (&$log): void {
        $log[] = [$query->sql, $query->bindings];
    });

    app(ExpenseCategoryReferrers::class)->referrersOf($account);

    expect($log)->toHaveCount(2);

    foreach ($log as [$sql, $bindings]) {
        $plan = array_map(
            static fn (object $row): string => (string) $row->detail,
            FinanceSeed::connection()->select('explain query plan '.$sql, $bindings),
        );

        expect(implode(' | ', $plan))->toContain('expense_categories_account_id_index');
    }
});

it('AC-9: refuses to delete an expense account a category maps, naming the kind and its counts', function () {
    ['actor' => $actor, 'account' => $account] = ecrMapped();

    $refused = FinanceRefusals::expect(FinanceRefusal::InUse, fn () => ecrDelete($actor, $account));

    expect($refused->context['referrers'])->toBe([ECR_KIND => ['live' => 1, 'deleted' => 0]])
        ->and(FinanceSeed::row($account)['deleted_at'])->toBeNull();
});

it('AC-9: refuses to deactivate an expense account a live category maps', function () {
    ['actor' => $actor, 'account' => $account] = ecrMapped();

    $refused = FinanceRefusals::expect(FinanceRefusal::InUse, fn () => ecrDeactivate($actor, $account));

    expect($refused->context['referrers'] ?? null)->toBe([ECR_KIND => ['live' => 1, 'deleted' => 0]])
        ->and((int) FinanceSeed::row($account)['is_active'])->toBe(1);
});

it('AC-9: a soft-deleted category blocks the delete and not the deactivation', function () {
    $actor = FinanceSeed::admin();
    $account = FinanceSeed::account('6100', ['type' => 'expense', 'subtype' => 'operating_expense']);
    ExpenseSeed::category($account, ['code' => 'GONE', 'deleted_at' => FinanceSeed::NOW]);

    $refused = FinanceRefusals::expect(FinanceRefusal::InUse, fn () => ecrDelete($actor, $account));

    expect($refused->context['referrers'])->toBe([ECR_KIND => ['live' => 0, 'deleted' => 1]]);

    ecrDeactivate($actor, $account);

    expect((int) FinanceSeed::row($account)['is_active'])->toBe(0);
});

it('AC-9: refuses to make the account a header, retype it, change its subtype or its control type', function () {
    ['actor' => $actor, 'account' => $account] = ecrMapped();

    FinanceRefusals::expect(FinanceRefusal::InUse, fn () => ecrUpdate($actor, $account, ['is_postable' => false]), 'header');

    $retype = FinanceRefusals::expect(
        FinanceRefusal::TypeChangeRefused,
        fn () => ecrUpdate($actor, $account, ['type' => 'asset', 'subtype' => 'current_asset']),
        'retype',
    );

    $resubtype = FinanceRefusals::expect(
        FinanceRefusal::TypeChangeRefused,
        fn () => ecrUpdate($actor, $account, ['subtype' => 'other_expense']),
        'subtype',
    );

    FinanceRefusals::expect(FinanceRefusal::ControlTypeLocked, fn () => ecrUpdate($actor, $account, ['control_type' => 'ap']), 'control type');

    // The condition that failed first is the referrer: nothing else was wrong with the change.
    expect($retype->context['condition'] ?? null)->toBe('in_use')
        ->and($resubtype->context['condition'] ?? null)->toBe('in_use');

    $row = FinanceSeed::row($account);

    expect($row['type'])->toBe('expense')
        ->and($row['subtype'])->toBe('operating_expense')
        ->and($row['control_type'])->toBe('none')
        ->and((int) $row['is_postable'])->toBe(1);
});

it('AC-9 control: with no category at all, the very changes the guards refuse are accepted', function () {
    $actor = FinanceSeed::admin();
    $free = FinanceSeed::account('6100', ['type' => 'expense', 'subtype' => 'operating_expense']);

    ecrUpdate($actor, $free, ['subtype' => 'other_expense']);

    expect(FinanceSeed::row($free)['subtype'])->toBe('other_expense');

    ecrUpdate($actor, $free, ['is_postable' => false]);

    expect((int) FinanceSeed::row($free)['is_postable'])->toBe(0);
});

it('AC-9: recode follows the chart\'s own rule, and a category alone does not block it', function () {
    ['actor' => $actor, 'account' => $account] = ecrMapped();

    // The existing rule is "no code change once the account has postings" (AC-22); a referrer is not a posting.
    ecrUpdate($actor, $account, ['code' => '6100A']);

    expect(FinanceSeed::row($account)['code'])->toBe('6100A');

    // A posting on the account locks its code: the chart's own rule, not a referrer's.
    $year = FinanceSeed::fiscalYear('2026-01-01');
    $cash = FinanceSeed::account('1010', ['subtype' => 'cash']);
    CashSeed::entry($year['periods'][3], '2026-03-10', [[$account, '5.0000', '0.0000'], [$cash, '0.0000', '5.0000']]);

    FinanceRefusals::expect(FinanceRefusal::CodeLocked, fn () => ecrUpdate($actor, $account, ['code' => '6100B']));

    expect(FinanceSeed::row($account)['code'])->toBe('6100A');
});

it('AC-9: the referrer census names the kind with both counts for every T-032 guard that asks', function () {
    ['account' => $account] = ecrMapped();
    ExpenseSeed::category($account, ['code' => 'OLD', 'deleted_at' => FinanceSeed::NOW]);

    $census = app(ReferrerCensus::class);

    expect($census->kinds($account))->toBe([ECR_KIND => ['live' => 1, 'deleted' => 1]])
        ->and($census->kinds($account, true))->toBe([ECR_KIND => ['live' => 1, 'deleted' => 1]])
        ->and($census->total($account))->toBe(2)
        ->and($census->live($account))->toBe(1);
});
