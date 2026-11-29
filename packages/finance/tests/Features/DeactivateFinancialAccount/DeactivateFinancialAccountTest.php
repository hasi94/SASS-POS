<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Features\DeactivateFinancialAccount;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Cash\FinancialAccountView;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Features\DeactivateFinancialAccount\DeactivateFinancialAccount;
use Flexipos\Finance\Features\DeactivateFinancialAccount\DeactivateFinancialAccountHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\FinanceRefusals;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-042 plan step D2 - DeactivateFinancialAccount (AC-26, AC-58 stand-in
| order, AC-72, AC-74)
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

function xfaDeactivate(?string $actor, mixed $id): FinancialAccountView
{
    return app(DeactivateFinancialAccountHandler::class)->handle(new DeactivateFinancialAccount($id, $actor));
}

/**
 * @return array{w: array<string, mixed>, till: string}
 */
function xfaWorld(): array
{
    $w = cashWorld();

    return ['w' => $w, 'till' => CashSeed::financialAccount($w['cash'], ['code' => 'TILL'])];
}

it('deactivates an account at exactly 0.0000 and leaves its ledger account byte for byte (AC-26)', function () {
    $x = xfaWorld();
    $ledgerBefore = FinanceSeed::row($x['w']['cash']);

    $view = xfaDeactivate($x['w']['actor'], $x['till']);

    expect($view->isActive)->toBeFalse()
        ->and($view->balance)->toBe('0.0000')
        ->and(CashSeed::financialAccountRow($x['till']))->toMatchArray(['is_active' => 0, 'updated_at' => '2026-11-10 10:00:00.000'])
        ->and(FinanceSeed::row($x['w']['cash']))->toBe($ledgerBefore);

    expect(FinanceSeed::onlyAuditRow())->toMatchArray([
        'module' => 'finance',
        'action' => 'financial_account_deactivated',
        'subject_type' => 'financial_account',
        'subject_id' => $x['till'],
        'actor_id' => $x['w']['actor'],
        'before' => ['is_active' => true],
        'after' => ['is_active' => false],
    ]);
});

it('refuses a balance that is not zero, positive or negative, carrying it, with no change and no audit row (AC-26)', function (string $debit, string $credit, string $balance) {
    $x = xfaWorld();
    CashSeed::entry($x['w']['periods'][3], '2026-03-02', [[$x['w']['cash'], $debit, $credit], [$x['w']['sales'], $credit, $debit]]);
    $before = CashSeed::financialAccountRow($x['till']);
    $state = cashState();

    $refused = FinanceRefusals::expect(FinanceRefusal::BalanceNotZero, fn () => xfaDeactivate($x['w']['actor'], $x['till']));

    expect($refused->context)->toBe(['balance' => $balance])
        ->and(CashSeed::financialAccountRow($x['till']))->toBe($before)
        ->and(cashState())->toBe($state);
})->with([
    'positive' => ['12.5000', '0.0000', '12.5000'],
    'negative' => ['0.0000', '3.0000', '-3.0000'],
    'one cent' => ['0.0100', '0.0000', '0.0100'],
]);

it('deactivates once the balance has been netted to zero by a reversal pair (AC-26)', function () {
    $x = xfaWorld();
    $period = $x['w']['periods'][3];
    CashSeed::entry($period, '2026-03-02', [[$x['w']['cash'], '10.0000', '0.0000'], [$x['w']['sales'], '0.0000', '10.0000']]);
    CashSeed::entry($period, '2026-03-03', [[$x['w']['cash'], '0.0000', '10.0000'], [$x['w']['sales'], '10.0000', '0.0000']]);

    expect(xfaDeactivate($x['w']['actor'], $x['till'])->isActive)->toBeFalse();
});

it('refuses an inactive, a soft-deleted, an unknown and a malformed account (AC-26)', function () {
    $x = xfaWorld();
    $off = CashSeed::financialAccount(FinanceSeed::account('1012', ['subtype' => 'cash']), ['code' => 'OFF', 'is_active' => false]);
    $gone = CashSeed::financialAccount(FinanceSeed::account('1013', ['subtype' => 'cash']), ['code' => 'GONE', 'deleted_at' => FinanceSeed::NOW]);
    $state = cashState();

    FinanceRefusals::expect(FinanceRefusal::AlreadyInactive, fn () => xfaDeactivate($x['w']['actor'], $off));
    FinanceRefusals::expect(FinanceRefusal::FinancialAccountNotLive, fn () => xfaDeactivate($x['w']['actor'], $gone));
    FinanceRefusals::expect(FinanceRefusal::FinancialAccountNotFound, fn () => xfaDeactivate($x['w']['actor'], strtoupper((string) Str::ulid())));
    FinanceRefusals::expect(FinanceRefusal::Validation, fn () => xfaDeactivate($x['w']['actor'], 'nope'));

    expect(cashState())->toBe($state);
});

it('takes the row lock before it reads the balance, so a transfer that committed meanwhile is seen (AC-58)', function () {
    $x = xfaWorld();

    [$statements] = cashStatements(function () use ($x): void {
        try {
            xfaDeactivate($x['w']['actor'], $x['till']);
        } catch (FinanceRefused) {
            // not under test here
        }
    });

    $positions = static function (string $table) use ($statements): array {
        return array_keys(cashStatementsOn($statements, $table));
    };

    $accountRead = array_values(array_filter(
        array_keys($statements),
        static fn (int $i): bool => preg_match('/\bfrom\s+"?financial_accounts"?/i', $statements[$i]) === 1 && stripos($statements[$i], 'journal_') === false,
    ));
    $balanceRead = array_values(array_filter(
        array_keys($statements),
        static fn (int $i): bool => stripos($statements[$i], 'journal_lines') !== false,
    ));

    // Two reads of the row, the lock and the re-read after the update; a third would be a peek before the lock.
    expect($accountRead)->toHaveCount(2)
        ->and($balanceRead)->toHaveCount(1)
        ->and($accountRead[0])->toBeLessThan($balanceRead[0])
        ->and($positions('bank_transactions'))->toBe([]);
});

it('refuses without finance.cash.manage first (AC-70)', function () {
    $x = xfaWorld();
    $viewer = FinanceSeed::actor('viewer', FinancePermissions::CASH_VIEW, FinancePermissions::CASH_TRANSFER);

    foreach ([$viewer, null] as $actor) {
        [$statements, $thrown] = cashStatements(fn () => xfaDeactivate($actor, $x['till']));

        expect($thrown)->toBeInstanceOf(FinanceRefused::class)
            ->and($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::NotPermitted)
            ->and(cashStatementsOn($statements, 'financial_accounts'))->toBe([])
            ->and(cashStatementsOn($statements, 'journal_lines'))->toBe([]);
    }

    expect(CashSeed::financialAccountRow($x['till']))->toMatchArray(['is_active' => 1]);
});
