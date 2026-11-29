<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Features\ListFinancialAccounts;

use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Features\ListFinancialAccounts\ListFinancialAccounts;
use Flexipos\Finance\Features\ListFinancialAccounts\ListFinancialAccountsHandler;
use Flexipos\Finance\Features\ListFinancialAccounts\ListFinancialAccountsResult;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\FinanceRefusals;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-042 plan step D3 - ListFinancialAccounts (AC-32, AC-37, AC-70)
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

/**
 * @param  array<array-key, mixed>  $filters
 */
function lfaList(?string $actor, array $filters = [], mixed $size = null, mixed $afterCode = null, mixed $afterId = null): ListFinancialAccountsResult
{
    return app(ListFinancialAccountsHandler::class)->handle(new ListFinancialAccounts($filters, $size, $afterCode, $afterId, $actor));
}

/**
 * Five live accounts, a soft-deleted one and a posting on the first ledger account.
 *
 * @return array{w: array<string, mixed>, ids: array<string, string>, branch: string}
 */
function lfaWorld(): array
{
    $w = cashWorld();
    $branch = AccessSeed::branch();
    $ledger = static fn (string $code, string $subtype): string => FinanceSeed::account($code, ['subtype' => $subtype]);

    $ids = [
        'A' => CashSeed::financialAccount($w['cash'], ['code' => 'A-TILL', 'name' => 'Front till']),
        'B' => CashSeed::financialAccount($w['bank'], ['code' => 'B-BANK', 'type' => 'bank', 'name' => 'Main bank', 'account_no' => '123456789012', 'iban' => 'LK12ABCD']),
        'C' => CashSeed::financialAccount($ledger('1031', 'cash'), ['code' => 'C-PETTY', 'type' => 'petty_cash', 'name' => 'Petty 100%_off', 'branch_id' => strtoupper($branch)]),
        'D' => CashSeed::financialAccount($ledger('1032', 'cash'), ['code' => 'D-OLD', 'name' => 'Closed till', 'is_active' => false]),
        'E' => CashSeed::financialAccount($ledger('1033', 'cash'), ['code' => 'E-BACK', 'name' => 'Back till']),
    ];

    CashSeed::financialAccount($ledger('1034', 'cash'), ['code' => 'F-GONE', 'deleted_at' => FinanceSeed::NOW]);
    CashSeed::entry($w['periods'][3], '2026-03-02', [[$w['cash'], '10.0000', '0.0000'], [$w['sales'], '0.0000', '10.0000']]);

    return ['w' => $w, 'ids' => $ids, 'branch' => $branch];
}

/**
 * @return list<string>
 */
function lfaCodes(ListFinancialAccountsResult $result): array
{
    return array_map(static fn ($view): string => $view->code, $result->rows);
}

it('pages by code then id and excludes soft-deleted accounts, with the keyset as the next cursor (AC-37)', function () {
    $x = lfaWorld();
    $actor = $x['w']['actor'];

    $first = lfaList($actor, [], 2);

    expect(lfaCodes($first))->toBe(['A-TILL', 'B-BANK'])
        ->and($first->nextAfterCode)->toBe('B-BANK')
        ->and($first->nextAfterId)->toBe($x['ids']['B']);

    $second = lfaList($actor, [], 2, $first->nextAfterCode, $first->nextAfterId);
    $third = lfaList($actor, [], 2, $second->nextAfterCode, $second->nextAfterId);

    expect(lfaCodes($second))->toBe(['C-PETTY', 'D-OLD'])
        ->and(lfaCodes($third))->toBe(['E-BACK'])
        ->and($third->nextAfterCode)->toBeNull()
        ->and($third->nextAfterId)->toBeNull()
        ->and(lfaCodes(lfaList($actor)))->toBe(['A-TILL', 'B-BANK', 'C-PETTY', 'D-OLD', 'E-BACK']);
});

it('refuses a page size outside 1 to 200 and one that is not an integer, and a cursor that is not both halves (AC-37)', function (mixed $size, FinanceRefusal $reason) {
    $x = lfaWorld();

    FinanceRefusals::expect($reason, fn () => lfaList($x['w']['actor'], [], $size));
})->with([
    'zero' => [0, FinanceRefusal::PageSizeInvalid],
    'over the maximum' => [201, FinanceRefusal::PageSizeInvalid],
    'a numeric string' => ['50', FinanceRefusal::PageSizeInvalid],
    'a float' => [2.0, FinanceRefusal::PageSizeInvalid],
    'negative' => [-1, FinanceRefusal::PageSizeInvalid],
]);

it('refuses a partial or malformed cursor as cursor_invalid (AC-37)', function (mixed $code, mixed $id) {
    $x = lfaWorld();

    FinanceRefusals::expect(FinanceRefusal::CursorInvalid, fn () => lfaList($x['w']['actor'], [], null, $code, $id));
})->with([
    'code only' => ['A-TILL', null],
    'id only' => [null, '01ARZ3NDEKTSV4RRFFQ69G5FAV'],
    'a bad code' => ['a till', '01ARZ3NDEKTSV4RRFFQ69G5FAV'],
    'a bad id' => ['A-TILL', 'nope'],
]);

it('filters by type, branch, is_active and q, each strictly (AC-37)', function () {
    $x = lfaWorld();
    $actor = $x['w']['actor'];

    expect(lfaCodes(lfaList($actor, ['type' => 'bank'])))->toBe(['B-BANK'])
        ->and(lfaCodes(lfaList($actor, ['type' => 'petty_cash'])))->toBe(['C-PETTY'])
        ->and(lfaCodes(lfaList($actor, ['branch_id' => $x['branch']])))->toBe(['C-PETTY'])
        ->and(lfaCodes(lfaList($actor, ['is_active' => false])))->toBe(['D-OLD'])
        ->and(lfaCodes(lfaList($actor, ['is_active' => true])))->toBe(['A-TILL', 'B-BANK', 'C-PETTY', 'E-BACK'])
        ->and(lfaCodes(lfaList($actor, ['q' => 'till'])))->toBe(['A-TILL', 'D-OLD', 'E-BACK'])
        ->and(lfaCodes(lfaList($actor, ['q' => 'c-pe'])))->toBe(['C-PETTY'])
        ->and(lfaCodes(lfaList($actor, ['q' => '100%_'])))->toBe(['C-PETTY'])
        ->and(lfaCodes(lfaList($actor, ['q' => '%'])))->toBe(['C-PETTY'])
        ->and(lfaCodes(lfaList($actor, ['type' => 'bank', 'is_active' => false])))->toBe([]);
});

it('refuses an invalid filter value, a case variant, and an unknown filter, as validation (AC-37)', function (array $filters) {
    $x = lfaWorld();

    $refused = FinanceRefusals::expect(FinanceRefusal::Validation, fn () => lfaList($x['w']['actor'], $filters));

    expect($refused->field !== null || isset($refused->context['fields']))->toBeTrue();
})->with([
    'type in capitals' => [['type' => 'BANK']],
    'type with a space' => [['type' => 'bank ']],
    'unknown type' => [['type' => 'cheque']],
    'branch not an id' => [['branch_id' => 'nope']],
    'is_active as text' => [['is_active' => 'true']],
    'is_active as int' => [['is_active' => 1]],
    'empty q' => [['q' => '']],
    'q over 100 characters' => [['q' => str_repeat('x', 101)]],
    'unknown filter' => [['status' => 'x']],
]);

it('reads every balance of a page in one statement on the journal, and none for an empty page (AC-37)', function () {
    $x = lfaWorld();

    [$statements, $thrown] = cashStatements(fn () => lfaList($x['w']['actor'], [], 5));

    expect($thrown)->toBeNull()
        ->and(cashStatementsOn($statements, 'journal_lines'))->toHaveCount(1)
        ->and(cashStatementsOn($statements, 'financial_accounts'))->toHaveCount(1);

    [$none, $thrownEmpty] = cashStatements(fn () => lfaList($x['w']['actor'], ['q' => 'no such account']));

    expect($thrownEmpty)->toBeNull()->and(cashStatementsOn($none, 'journal_lines'))->toBe([]);

    $page = lfaList($x['w']['actor'], ['type' => 'cash_drawer'], 1);

    expect($page->rows[0]->balance)->toBe('10.0000');
    expect(lfaList($x['w']['actor'], ['type' => 'bank'])->rows[0]->balance)->toBe('0.0000');
});

it('masks account_no and iban for view alone and shows them in full with manage (AC-32, AC-37)', function () {
    $x = lfaWorld();
    $viewer = FinanceSeed::actor('viewer', FinancePermissions::CASH_VIEW);
    $manager = FinanceSeed::actor('manager', FinancePermissions::CASH_VIEW, FinancePermissions::CASH_MANAGE);

    $masked = lfaList($viewer, ['type' => 'bank'])->rows[0];
    $full = lfaList($manager, ['type' => 'bank'])->rows[0];

    expect($masked->accountNo)->toBe('********9012')
        ->and($masked->iban)->toBe('****ABCD')
        ->and($full->accountNo)->toBe('123456789012')
        ->and($full->iban)->toBe('LK12ABCD')
        ->and($x['ids']['B'])->toBe($full->id);
});

it('needs finance.cash.view, and no other key grants it (AC-32, AC-70)', function () {
    $x = lfaWorld();
    $others = FinanceSeed::actor('others', FinancePermissions::CASH_MANAGE, FinancePermissions::CASH_TRANSFER, FinancePermissions::CASH_REVERSE, FinancePermissions::ACCOUNTS_VIEW);

    foreach ([$others, FinanceSeed::nobody(), null] as $actor) {
        [$statements, $thrown] = cashStatements(fn () => lfaList($actor, ['bogus' => 1], 0));

        expect($thrown)->toBeInstanceOf(FinanceRefused::class)
            ->and($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::NotPermitted)
            ->and(cashStatementsOn($statements, 'financial_accounts'))->toBe([]);
    }

    expect($x['ids'])->toHaveCount(5);
});
