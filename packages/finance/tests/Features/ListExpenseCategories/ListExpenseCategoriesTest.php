<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Features\ListExpenseCategories;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Features\ListExpenseCategories\ListExpenseCategories;
use Flexipos\Finance\Features\ListExpenseCategories\ListExpenseCategoriesHandler;
use Flexipos\Finance\Features\ListExpenseCategories\ListExpenseCategoriesResult;
use Flexipos\Finance\Tests\Support\ExpenseSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-046 plan step D4 - ListExpenseCategories (AC-10, AC-56, AC-61)
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/expense-fixture.php';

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
function lecList(?string $actor, array $filters = [], mixed $size = null, mixed $afterCode = null, mixed $afterId = null): ListExpenseCategoriesResult
{
    return app(ListExpenseCategoriesHandler::class)->handle(new ListExpenseCategories($filters, $size, $afterCode, $afterId, $actor));
}

/**
 * @return list<string>
 */
function lecCodes(ListExpenseCategoriesResult $result): array
{
    return array_map(static fn ($view): string => $view->code, $result->rows);
}

/**
 * Five live categories, an inactive one among them, a soft-deleted one and two whose names hold a % and an underscore.
 *
 * @return array{w: array<string, mixed>, ids: array<string, string>}
 */
function lecWorld(): array
{
    $w = expWorld();
    $ids = [];

    foreach (['C', 'A', 'E', 'B', 'D'] as $code) {
        $ids[$code] = ExpenseSeed::category($w['operating'], ['code' => $code, 'name' => 'Name '.$code, 'is_active' => $code !== 'B']);
    }

    ExpenseSeed::category($w['operating'], ['code' => 'GONE', 'deleted_at' => FinanceSeed::NOW]);
    $ids['PCT'] = ExpenseSeed::category($w['operating'], ['code' => 'PCT', 'name' => '100% sure']);
    $ids['UND'] = ExpenseSeed::category($w['operating'], ['code' => 'UND', 'name' => 'a_b']);
    $ids['XYZ'] = ExpenseSeed::category($w['operating'], ['code' => 'XYZ', 'name' => 'axb']);

    return ['w' => $w, 'ids' => $ids];
}

it('lists live categories by code then id, soft-deleted ones left out, with every field of the view (AC-10)', function () {
    ['w' => $w, 'ids' => $ids] = lecWorld();

    $result = lecList($w['viewer']);

    expect(lecCodes($result))->toBe(['A', 'B', 'C', 'D', 'E', 'PCT', 'UND', 'XYZ'])
        ->and($result->nextAfterCode)->toBeNull()
        ->and($result->nextAfterId)->toBeNull()
        ->and($result->rows[0]->toArray())->toBe([
            'category_id' => $ids['A'],
            'code' => 'A',
            'name' => 'Name A',
            'account_id' => $w['operating'],
            'is_active' => true,
            'created_by' => null,
            'created_at' => FinanceSeed::NOW,
            'updated_at' => FinanceSeed::NOW,
            'deleted_at' => null,
        ]);
});

it('filters by a strict boolean is_active and by q over code and name, with a literal % and _ (AC-10)', function () {
    ['w' => $w] = lecWorld();

    expect(lecCodes(lecList($w['viewer'], ['is_active' => false])))->toBe(['B'])
        ->and(lecCodes(lecList($w['viewer'], ['is_active' => true])))->toBe(['A', 'C', 'D', 'E', 'PCT', 'UND', 'XYZ'])
        ->and(lecCodes(lecList($w['viewer'], ['q' => 'name c'])))->toBe(['C'])
        ->and(lecCodes(lecList($w['viewer'], ['q' => 'pc'])))->toBe(['PCT'])
        ->and(lecCodes(lecList($w['viewer'], ['q' => '100%'])))->toBe(['PCT'])
        ->and(lecCodes(lecList($w['viewer'], ['q' => 'a_b'])))->toBe(['UND'])
        ->and(lecCodes(lecList($w['viewer'], ['q' => '  b  ', 'is_active' => false])))->toBe(['B'])
        ->and(lecCodes(lecList($w['viewer'], ['q' => 'GONE'])))->toBe([]);
});

it('refuses every invalid filter validation, case-sensitively (AC-10)', function () {
    ['w' => $w] = lecWorld();

    $bad = [
        'a string for the flag' => ['is_active' => 'true'],
        'an integer for the flag' => ['is_active' => 1],
        'null for the flag' => ['is_active' => null],
        'a blank q' => ['q' => '   '],
        'an empty q' => ['q' => ''],
        'a q of 101 characters' => ['q' => str_repeat('x', 101)],
        'a q of the wrong kind' => ['q' => 5],
        'an unknown filter' => ['status' => 'x'],
        'a mis-cased filter' => ['Is_Active' => true],
        'a filter named code' => ['code' => 'A'],
    ];

    foreach ($bad as $name => $filters) {
        $refused = expRefusal(FinanceRefusal::Validation, fn () => lecList($w['viewer'], $filters), $name);

        expect($refused)->toBeInstanceOf(FinanceRefused::class);
    }

    expect(lecCodes(lecList($w['viewer'], ['q' => str_repeat('x', 100)])))->toBe([]);
});

it('refuses a page size outside 1 to 200, a string and a float, and defaults to 50 (AC-10)', function () {
    ['w' => $w] = lecWorld();

    foreach ([0, 201, -1, '50', 50.0, true, []] as $size) {
        $refused = expRefusal(FinanceRefusal::PageSizeInvalid, fn () => lecList($w['viewer'], [], $size));

        expect($refused->field)->toBe('page_size');
    }

    expect(count(lecList($w['viewer'], [], 200)->rows))->toBe(8)
        ->and(count(lecList($w['viewer'], [], null)->rows))->toBe(8)
        ->and(count(lecList($w['viewer'], [], 1)->rows))->toBe(1);
});

it('walks the pages by keyset, none repeated and none missed, over five rows at size two (AC-10)', function () {
    $w = expWorld();

    foreach (['A', 'B', 'C', 'D', 'E'] as $code) {
        ExpenseSeed::category($w['operating'], ['code' => $code]);
    }

    $seen = [];
    $after = [null, null];
    $pages = 0;

    do {
        $page = lecList($w['viewer'], [], 2, $after[0], $after[1]);
        $seen = [...$seen, ...lecCodes($page)];
        $after = [$page->nextAfterCode, $page->nextAfterId];
        $pages++;
    } while ($after[0] !== null && $pages < 10);

    expect($seen)->toBe(['A', 'B', 'C', 'D', 'E'])->and($pages)->toBe(3);

    // The last full page carries no cursor when nothing follows it.
    expect(lecList($w['viewer'], [], 5)->nextAfterCode)->toBeNull()
        ->and(lecList($w['viewer'], [], 4)->nextAfterCode)->toBe('D');
});

it('refuses a cursor of one half or malformed cursor_invalid, and accepts a lower-case code and id (AC-10)', function () {
    ['w' => $w, 'ids' => $ids] = lecWorld();

    foreach ([['A', null], [null, $ids['A']], ['A', 'x'], [' A', $ids['A']], [5, $ids['A']], ['A', 5]] as [$code, $id]) {
        $refused = expRefusal(FinanceRefusal::CursorInvalid, fn () => lecList($w['viewer'], [], 2, $code, $id));

        expect($refused->field)->toBe('cursor');
    }

    expect(lecCodes(lecList($w['viewer'], [], 2, 'a', strtolower($ids['A']))))->toBe(['B', 'C']);
});

it('refuses a caller without finance.expenses.view not_permitted, before the filters are read (AC-10, AC-61)', function () {
    $w = expWorld();

    foreach ([$w['recorder'], $w['manager'], FinanceSeed::nobody('exp-nobody')] as $caller) {
        [$statements, $thrown] = cashStatements(fn () => lecList($caller, ['bogus' => 1], 0));

        expect($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::NotPermitted);

        foreach (['expense_categories', 'expenses'] as $table) {
            expect(cashStatementsOn($statements, $table))->toBe([], $table);
        }
    }
});

it('judges the page size, then the cursor, then the filters, each before any read (AC-10)', function () {
    $w = expWorld();

    $order = [
        [fn () => lecList($w['viewer'], ['bogus' => 1], 0, 'A', null), FinanceRefusal::PageSizeInvalid],
        [fn () => lecList($w['viewer'], ['bogus' => 1], 5, 'A', null), FinanceRefusal::CursorInvalid],
        [fn () => lecList($w['viewer'], ['bogus' => 1], 5), FinanceRefusal::Validation],
    ];

    foreach ($order as [$call, $reason]) {
        [$statements, $thrown] = cashStatements($call);

        expect($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe($reason)
            ->and(cashStatementsOn($statements, 'expense_categories'))->toBe([]);
    }
});

it('reads one page in one statement, with no lock, no transaction and no audit row (AC-10, AC-56)', function () {
    ['w' => $w] = lecWorld();
    $counts = expState();

    [$before, $after, $thrown] = cashStatementsAroundTransaction(fn () => lecList($w['viewer'], ['is_active' => true], 3));

    expect($thrown)->toBeNull()
        ->and($after)->toBe([])
        ->and(cashStatementsOn($before, 'expense_categories'))->toHaveCount(1)
        ->and(expState())->toBe($counts);

    foreach ($before as $sql) {
        expect(stripos($sql, 'for update'))->toBeFalse()
            ->and(stripos($sql, 'insert '))->toBeFalse();
    }
});
