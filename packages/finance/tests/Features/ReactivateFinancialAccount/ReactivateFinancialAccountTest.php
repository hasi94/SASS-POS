<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Features\ReactivateFinancialAccount;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Finance\AccountRefusal;
use Flexipos\Contracts\Finance\AccountRefused;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Features\ReactivateFinancialAccount\ReactivateFinancialAccount;
use Flexipos\Finance\Features\ReactivateFinancialAccount\ReactivateFinancialAccountHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\FinanceRefusals;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-042 plan step D2 - ReactivateFinancialAccount (AC-27, AC-72, AC-74, plan
| Ruling 9 lock order)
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

function rfaReactivate(?string $actor, mixed $id): void
{
    app(ReactivateFinancialAccountHandler::class)->handle(new ReactivateFinancialAccount($id, $actor));
}

/**
 * An inactive till on a cash ledger account.
 *
 * @return array{w: array<string, mixed>, off: string}
 */
function rfaWorld(string $type = 'cash_drawer', ?string $ledgerKey = null): array
{
    $w = cashWorld();

    return ['w' => $w, 'off' => CashSeed::financialAccount($w[$ledgerKey ?? 'cash'], ['code' => 'OFF', 'type' => $type, 'is_active' => false])];
}

it('reactivates an inactive account and writes one audit row (AC-27, AC-72)', function () {
    $x = rfaWorld();

    rfaReactivate($x['w']['actor'], $x['off']);

    expect(CashSeed::financialAccountRow($x['off']))->toMatchArray(['is_active' => 1, 'updated_at' => '2026-11-10 10:00:00.000'])
        ->and(FinanceSeed::onlyAuditRow())->toMatchArray([
            'action' => 'financial_account_reactivated',
            'subject_type' => 'financial_account',
            'subject_id' => $x['off'],
            'actor_id' => $x['w']['actor'],
            'before' => ['is_active' => false],
            'after' => ['is_active' => true],
        ]);
});

it('refuses an active, a soft-deleted, an unknown and a malformed account (AC-27)', function () {
    $x = rfaWorld();
    $active = CashSeed::financialAccount($x['w']['till'], ['code' => 'ON']);
    $gone = CashSeed::financialAccount(FinanceSeed::account('1013', ['subtype' => 'cash']), ['code' => 'GONE', 'is_active' => false, 'deleted_at' => FinanceSeed::NOW]);
    $state = cashState();

    FinanceRefusals::expect(FinanceRefusal::AlreadyActive, fn () => rfaReactivate($x['w']['actor'], $active));
    FinanceRefusals::expect(FinanceRefusal::FinancialAccountNotLive, fn () => rfaReactivate($x['w']['actor'], $gone));
    FinanceRefusals::expect(FinanceRefusal::FinancialAccountNotFound, fn () => rfaReactivate($x['w']['actor'], strtoupper((string) Str::ulid())));
    FinanceRefusals::expect(FinanceRefusal::Validation, fn () => rfaReactivate($x['w']['actor'], 'nope'));

    expect(cashState())->toBe($state);
});

it('returns the chart refusal unchanged with the field account_id when the ledger account was made unusable meanwhile (AC-27)', function (array $change, AccountRefusal $reason) {
    $x = rfaWorld();
    FinanceSeed::connection()->table('accounts')->where('id', $x['w']['cash'])->update($change);
    $before = CashSeed::financialAccountRow($x['off']);

    $refused = cashRefusal(fn () => rfaReactivate($x['w']['actor'], $x['off']));

    expect($refused)->toBeInstanceOf(AccountRefused::class)
        ->and($refused->reason)->toBe($reason)
        ->and($refused->field)->toBe('account_id')
        ->and(CashSeed::financialAccountRow($x['off']))->toBe($before)
        ->and(cashState()['audit'])->toBe(0);
})->with([
    'inactive' => [['is_active' => false], AccountRefusal::AccountInactive],
    'deleted' => [['deleted_at' => FinanceSeed::NOW], AccountRefusal::AccountNotLive],
    'header' => [['is_postable' => false], AccountRefusal::AccountNotPostable],
]);

it('re-applies the kind rule: a ledger account that stopped being cash or bank is a mismatch (AC-27)', function () {
    $x = rfaWorld('bank', 'bank');
    FinanceSeed::connection()->table('accounts')->where('id', $x['w']['bank'])->update(['subtype' => 'cash']);

    $refused = FinanceRefusals::expect(FinanceRefusal::LedgerAccountMismatch, fn () => rfaReactivate($x['w']['actor'], $x['off']));

    expect($refused->field)->toBe('account_id')
        ->and($refused->context)->toBe(['required' => ['type' => 'asset', 'subtype' => 'bank']])
        ->and(CashSeed::financialAccountRow($x['off']))->toMatchArray(['is_active' => 0]);
});

it('peeks the ledger account before the transaction, then locks the ledger account before the financial account (Ruling 9)', function () {
    $x = rfaWorld();

    [$before, $after, $thrown] = cashStatementsAroundTransaction(fn () => rfaReactivate($x['w']['actor'], $x['off']));

    $locks = array_values(array_filter(
        $after,
        static fn (string $sql): bool => cashStatementsOn([$sql], 'accounts') !== [] || cashStatementsOn([$sql], 'financial_accounts') !== [],
    ));

    expect($thrown)->toBeNull()
        ->and(cashStatementsOn($before, 'financial_accounts'))->toHaveCount(1)
        ->and(cashStatementsOn($before, 'accounts'))->toBe([])
        // The ledger account first, the financial account second, the chart's own postable check third (the
        // update is the fourth statement that names either table).
        ->and($locks)->toHaveCount(4)
        ->and(cashStatementsOn([$locks[0]], 'financial_accounts'))->toBe([])
        ->and(cashStatementsOn([$locks[1]], 'financial_accounts'))->toHaveCount(1)
        ->and(cashStatementsOn([$locks[2]], 'financial_accounts'))->toBe([]);
});

it('refuses without finance.cash.manage first (AC-70)', function () {
    $x = rfaWorld();
    $viewer = FinanceSeed::actor('viewer', FinancePermissions::CASH_VIEW);

    foreach ([$viewer, null] as $actor) {
        [$statements, $thrown] = cashStatements(fn () => rfaReactivate($actor, $x['off']));

        expect($thrown)->toBeInstanceOf(FinanceRefused::class)
            ->and($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::NotPermitted)
            ->and(cashStatementsOn($statements, 'financial_accounts'))->toBe([]);
    }

    expect(CashSeed::financialAccountRow($x['off']))->toMatchArray(['is_active' => 0]);
});
