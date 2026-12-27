<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Statements;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| QA probes: the general ledger's cursor at its edges, several lines of one
| entry on one account, a back-dated entry, and the effective branch (T-049
| QA; AC-10, AC-27, AC-28, AC-29, AC-30, AC-32)
|--------------------------------------------------------------------------
|
| The cash account's ledger for March, in the order (date, entry number, line):
|
|   1  2026-03-05  JE-000003 line 1  debit  10.0000   running  10.0000   (posted third, dated first)
|   2  2026-03-10  JE-000001 line 1  debit 100.0000   running 110.0000   (one entry, two lines on cash)
|   3  2026-03-10  JE-000001 line 2  debit  50.0000   running 160.0000
|   4  2026-03-10  JE-000002 line 1  debit  25.0000   running 185.0000
|   5  2026-03-20  JE-000004 line 2  credit 40.0000   running 145.0000
|   6  2026-03-31  JE-000005 line 1  debit   5.0000   running 150.0000
|
| Total debit 190.0000, total credit 40.0000, closing 150.0000.
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/qa-statement-fixture.php';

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
 * @return array{accounts: array<array-key, string>, year: string, periods: array<int, string>, admin: string, viewer: string}
 */
function qaStmPagingWorld(): array
{
    $w = qaStmWorld(qaStmSmallChart());
    $a = $w['accounts'];

    jrnPost([
        'source_type' => 'manual',
        'source_id' => null,
        'entry_date' => '2026-03-10',
        'description' => 'Split receipt',
        'lines' => [
            ['account_id' => $a['1100'], 'debit' => '100.0000', 'memo' => 'first half'],
            ['account_id' => $a['1100'], 'debit' => '50.0000', 'memo' => 'second half'],
            ['account_id' => $a['4100'], 'credit' => '150.0000'],
        ],
    ]);
    stmPost('2026-03-10', $a['1100'], $a['3100'], '25.0000');
    stmPost('2026-03-05', $a['1100'], $a['3100'], '10.0000');
    jrnPost([
        'source_type' => 'manual',
        'source_id' => null,
        'entry_date' => '2026-03-20',
        'description' => 'Withdrawal',
        'lines' => [['account_id' => $a['3100'], 'debit' => '40.0000'], ['account_id' => $a['1100'], 'credit' => '40.0000']],
    ]);
    stmPost('2026-03-31', $a['1100'], $a['3100'], '5.0000');

    return $w;
}

/**
 * Every page of a ledger, following the cursor each page returns.
 *
 * @param  array<string, mixed>  $base
 * @return list<array<string, mixed>>
 */
function qaStmAllPages(string $viewer, array $base, int $size): array
{
    $pages = [];
    $cursor = [];

    do {
        $page = stmLedger($base + ['page_size' => $size] + $cursor, $viewer)->toArray();
        $pages[] = $page;
        $cursor = $page['next_after_number'] === null ? [] : [
            'after_entry_date' => $page['next_after_entry_date'],
            'after_number' => $page['next_after_number'],
            'after_line_no' => $page['next_after_line_no'],
        ];
    } while ($cursor !== [] && count($pages) < 20);

    return $pages;
}

it('orders the cash ledger by date, then number, then line, whatever order the entries were posted in, with a continuous running balance', function () {
    $w = qaStmPagingWorld();

    $page = stmLedger(['account_id' => $w['accounts']['1100'], 'from' => '2026-03-01', 'to' => '2026-03-31'], $w['viewer'])->toArray();

    expect(qaStmPageRows($page))->toBe([
        ['JE-000003', 1, '10.0000'],
        ['JE-000001', 1, '110.0000'],
        ['JE-000001', 2, '160.0000'],
        ['JE-000002', 1, '185.0000'],
        ['JE-000004', 2, '145.0000'],
        ['JE-000005', 1, '150.0000'],
    ])
        ->and([$page['opening_balance'], $page['total_debit'], $page['total_credit'], $page['closing_balance']])->toBe(['0.0000', '190.0000', '40.0000', '150.0000'])
        ->and([$page['next_after_entry_date'], $page['next_after_number'], $page['next_after_line_no']])->toBe([null, null, null])
        ->and(array_column($page['rows'], 'memo'))->toBe([null, 'first half', 'second half', null, null, null]);
});

it('pages by every size from 1 to 7 and 200 so that the pages concatenate to the one page, and flags the last page exactly (AC-29)', function (int $size) {
    $w = qaStmPagingWorld();
    $base = ['account_id' => $w['accounts']['1100'], 'from' => '2026-03-01', 'to' => '2026-03-31'];

    $whole = qaStmPageRows(stmLedger($base, $w['viewer'])->toArray());
    $pages = qaStmAllPages($w['viewer'], $base, $size);
    $joined = array_merge(...array_map(qaStmPageRows(...), $pages));

    expect($joined)->toBe($whole)
        ->and(count($pages))->toBe((int) ceil(6 / $size))
        ->and(array_map(static fn (array $page): int => count($page['rows']), array_slice($pages, 0, -1)))->each->toBe($size);

    $last = $pages[count($pages) - 1];

    expect($last['next_after_entry_date'])->toBeNull()
        ->and($last['next_after_number'])->toBeNull()
        ->and($last['next_after_line_no'])->toBeNull()
        ->and($last['rows'][count($last['rows']) - 1]['running_balance'])->toBe($last['closing_balance']);

    foreach (array_slice($pages, 0, -1) as $page) {
        expect($page['next_after_number'])->not->toBeNull();
    }

    // The header of every page is the same: the totals are of the whole range, never of the page.
    foreach ($pages as $page) {
        expect([$page['opening_balance'], $page['total_debit'], $page['total_credit'], $page['closing_balance']])->toBe(['0.0000', '190.0000', '40.0000', '150.0000']);
    }
})->with([
    'one row a page' => [1],
    'two rows a page' => [2],
    'three rows a page' => [3],
    'four rows a page' => [4],
    'five rows a page' => [5],
    'six rows a page, exactly the ledger' => [6],
    'seven rows a page, more than the ledger' => [7],
    'the largest page' => [200],
]);

it('ends a ledger whose row count is an exact multiple of the page size with no cursor, never with a dangling empty page', function () {
    $w = qaStmPagingWorld();
    $base = ['account_id' => $w['accounts']['1100'], 'from' => '2026-03-01', 'to' => '2026-03-31'];

    $pages = qaStmAllPages($w['viewer'], $base, 3);

    expect(count($pages))->toBe(2)
        ->and(qaStmPageRows($pages[0]))->toBe([['JE-000003', 1, '10.0000'], ['JE-000001', 1, '110.0000'], ['JE-000001', 2, '160.0000']])
        ->and([$pages[0]['next_after_entry_date'], $pages[0]['next_after_number'], $pages[0]['next_after_line_no']])->toBe(['2026-03-10', 'JE-000001', 2])
        ->and(qaStmPageRows($pages[1]))->toBe([['JE-000002', 1, '185.0000'], ['JE-000004', 2, '145.0000'], ['JE-000005', 1, '150.0000']])
        ->and($pages[1]['next_after_number'])->toBeNull();
});

it('continues from a cursor placed inside an entry that has two lines on the account, and from one past the entry\'s last line', function () {
    $w = qaStmPagingWorld();
    $base = ['account_id' => $w['accounts']['1100'], 'from' => '2026-03-01', 'to' => '2026-03-31'];

    $inside = stmLedger($base + ['after_entry_date' => '2026-03-10', 'after_number' => 'JE-000001', 'after_line_no' => 1], $w['viewer'])->toArray();
    $past = stmLedger($base + ['after_entry_date' => '2026-03-10', 'after_number' => 'JE-000001', 'after_line_no' => 200], $w['viewer'])->toArray();

    expect(qaStmPageRows($inside))->toBe([['JE-000001', 2, '160.0000'], ['JE-000002', 1, '185.0000'], ['JE-000004', 2, '145.0000'], ['JE-000005', 1, '150.0000']])
        ->and(qaStmPageRows($past))->toBe([['JE-000002', 1, '185.0000'], ['JE-000004', 2, '145.0000'], ['JE-000005', 1, '150.0000']])
        ->and([$inside['opening_balance'], $inside['total_debit'], $inside['closing_balance']])->toBe(['0.0000', '190.0000', '150.0000']);
});

it('continues from a cursor that names no row by the order of date, then number, then line, never by posting order (AC-29)', function () {
    $w = qaStmPagingWorld();
    $base = ['account_id' => $w['accounts']['1100'], 'from' => '2026-03-01', 'to' => '2026-03-31'];

    // JE-000003 is dated 2026-03-05, so on 2026-03-10 it sorts before JE-000001: nothing of 2026-03-10 follows this cursor.
    $cursor = stmLedger($base + ['after_entry_date' => '2026-03-10', 'after_number' => 'JE-000003', 'after_line_no' => 1], $w['viewer'])->toArray();

    expect(qaStmPageRows($cursor))->toBe([['JE-000004', 2, '145.0000'], ['JE-000005', 1, '150.0000']]);
});

it('answers a cursor at the last row, past the range, or before it, as AC-29 says, with the totals intact', function () {
    $w = qaStmPagingWorld();
    $base = ['account_id' => $w['accounts']['1100'], 'from' => '2026-03-01', 'to' => '2026-03-31'];

    $atLast = stmLedger($base + ['after_entry_date' => '2026-03-31', 'after_number' => 'JE-000005', 'after_line_no' => 1], $w['viewer'])->toArray();
    $past = stmLedger($base + ['after_entry_date' => '2026-04-15', 'after_number' => 'ZZZ', 'after_line_no' => 1], $w['viewer'])->toArray();
    $before = stmLedger($base + ['after_entry_date' => '2026-02-01', 'after_number' => 'A', 'after_line_no' => 1], $w['viewer'])->toArray();
    $lower = stmLedger($base + ['after_entry_date' => '2026-03-10', 'after_number' => 'je-000001', 'after_line_no' => 2], $w['viewer'])->toArray();

    foreach ([$atLast, $past] as $empty) {
        expect($empty['rows'])->toBe([])
            ->and([$empty['next_after_entry_date'], $empty['next_after_number'], $empty['next_after_line_no']])->toBe([null, null, null])
            ->and([$empty['opening_balance'], $empty['total_debit'], $empty['total_credit'], $empty['closing_balance']])->toBe(['0.0000', '190.0000', '40.0000', '150.0000']);
    }

    expect(qaStmPageRows($before)[0])->toBe(['JE-000003', 1, '10.0000'])
        ->and(count($before['rows']))->toBe(6)
        ->and(qaStmPageRows($lower)[0])->toBe(['JE-000002', 1, '185.0000']);
});

it('refuses a partial or malformed cursor as cursor_invalid and an out-of-range page size as page_size_invalid, writing nothing (AC-29)', function () {
    $w = qaStmPagingWorld();
    $base = ['account_id' => $w['accounts']['1100'], 'from' => '2026-03-01', 'to' => '2026-03-31'];
    $before = stmState();

    $cursors = [
        'a date alone' => ['after_entry_date' => '2026-03-10'],
        'a number and a line without a date' => ['after_number' => 'JE-000001', 'after_line_no' => 1],
        'a line of 201' => ['after_entry_date' => '2026-03-10', 'after_number' => 'JE-000001', 'after_line_no' => 201],
        'a line of 0' => ['after_entry_date' => '2026-03-10', 'after_number' => 'JE-000001', 'after_line_no' => 0],
        'a number with a tab' => ['after_entry_date' => '2026-03-10', 'after_number' => "JE\t1", 'after_line_no' => 1],
        'a 31 character number' => ['after_entry_date' => '2026-03-10', 'after_number' => str_repeat('J', 31), 'after_line_no' => 1],
        'a date that is not a date' => ['after_entry_date' => '2026-02-30', 'after_number' => 'JE-000001', 'after_line_no' => 1],
    ];

    foreach ($cursors as $name => $cursor) {
        $refused = stmRefusal(fn () => stmLedger($base + $cursor, $w['viewer']));

        expect($refused->reason)->toBe(FinanceRefusal::CursorInvalid, $name)
            ->and($refused->field)->toBe('cursor');
    }

    foreach ([0, 201, -1, '10', 10.0, null, true] as $size) {
        $refused = stmRefusal(fn () => stmLedger($base + ['page_size' => $size], $w['viewer']));

        expect($refused->reason)->toBe(FinanceRefusal::PageSizeInvalid)
            ->and($refused->field)->toBe('page_size');
    }

    expect(stmLedger($base + ['page_size' => 200], $w['viewer'])->toArray()['rows'])->toHaveCount(6)
        ->and(stmState())->toBe($before);
});

it('takes an account id in lower case and refuses one that is padded, an array or missing, as a validation fault naming account_id', function () {
    $w = qaStmPagingWorld();
    $cash = $w['accounts']['1100'];
    $range = ['from' => '2026-03-01', 'to' => '2026-03-31'];

    expect(stmLedger(['account_id' => strtolower($cash)] + $range, $w['viewer'])->toArray()['account']['account_id'])->toBe($cash);

    foreach ([$cash.' ', [$cash], 12345, null, ''] as $bad) {
        $refused = stmRefusal(fn () => stmLedger(['account_id' => $bad] + $range, $w['viewer']));

        expect($refused->reason)->toBe(FinanceRefusal::Validation)
            ->and($refused->field)->toBe('account_id');
    }

    $missing = stmRefusal(fn () => stmLedger($range, $w['viewer']));

    expect($missing->reason)->toBe(FinanceRefusal::Validation)
        ->and($missing->field)->toBe('account_id');
});

// ---- the effective branch of a line ---------------------------------------------------

it('reads a line\'s own branch before its entry\'s: the filter, the row\'s branch and the balances all follow the line', function () {
    $w = qaStmWorld(qaStmSmallChart());
    $a = $w['accounts'];
    $bx = stmBranch();
    $by = stmBranch();

    stmPost('2026-03-01', $a['1100'], $a['4100'], '1000.0000', ['branch_id' => $bx]);
    stmPost('2026-03-02', $a['1100'], $a['4100'], '500.0000', ['branch_id' => $bx], null, $by);
    stmPost('2026-03-03', $a['6100'], $a['1100'], '200.0000');
    stmPost('2026-03-04', $a['6100'], $a['1100'], '70.0000', [], $by);

    $range = ['from' => '2026-03-01', 'to' => '2026-03-31'];
    $ask = static fn (string $code, ?string $branch) => stmLedger(['account_id' => $a[$code]] + $range + ($branch === null ? [] : ['branch_id' => $branch]), $w['viewer'])->toArray();

    // Cash: both receipts follow their entry's branch (the cash lines carry none); the rent payments' cash lines have no branch at all.
    $cashBx = $ask('1100', $bx);
    $cashBy = $ask('1100', $by);
    // Sales: the second receipt's sales line carries branch BY, over its entry's BX.
    $salesBx = $ask('4100', $bx);
    $salesBy = $ask('4100', $by);
    $rentAll = $ask('6100', null);
    $rentBy = $ask('6100', $by);

    expect(array_column($cashBx['rows'], 'branch_id'))->toBe([$bx, $bx])
        ->and([$cashBx['total_debit'], $cashBx['total_credit'], $cashBx['closing_balance']])->toBe(['1500.0000', '0.0000', '1500.0000'])
        ->and($cashBy['rows'])->toBe([])
        ->and([$cashBy['total_debit'], $cashBy['closing_balance']])->toBe(['0.0000', '0.0000'])
        ->and(array_column($salesBx['rows'], 'credit'))->toBe(['1000.0000'])
        ->and(array_column($salesBy['rows'], 'credit'))->toBe(['500.0000'])
        ->and(array_column($salesBy['rows'], 'branch_id'))->toBe([$by])
        ->and(array_column($rentAll['rows'], 'branch_id'))->toBe([null, $by])
        ->and([$rentAll['total_debit'], $rentBy['total_debit'], $rentBy['closing_balance']])->toBe(['270.0000', '70.0000', '70.0000'])
        ->and($cashBx['branch_id'])->toBe($bx);

    // A lower-case filter finds the same lines, and the answer names the branch in upper case.
    $lower = $ask('4100', strtolower($by));

    expect(array_column($lower['rows'], 'credit'))->toBe(['500.0000'])
        ->and($lower['branch_id'])->toBe($by);

    // The opening balance of a filtered ledger is the filtered balance before the range, not the account's.
    $april = stmLedger(['account_id' => $a['4100'], 'from' => '2026-04-01', 'to' => '2026-04-30', 'branch_id' => $by], $w['viewer'])->toArray();

    expect([$april['opening_balance'], $april['closing_balance'], $april['rows']])->toBe(['500.0000', '500.0000', []]);
});

it('keeps the filtered general ledger of every account equal to the filtered period trial balance, with the entry-level branch as the fallback (AC-32)', function () {
    $w = qaStmWorld(qaStmSmallChart());
    $a = $w['accounts'];
    $bx = stmBranch();
    $by = stmBranch();

    stmPost('2026-03-01', $a['1100'], $a['4100'], '1000.0000', ['branch_id' => $bx]);
    stmPost('2026-03-02', $a['1100'], $a['4100'], '500.0000', ['branch_id' => $bx], null, $by);
    stmPost('2026-03-04', $a['6100'], $a['1100'], '70.0000', [], $by);

    foreach ([$bx, $by] as $branch) {
        $tb = stmTrialBalance(['from' => '2026-03-01', 'to' => '2026-03-31', 'branch_id' => $branch], $w['viewer'])->toArray();

        expect($tb['is_balanced'])->toBeNull();

        foreach (qaStmTbMap($tb) as $code => $figures) {
            $ledger = stmLedger(['account_id' => $a[(string) $code], 'from' => '2026-03-01', 'to' => '2026-03-31', 'branch_id' => $branch], $w['viewer'])->toArray();

            expect([$ledger['total_debit'], $ledger['total_credit']])->toBe([$figures[2], $figures[3]], "account {$code} in branch {$branch}");
        }
    }
});
