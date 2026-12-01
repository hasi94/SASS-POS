<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Features\ListExpenses;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Expenses\ExpenseStatus;
use Flexipos\Finance\Features\ListExpenses\ListExpenses;
use Flexipos\Finance\Features\ListExpenses\ListExpensesHandler;
use Flexipos\Finance\Features\ListExpenses\ListExpensesResult;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\ExpenseSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-046 plan step E4 - ListExpenses (AC-55, AC-56, AC-61)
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
function lexList(?string $actor, array $filters = [], mixed $size = null, mixed $afterDate = null, mixed $afterId = null): ListExpensesResult
{
    return app(ListExpensesHandler::class)->handle(new ListExpenses($filters, $size, $afterDate, $afterId, $actor));
}

/**
 * @return list<string>
 */
function lexIds(ListExpensesResult $result): array
{
    return array_map(static fn ($summary): string => $summary->expenseId, $result->rows);
}

/**
 * Seven expenses, one per status and one more, over four dates, two categories and two branches; the paid one has a payment row.
 *
 * @return array{w: array<string, mixed>, cat: array<string, string>, e: array<string, string>, payment: string}
 */
function lexWorld(): array
{
    $w = expWorld();
    $cat = ['rent' => ExpenseSeed::category($w['operating'], ['code' => 'RENT']), 'fuel' => ExpenseSeed::category($w['other'], ['code' => 'FUEL'])];
    $e = [];

    $rows = [
        'a' => ['rent', 'branch', 'recorder', '2026-03-01', 'submitted', '10.0000'],
        'b' => ['rent', 'branch2', 'recorder', '2026-03-05', 'approved', '20.5000'],
        'c' => ['fuel', 'branch', 'approver', '2026-03-05', 'paid', '30.0000'],
        'd' => ['fuel', 'branch2', 'approver', '2026-03-09', 'rejected', '40.0000'],
        'e' => ['rent', 'branch', 'recorder', '2026-03-09', 'cancelled', '50.0000'],
        'f' => ['rent', 'branch', 'recorder', '2026-03-12', 'reversed', '60.0000'],
    ];

    foreach ($rows as $key => [$category, $branch, $recorder, $date, $status, $amount]) {
        $e[$key] = ExpenseSeed::expense($cat[$category], $w[$branch], $w[$recorder], [
            'id' => '01HZ'.str_pad((string) (array_search($key, array_keys($rows), true) + 1), 22, '0', STR_PAD_LEFT),
            'expense_date' => $date, 'status' => $status, 'amount' => $amount, 'description' => 'Expense '.$key, 'reference' => $key === 'a' ? 'REF-A' : null,
        ]);
    }

    $fa = CashSeed::financialAccount($w['cash'], ['code' => 'TILL']);

    return ['w' => $w, 'cat' => $cat, 'e' => $e, 'payment' => ExpenseSeed::payment($e['c'], $fa)];
}

it('lists every status, newest first by date then id descending, with the summary of AC-55 (AC-55)', function () {
    ['w' => $w, 'cat' => $cat, 'e' => $e, 'payment' => $payment] = lexWorld();

    $result = lexList($w['viewer']);

    expect(lexIds($result))->toBe([$e['f'], $e['e'], $e['d'], $e['c'], $e['b'], $e['a']])
        ->and($result->nextAfterDate)->toBeNull()
        ->and($result->nextAfterId)->toBeNull()
        ->and($result->rows[3]->toArray())->toBe([
            'expense_id' => $e['c'],
            'category_id' => $cat['fuel'],
            'category_code' => 'FUEL',
            'branch_id' => $w['branch'],
            'expense_date' => '2026-03-05',
            'amount' => '30.0000',
            'reference' => null,
            'description' => 'Expense c',
            'status' => 'paid',
            'recorded_by' => $w['approver'],
            'expense_payment_id' => $payment,
        ])
        ->and($result->rows[5]->reference)->toBe('REF-A')
        ->and($result->rows[5]->expensePaymentId)->toBeNull();

    // Every status is on the page unless filtered.
    $statuses = array_map(static fn ($summary): string => $summary->status, $result->rows);
    sort($statuses);

    expect($statuses)->toBe(['approved', 'cancelled', 'paid', 'rejected', 'reversed', 'submitted']);
});

it('filters by from and to, inclusive, by status, category, branch and recorder, and a filter that names nothing matches nothing (AC-55)', function () {
    ['w' => $w, 'cat' => $cat, 'e' => $e] = lexWorld();

    expect(lexIds(lexList($w['viewer'], ['from' => '2026-03-09'])))->toBe([$e['f'], $e['e'], $e['d']])
        ->and(lexIds(lexList($w['viewer'], ['to' => '2026-03-01'])))->toBe([$e['a']])
        ->and(lexIds(lexList($w['viewer'], ['from' => '2026-03-05', 'to' => '2026-03-09'])))->toBe([$e['e'], $e['d'], $e['c'], $e['b']])
        ->and(lexIds(lexList($w['viewer'], ['status' => 'approved'])))->toBe([$e['b']])
        ->and(lexIds(lexList($w['viewer'], ['status' => 'reversed'])))->toBe([$e['f']])
        ->and(lexIds(lexList($w['viewer'], ['category_id' => $cat['fuel']])))->toBe([$e['d'], $e['c']])
        ->and(lexIds(lexList($w['viewer'], ['category_id' => strtolower($cat['fuel'])])))->toBe([$e['d'], $e['c']])
        ->and(lexIds(lexList($w['viewer'], ['branch_id' => $w['branch2']])))->toBe([$e['d'], $e['b']])
        ->and(lexIds(lexList($w['viewer'], ['recorded_by' => $w['approver']])))->toBe([$e['d'], $e['c']])
        ->and(lexIds(lexList($w['viewer'], ['category_id' => '01HZ0000000000000000000ZZ9'])))->toBe([])
        ->and(lexIds(lexList($w['viewer'], ['branch_id' => '01HZ0000000000000000000ZZ9'])))->toBe([])
        ->and(lexIds(lexList($w['viewer'], ['recorded_by' => '01HZ0000000000000000000ZZ9'])))->toBe([])
        ->and(lexIds(lexList($w['viewer'], ['status' => 'approved', 'branch_id' => $w['branch']])))->toBe([])
        ->and(lexIds(lexList($w['viewer'], ['from' => '2026-03-05', 'to' => '2026-03-05', 'status' => 'paid'])))->toBe([$e['c']]);
});

it('refuses a date filter that is not a real Y-m-d invalid_date, and an unknown or mis-cased filter or status validation (AC-55)', function () {
    ['w' => $w] = lexWorld();

    foreach (['from', 'to'] as $key) {
        foreach (['2026-02-30', '2026-1-1', '2026-03-05 10:00:00', 5, null, ''] as $bad) {
            expect(expRefusal(FinanceRefusal::InvalidDate, fn () => lexList($w['viewer'], [$key => $bad]))->field)->toBe($key);
        }
    }

    $bad = [
        'a mis-cased status' => ['status' => 'Approved'],
        'an upper-case status' => ['status' => 'PAID'],
        'a draft' => ['status' => 'draft'],
        'a non-string status' => ['status' => 1],
        'a null status' => ['status' => null],
        'a malformed category' => ['category_id' => 'x'],
        'a malformed branch' => ['branch_id' => 7],
        'a malformed recorder' => ['recorded_by' => null],
        'an unknown filter' => ['amount' => '1'],
        'a mis-cased filter' => ['Status' => 'paid'],
        'q is not a filter here' => ['q' => 'x'],
    ];

    foreach ($bad as $name => $filters) {
        expRefusal(FinanceRefusal::Validation, fn () => lexList($w['viewer'], $filters), $name);
    }
});

it('refuses a page size outside 1 to 200, a string and a float, and defaults to 50 (AC-55)', function () {
    ['w' => $w] = lexWorld();

    foreach ([0, 201, -1, '50', 50.0, true] as $size) {
        expect(expRefusal(FinanceRefusal::PageSizeInvalid, fn () => lexList($w['viewer'], [], $size))->field)->toBe('page_size');
    }

    expect(count(lexList($w['viewer'], [], 200)->rows))->toBe(6)
        ->and(count(lexList($w['viewer'])->rows))->toBe(6)
        ->and(count(lexList($w['viewer'], [], 1)->rows))->toBe(1);
});

it('walks the pages by keyset over a date tie, none repeated and none missed (AC-55)', function () {
    ['w' => $w, 'e' => $e] = lexWorld();

    $seen = [];
    $after = [null, null];
    $pages = 0;

    do {
        $page = lexList($w['viewer'], [], 2, $after[0], $after[1]);
        $seen = [...$seen, ...lexIds($page)];
        $after = [$page->nextAfterDate, $page->nextAfterId];
        $pages++;
    } while ($after[0] !== null && $pages < 10);

    expect($seen)->toBe([$e['f'], $e['e'], $e['d'], $e['c'], $e['b'], $e['a']])->and($pages)->toBe(3);

    $first = lexList($w['viewer'], [], 4);

    expect($first->nextAfterDate)->toBe('2026-03-05')->and($first->nextAfterId)->toBe($e['c'])
        ->and(lexIds(lexList($w['viewer'], [], 4, '2026-03-05', $e['c'])))->toBe([$e['b'], $e['a']])
        ->and(lexList($w['viewer'], [], 6)->nextAfterDate)->toBeNull();
});

it('refuses a cursor of one half or malformed cursor_invalid, and takes a lower-case id (AC-55)', function () {
    ['w' => $w, 'e' => $e] = lexWorld();

    foreach ([['2026-03-05', null], [null, $e['c']], ['2026-02-30', $e['c']], ['2026-03-05', 'x'], [5, $e['c']]] as [$date, $id]) {
        expect(expRefusal(FinanceRefusal::CursorInvalid, fn () => lexList($w['viewer'], [], 2, $date, $id))->field)->toBe('cursor');
    }

    expect(lexIds(lexList($w['viewer'], [], 2, '2026-03-05', strtolower($e['c']))))->toBe([$e['b'], $e['a']]);
});

it('judges the page size, then the cursor, then the filters, each before any read (AC-55)', function () {
    $w = expWorld();

    foreach ([
        [fn () => lexList($w['viewer'], ['bogus' => 1], 0, '2026-03-05', null), FinanceRefusal::PageSizeInvalid],
        [fn () => lexList($w['viewer'], ['bogus' => 1], 5, '2026-03-05', null), FinanceRefusal::CursorInvalid],
        [fn () => lexList($w['viewer'], ['bogus' => 1], 5), FinanceRefusal::Validation],
        [fn () => lexList($w['viewer'], ['from' => 'x', 'status' => 'x'], 5), FinanceRefusal::InvalidDate],
    ] as [$call, $reason]) {
        [$statements, $thrown] = cashStatements($call);

        expect($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe($reason)
            ->and(cashStatementsOn($statements, 'expenses'))->toBe([]);
    }
});

it('refuses a caller without finance.expenses.view not_permitted before the filters are read (AC-55, AC-61)', function () {
    $w = expWorld();

    foreach ([$w['recorder'], $w['approver'], $w['payer'], $w['manager'], FinanceSeed::nobody('exp-nobody')] as $caller) {
        [$statements, $thrown] = cashStatements(fn () => lexList($caller, ['bogus' => 1], 0));

        expect($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::NotPermitted)
            ->and(cashStatementsOn($statements, 'expenses'))->toBe([]);
    }
});

it('reads one page in one statement, with no lock, no transaction and no audit row, whatever the page holds (AC-55, AC-56)', function () {
    ['w' => $w] = lexWorld();
    $counts = expState();

    [$before, $after, $thrown] = cashStatementsAroundTransaction(fn () => lexList($w['viewer'], ['from' => '2026-03-01'], 6));

    expect($thrown)->toBeNull()
        ->and($after)->toBe([])
        ->and(cashStatementsOn($before, 'expenses'))->toHaveCount(1)
        ->and(cashStatementsOn($before, 'expense_payments'))->toHaveCount(1)
        ->and(expState())->toBe($counts);

    foreach ($before as $sql) {
        expect(stripos($sql, 'for update'))->toBeFalse()
            ->and(stripos($sql, 'insert '))->toBeFalse();
    }

    // The one statement that names `expenses` is the same one that names its category and its payment: a join, not a read per row.
    expect(cashStatementsOn($before, 'expenses'))->toBe(cashStatementsOn($before, 'expense_payments'));

    foreach (ExpenseStatus::cases() as $status) {
        expect(lexIds(lexList($w['viewer'], ['status' => $status->value])))->toHaveCount(1);
    }
});
