<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Features\DeleteFinancialAccount;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Features\CreateFinancialAccount\CreateFinancialAccount;
use Flexipos\Finance\Features\CreateFinancialAccount\CreateFinancialAccountHandler;
use Flexipos\Finance\Features\DeleteFinancialAccount\DeleteFinancialAccount;
use Flexipos\Finance\Features\DeleteFinancialAccount\DeleteFinancialAccountHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\FinanceRefusals;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-042 plan step D2 - DeleteFinancialAccount (AC-29, AC-72, AC-74)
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

function delfaDelete(?string $actor, mixed $id): void
{
    app(DeleteFinancialAccountHandler::class)->handle(new DeleteFinancialAccount($id, $actor));
}

/**
 * @return array{w: array<string, mixed>, till: string}
 */
function delfaWorld(): array
{
    $w = cashWorld();

    return ['w' => $w, 'till' => CashSeed::financialAccount($w['cash'], ['code' => 'TILL', 'type' => 'cash_drawer', 'account_no' => null])];
}

it('soft-deletes an account with no history, keeps its code reserved and frees its ledger account (AC-29, AC-72)', function () {
    $x = delfaWorld();

    delfaDelete($x['w']['actor'], $x['till']);

    expect(CashSeed::financialAccountRow($x['till']))->toMatchArray(['deleted_at' => '2026-11-10 10:00:00.000', 'updated_at' => '2026-11-10 10:00:00.000'])
        ->and(cashState()['accounts'])->toBe(1);

    $audit = FinanceSeed::onlyAuditRow();

    expect($audit)->toMatchArray([
        'action' => 'financial_account_deleted',
        'subject_type' => 'financial_account',
        'subject_id' => $x['till'],
        'actor_id' => $x['w']['actor'],
        'after' => ['deleted_at' => '2026-11-10 10:00:00.000'],
    ])->and($audit['before'])->toMatchArray(['code' => 'TILL', 'bank_details_set' => []]);

    // The code stays reserved, the ledger account may be mapped again, and a second delete is refused.
    $create = fn (string $code) => app(CreateFinancialAccountHandler::class)->handle(new CreateFinancialAccount([
        'code' => $code, 'name' => 'Again', 'type' => 'cash_drawer', 'account_id' => $x['w']['cash'],
    ], $x['w']['actor']));

    $reserved = FinanceRefusals::expect(FinanceRefusal::CodeInUse, fn () => $create('till'));

    expect($reserved->context)->toBe(['holder' => $x['till']])
        ->and($create('TILL-2')->ledgerAccountId)->toBe(strtoupper($x['w']['cash']));

    FinanceRefusals::expect(FinanceRefusal::FinancialAccountNotLive, fn () => delfaDelete($x['w']['actor'], $x['till']));
});

it('refuses an account any movement names, as its account or as its contra account (AC-29)', function (string $role) {
    $x = delfaWorld();
    $other = CashSeed::financialAccount($x['w']['till'], ['code' => 'OTHER']);

    $role === 'account'
        ? CashSeed::leg($x['till'], ['contra_financial_account_id' => $other])
        : CashSeed::leg($other, ['contra_financial_account_id' => $x['till']]);

    $before = CashSeed::financialAccountRow($x['till']);
    $state = cashState();

    FinanceRefusals::expect(FinanceRefusal::HasMovements, fn () => delfaDelete($x['w']['actor'], $x['till']));

    expect(CashSeed::financialAccountRow($x['till']))->toBe($before)->and(cashState())->toBe($state);
})->with(['account', 'contra']);

it('refuses an account whose ledger account has postings (AC-29)', function () {
    $x = delfaWorld();
    CashSeed::entry($x['w']['periods'][3], '2026-03-02', [[$x['w']['cash'], '1.0000', '0.0000'], [$x['w']['sales'], '0.0000', '1.0000']]);
    $state = cashState();

    FinanceRefusals::expect(FinanceRefusal::HasPostings, fn () => delfaDelete($x['w']['actor'], $x['till']));

    expect(CashSeed::financialAccountRow($x['till']))->toMatchArray(['deleted_at' => null])->and(cashState())->toBe($state);
});

it('refuses an unknown and a malformed account (AC-29)', function () {
    $x = delfaWorld();

    FinanceRefusals::expect(FinanceRefusal::FinancialAccountNotFound, fn () => delfaDelete($x['w']['actor'], strtoupper((string) Str::ulid())));
    FinanceRefusals::expect(FinanceRefusal::Validation, fn () => delfaDelete($x['w']['actor'], 'nope'));

    expect(cashState()['audit'])->toBe(0);
});

it('refuses without finance.cash.manage first (AC-70)', function () {
    $x = delfaWorld();
    $viewer = FinanceSeed::actor('viewer', FinancePermissions::CASH_VIEW);

    foreach ([$viewer, null] as $actor) {
        [$statements, $thrown] = cashStatements(fn () => delfaDelete($actor, $x['till']));

        expect($thrown)->toBeInstanceOf(FinanceRefused::class)
            ->and($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::NotPermitted)
            ->and(cashStatementsOn($statements, 'financial_accounts'))->toBe([])
            ->and(cashStatementsOn($statements, 'bank_transactions'))->toBe([]);
    }

    expect(CashSeed::financialAccountRow($x['till']))->toMatchArray(['deleted_at' => null]);
});
