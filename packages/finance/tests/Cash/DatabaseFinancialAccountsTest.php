<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Cash;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Finance\FinancialAccountRefusal;
use Flexipos\Contracts\Finance\FinancialAccountRefused;
use Flexipos\Contracts\Finance\FinancialAccounts;
use Flexipos\Contracts\Finance\FinancialAccountSnapshot;
use Flexipos\Contracts\Finance\FinancialAccountType;
use Flexipos\Finance\Cash\DatabaseFinancialAccounts;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Illuminate\Support\Str;
use LogicException;
use ReflectionClass;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| The published contract, answered from the tenant database (T-042 plan step
| C2; AC-2, AC-3, AC-4, AC-28 for `usable`)
|--------------------------------------------------------------------------
|
| Not a slice and needs no permission: it is called by trusted module code,
| never by a request. The shared lock `usable` takes is read from MySQL's
| grammar under `pretend`, because the stand-in compiles every lock to nothing.
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/cash-fixture.php';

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

function dfaContract(): FinancialAccounts
{
    return app(FinancialAccounts::class);
}

/**
 * A live active till, a live inactive bank account with bank details, a
 * soft-deleted petty cash box and the world they map onto.
 *
 * @return array{w: array<string, mixed>, till: string, bank: string, gone: string}
 */
function dfaWorld(): array
{
    $w = cashWorld();
    $petty = FinanceSeed::account('1012', ['subtype' => 'cash']);

    return [
        'w' => $w,
        'till' => CashSeed::financialAccount($w['cash'], ['code' => 'TILL', 'name' => 'Front till', 'allow_negative' => true]),
        'bank' => CashSeed::financialAccount($w['bank'], [
            'code' => 'BANK', 'type' => 'bank', 'is_active' => false, 'bank_name' => 'Sampath', 'account_no' => '123456789',
            'iban' => 'LK12', 'swift' => 'BCEYLKLX',
        ]),
        'gone' => CashSeed::financialAccount($petty, ['code' => 'GONE', 'type' => 'petty_cash', 'deleted_at' => FinanceSeed::NOW]),
    ];
}

/**
 * The refusal a call raises, or null when it succeeds.
 */
function dfaRefusal(callable $call): ?FinancialAccountRefused
{
    try {
        $call();
    } catch (FinancialAccountRefused $refused) {
        return $refused;
    }

    return null;
}

it('AC-4: resolves the contract to the Finance implementation', function () {
    expect(dfaContract())->toBeInstanceOf(DatabaseFinancialAccounts::class);
});

it('AC-2: usable outside a transaction throws LogicException before any statement', function () {
    $w = dfaWorld();

    [$statements, $thrown] = cashStatements(fn () => dfaContract()->usable($w['till']));

    expect($thrown)->toBeInstanceOf(LogicException::class)
        ->and($statements)->toBe([]);
});

it('AC-2: usable inside a transaction returns the snapshot of a live active account', function () {
    $w = dfaWorld();

    $snapshot = FinanceSeed::connection()->transaction(fn () => dfaContract()->usable($w['till']));

    expect($snapshot)->toBeInstanceOf(FinancialAccountSnapshot::class)
        ->and($snapshot->id)->toBe($w['till'])
        ->and($snapshot->code)->toBe('TILL')
        ->and($snapshot->name)->toBe('Front till')
        ->and($snapshot->type)->toBe(FinancialAccountType::CashDrawer)
        ->and($snapshot->ledgerAccountId)->toBe($w['w']['cash'])
        ->and($snapshot->branchId)->toBeNull()
        ->and($snapshot->isActive)->toBeTrue()
        ->and($snapshot->allowNegative)->toBeTrue();
});

it('AC-2 and AC-28: usable refuses an unknown, a soft-deleted and an inactive account, and a malformed id is unknown', function () {
    $w = dfaWorld();

    $refusal = static fn (string $id): ?FinancialAccountRefusal => dfaRefusal(
        fn () => FinanceSeed::connection()->transaction(fn () => dfaContract()->usable($id))
    )?->reason;

    expect($refusal(strtoupper((string) Str::ulid())))->toBe(FinancialAccountRefusal::FinancialAccountNotFound)
        ->and($refusal('not-a-ulid'))->toBe(FinancialAccountRefusal::FinancialAccountNotFound)
        ->and($refusal(''))->toBe(FinancialAccountRefusal::FinancialAccountNotFound)
        ->and($refusal($w['gone']))->toBe(FinancialAccountRefusal::FinancialAccountNotLive)
        ->and($refusal($w['bank']))->toBe(FinancialAccountRefusal::FinancialAccountInactive)
        // A lower-case spelling of a real id is that account.
        ->and(FinanceSeed::connection()->transaction(fn () => dfaContract()->usable(strtolower($w['till'])))->id)->toBe($w['till']);
});

it('AC-2: usable reads the row once, under a shared lock', function () {
    $w = dfaWorld();

    $sql = [];
    FinanceSeed::connection()->transaction(function () use ($w, &$sql): void {
        $sql = cashCompiled(function () use ($w): void {
            // pretend() answers no row, so the call ends in a refusal: what matters is the statement it sent.
            dfaRefusal(fn () => dfaContract()->usable($w['till']));
        });
    });

    expect($sql)->toHaveCount(1)
        ->and($sql[0])->toContain('`financial_accounts`')
        ->and($sql[0])->toEndWith(' lock in share mode');
});

it('AC-2: byId returns an inactive account with isActive false, and takes no lock and no transaction', function () {
    $w = dfaWorld();

    [$statements, $thrown] = cashStatements(fn () => dfaContract()->byId($w['bank']));
    $snapshot = dfaContract()->byId($w['bank']);

    expect($thrown)->toBeNull()
        ->and($statements)->toHaveCount(1)
        ->and($snapshot->isActive)->toBeFalse()
        ->and($snapshot->type)->toBe(FinancialAccountType::Bank)
        ->and(FinanceSeed::connection()->transactionLevel())->toBe(0);

    // pretend() answers no row, so the call ends in a refusal: what matters is the statement it sent.
    $compiled = cashCompiled(fn () => dfaRefusal(fn () => dfaContract()->byId($w['bank'])));

    expect($compiled)->toHaveCount(1)
        ->and($compiled[0])->not->toContain('lock in share mode')
        ->and($compiled[0])->not->toContain('for update');
});

it('AC-2: byId refuses an unknown id as not found and a soft-deleted one as not live', function () {
    $w = dfaWorld();

    expect(dfaRefusal(fn () => dfaContract()->byId(strtoupper((string) Str::ulid())))?->reason)->toBe(FinancialAccountRefusal::FinancialAccountNotFound)
        ->and(dfaRefusal(fn () => dfaContract()->byId('nope'))?->reason)->toBe(FinancialAccountRefusal::FinancialAccountNotFound)
        ->and(dfaRefusal(fn () => dfaContract()->byId($w['gone']))?->reason)->toBe(FinancialAccountRefusal::FinancialAccountNotLive);
});

it('AC-1: a snapshot carries no bank detail even for an account that has them', function () {
    $w = dfaWorld();

    $snapshot = dfaContract()->byId($w['bank']);
    $dump = json_encode((new ReflectionClass($snapshot))->getProperties());
    $values = json_encode(get_object_vars($snapshot), JSON_PARTIAL_OUTPUT_ON_ERROR);

    expect($dump)->not->toContain('iban')
        ->and((string) $values)->not->toContain('123456789')
        ->and((string) $values)->not->toContain('LK12')
        ->and((string) $values)->not->toContain('BCEYLKLX')
        ->and((string) $values)->not->toContain('Sampath');
});

it('AC-3: balance is the ledger balance as four decimals, with no lock and no transaction', function () {
    $w = dfaWorld();

    CashSeed::entry($w['w']['periods'][3], '2026-03-10', [[$w['w']['cash'], '100.0000', '0.0000'], [$w['w']['sales'], '0.0000', '100.0000']]);
    CashSeed::entry($w['w']['periods'][4], '2026-04-10', [[$w['w']['cash'], '0.0000', '30.0000'], [$w['w']['bank'], '30.0000', '0.0000']]);

    expect(dfaContract()->balance($w['till']))->toBe('70.0000')
        ->and(dfaContract()->balance($w['till'], '2026-03-31'))->toBe('100.0000')
        ->and(dfaContract()->balance($w['till'], '2026-03-09'))->toBe('0.0000')
        ->and(dfaContract()->balance($w['bank']))->toBe('30.0000')
        ->and(FinanceSeed::connection()->transactionLevel())->toBe(0);

    foreach (cashCompiled(fn () => dfaRefusal(fn () => dfaContract()->balance($w['till']))) as $sql) {
        expect($sql)->not->toContain('lock in share mode')
            ->and($sql)->not->toContain('for update');
    }
});

it('AC-3: balance of a soft-deleted account is still answered, because history is readable', function () {
    $w = dfaWorld();
    $petty = FinanceSeed::connection()->table('financial_accounts')->where('id', $w['gone'])->value('account_id');

    CashSeed::entry($w['w']['periods'][3], '2026-03-10', [[(string) $petty, '12.0000', '0.0000'], [$w['w']['sales'], '0.0000', '12.0000']]);

    expect(dfaContract()->balance($w['gone']))->toBe('12.0000');
});

it('AC-3: balance refuses a date that is not a real strict Y-m-d as invalid_date before any statement', function () {
    $w = dfaWorld();

    foreach (['2026-02-30', '2026-1-1', '2026-03-10 00:00:00', '', 'tomorrow', '2026-03-10 '] as $bad) {
        [$statements, $thrown] = cashStatements(fn () => dfaContract()->balance($w['till'], $bad));

        expect($thrown)->toBeInstanceOf(FinancialAccountRefused::class)
            ->and($thrown instanceof FinancialAccountRefused ? $thrown->reason : null)->toBe(FinancialAccountRefusal::InvalidDate)
            ->and($statements)->toBe([]);
    }

    // The date is judged before the id: a bad date on an unknown id is still invalid_date.
    expect(dfaRefusal(fn () => dfaContract()->balance(strtoupper((string) Str::ulid()), '2026-02-30'))?->reason)->toBe(FinancialAccountRefusal::InvalidDate);
});

it('AC-3: balance refuses an unknown id as not found', function () {
    dfaWorld();

    expect(dfaRefusal(fn () => dfaContract()->balance(strtoupper((string) Str::ulid())))?->reason)->toBe(FinancialAccountRefusal::FinancialAccountNotFound)
        ->and(dfaRefusal(fn () => dfaContract()->balance('nope', '2026-03-01'))?->reason)->toBe(FinancialAccountRefusal::FinancialAccountNotFound);
});
