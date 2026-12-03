<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Statements;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| QA probes: a year-end entry that is itself reversed, and the unknown-key
| refusal through all four handlers (T-049 QA; AC-1, AC-8, AC-37, AC-46,
| AC-50, AC-55, D-41)
|--------------------------------------------------------------------------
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

// ---- a year-end entry, then its reversal ------------------------------------------

it('leaves a year-end entry and its reversal out of the profit and loss and in the trial balance and the balance sheet, at each date around them (AC-37, AC-46)', function () {
    $s = stmSampleLedger();
    $close = stmYearClose($s, '2026-12-30');
    $reversal = jrnReverse($close->id, '2026-12-31', 'The year is reopened');

    $year = ['from' => '2026-01-01', 'to' => '2026-12-31'];
    $profit = stmProfit($year, $s['viewer'])->toArray();
    $around = stmProfit(['from' => '2026-12-30', 'to' => '2026-12-31'], $s['viewer'])->toArray();
    $compare = stmProfit($year + ['compare_from' => '2026-12-30', 'compare_to' => '2026-12-31'], $s['viewer'])->toArray();

    expect([$profit['total_revenue'], $profit['total_cost_of_sales'], $profit['total_operating_expenses'], $profit['net_profit']])
        ->toBe([['current' => '12000.0000'], ['current' => '3000.0000'], ['current' => '1700.7500'], ['current' => '7299.2500']])
        ->and([$around['revenue'], $around['cost_of_sales'], $around['operating_expenses']])->toBe([[], [], []])
        ->and($around['net_profit'])->toBe(['current' => '0.0000'])
        ->and($compare['net_profit'])->toBe(['current' => '7299.2500', 'comparison' => '0.0000', 'change' => '7299.2500']);

    $before = stmSheet(['as_at' => '2026-12-29'], $s['viewer'])->toArray();
    $closed = stmSheet(['as_at' => '2026-12-30'], $s['viewer'])->toArray();
    $reopened = stmSheet(['as_at' => '2026-12-31'], $s['viewer'])->toArray();

    // Closed: the retained earnings account holds the result and the result lines hold nothing; reopened: the other way round.
    expect(qaStmFigures($before['equity'], 'balance'))->toBe(['3000' => '10000.0000', '3100' => '10000.0000'])
        ->and([$before['current_year_result'], $before['prior_years_result']])->toBe(['7299.2500', '0.0000'])
        ->and(qaStmFigures($closed['equity'], 'balance'))->toBe(['3000' => '17299.2500', '3100' => '10000.0000', '3200' => '7299.2500'])
        ->and([$closed['current_year_result'], $closed['prior_years_result']])->toBe(['0.0000', '0.0000'])
        ->and(qaStmFigures($reopened['equity'], 'balance'))->toBe(qaStmFigures($before['equity'], 'balance'))
        ->and([$reopened['current_year_result'], $reopened['prior_years_result']])->toBe(['7299.2500', '0.0000']);

    foreach ([$before, $closed, $reopened] as $sheet) {
        expect([$sheet['total_equity'], $sheet['total_assets'], $sheet['difference'], $sheet['is_balanced']])->toBe(['17299.2500', '17299.2500', '0.0000', true]);
    }

    $tbClosed = qaStmTbMap(stmTrialBalance(['as_at' => '2026-12-30'], $s['viewer'])->toArray());
    $tbReopened = qaStmTbMap(stmTrialBalance(['as_at' => '2026-12-31'], $s['viewer'])->toArray());

    expect(qaStmCodes($tbClosed))->toBe(['1100', '1200', '3100', '3200'])
        ->and($tbClosed['3200'])->toBe(['0.0000', '7299.2500'])
        ->and(qaStmCodes($tbReopened))->toBe(['1100', '1200', '3100', '4100', '5000', '6100', '6200'])
        ->and($tbReopened['4100'])->toBe(['0.0000', '12000.0000'])
        ->and($reversal->id)->not->toBe($close->id);
});

it('shows the year-end entry and its reversal in the general ledgers, each as an entry of its own with the stored source fields (AC-1, AC-27, D-40)', function () {
    $s = stmSampleLedger();
    $close = stmYearClose($s, '2026-12-30');
    $reversal = jrnReverse($close->id, '2026-12-31', 'The year is reopened');

    $sales = stmLedger(['account_id' => $s['accounts']['4100'], 'from' => '2026-01-01', 'to' => '2026-12-31'], $s['viewer'])->toArray();
    $earnings = stmLedger(['account_id' => $s['accounts']['3200'], 'from' => '2026-01-01', 'to' => '2026-12-31'], $s['viewer'])->toArray();

    expect(array_map(static fn (array $row): array => [$row['entry_number'], $row['entry_status'], $row['source_type'], $row['debit'], $row['credit'], $row['running_balance']], $sales['rows']))
        ->toBe([
            ['JE-000003', 'posted', 'manual', '0.0000', '7000.0000', '7000.0000'],
            ['JE-000007', 'posted', 'manual', '0.0000', '5000.0000', '12000.0000'],
            ['JE-000011', 'reversed', 'year_close', '12000.0000', '0.0000', '0.0000'],
            ['JE-000012', 'posted', 'reversal', '0.0000', '12000.0000', '12000.0000'],
        ])
        ->and($sales['closing_balance'])->toBe('12000.0000')
        ->and([$sales['rows'][2]['entry_id'], $sales['rows'][3]['entry_id']])->toBe([$close->id, $reversal->id])
        ->and([$sales['rows'][3]['reversal_of_id'], $sales['rows'][3]['source_id']])->toBe([$close->id, $close->id])
        ->and($sales['rows'][3]['line_no'])->toBe($sales['rows'][2]['line_no'])
        ->and(array_column($earnings['rows'], 'entry_number'))->toBe(['JE-000011', 'JE-000012'])
        ->and([$earnings['total_debit'], $earnings['total_credit'], $earnings['closing_balance']])->toBe(['7299.2500', '7299.2500', '0.0000']);
});

it('keeps the change in equity between two dates equal to the profit plus the equity movement, with a year-end entry and its reversal inside the window (AC-50)', function () {
    $s = stmSampleLedger();
    $close = stmYearClose($s, '2026-12-30');
    jrnReverse($close->id, '2026-12-31', 'The year is reopened');

    $d1 = stmSheet(['as_at' => '2026-12-29'], $s['viewer'])->toArray();
    $d2 = stmSheet(['as_at' => '2026-12-31'], $s['viewer'])->toArray();
    $profit = stmProfit(['from' => '2026-12-30', 'to' => '2026-12-31'], $s['viewer'])->toArray();

    // The equity movement of the window, leaving out the year-end entry and its reversal: only those two touch an equity account.
    $earnings = stmLedger(['account_id' => $s['accounts']['3200'], 'from' => '2026-12-30', 'to' => '2026-12-31'], $s['viewer'])->toArray();
    $other = array_filter($earnings['rows'], static fn (array $row): bool => $row['source_type'] !== 'year_close' && $row['reversal_of_id'] !== $close->id);

    expect($other)->toBe([])
        ->and(bcsub((string) $d2['total_equity'], (string) $d1['total_equity'], 4))->toBe(bcadd((string) $profit['net_profit']['current'], '0', 4));
});

// ---- the unknown-key refusal, through every handler ---------------------------------

it('echoes a safe key name and counts every other one, in every statement, without ever quoting an unsafe key (AC-8, AC-55, D-41)', function () {
    $viewer = FinanceSeed::actor('qa-key-viewer', FinancePermissions::REPORTS_VIEW);
    $long = str_repeat('k', 65);
    $body = ['status' => 1, 'Status' => 2, "bad\nkey" => 3, $long => 4, '' => 5, 'état' => 6, 7 => 8, 'page_2' => 9, 'currency' => 10];

    $calls = [
        'trial balance' => fn () => stmTrialBalance($body, $viewer),
        'general ledger' => fn () => stmLedger($body, $viewer),
        'profit and loss' => fn () => stmProfit($body, $viewer),
        'balance sheet' => fn () => stmSheet($body, $viewer),
    ];

    foreach ($calls as $name => $call) {
        $refused = stmRefusal($call);

        expect($refused->reason)->toBe(FinanceRefusal::UnknownField, $name)
            ->and($refused->field)->toBe('status')
            ->and($refused->context)->toBe(['fields' => ['status', '7', 'page_2', 'currency'], 'unnamed' => 5])
            ->and($refused->getMessage())->toBe('These fields are not accepted here: status, 7, page_2, currency and 5 more.');
    }
});

it('names no field when every offending key is unsafe, and adds no unnamed count when every one is safe (AC-8, AC-55)', function () {
    $viewer = FinanceSeed::actor('qa-key-viewer', FinancePermissions::REPORTS_VIEW);
    $exact = str_repeat('b', 64);

    foreach ([
        'trial balance' => fn (array $body) => stmTrialBalance($body, $viewer),
        'general ledger' => fn (array $body) => stmLedger($body, $viewer),
        'profit and loss' => fn (array $body) => stmProfit($body, $viewer),
        'balance sheet' => fn (array $body) => stmSheet($body, $viewer),
    ] as $name => $call) {
        $unsafe = stmRefusal(fn () => $call(["x\ty" => 1, 'ÉTAT' => 2]));
        $safe = stmRefusal(fn () => $call(['currency' => 1, $exact => 2]));

        expect($unsafe->reason)->toBe(FinanceRefusal::UnknownField, $name)
            ->and($unsafe->field)->toBeNull()
            ->and($unsafe->context)->toBe(['fields' => [], 'unnamed' => 2])
            ->and($unsafe->getMessage())->toBe('Some fields are not accepted here.')
            ->and($safe->field)->toBe('currency')
            ->and($safe->context)->toBe(['fields' => ['currency', $exact]])
            ->and($safe->getMessage())->toBe("These fields are not accepted here: currency, {$exact}.");
    }
});

it('judges an unknown key before the date, the mode, the branch and the cursor of the same body, writing nothing (AC-7, AC-8)', function () {
    $s = stmSampleLedger();
    $before = stmState();
    $cash = $s['accounts']['1100'];

    foreach ([
        'trial balance' => fn () => stmTrialBalance(['as_at' => 'not a date', 'from' => '2026-01-01', 'branch_id' => 'x', 'currency' => 'USD'], $s['viewer']),
        'general ledger' => fn () => stmLedger(['account_id' => $cash, 'from' => 'no', 'after_number' => 'x', 'page_size' => 0, 'currency' => 'USD'], $s['viewer']),
        'profit and loss' => fn () => stmProfit(['from' => 'no', 'compare_from' => '2026-01-01', 'include_zero' => 'yes', 'currency' => 'USD'], $s['viewer']),
        'balance sheet' => fn () => stmSheet(['as_at' => 'no', 'branch_id' => 'x', 'include_zero' => 'yes', 'currency' => 'USD'], $s['viewer']),
    ] as $name => $call) {
        $refused = stmRefusal($call);

        expect($refused->reason)->toBe(FinanceRefusal::UnknownField, $name)
            ->and($refused->field)->toBe('currency');
    }

    expect(stmState())->toBe($before);
});

// ---- two fiscal years: the result is split at the start of the year that holds the date ----------------

/**
 * Two years: 2025 earned 600 and spent 200 on a capital of 1000 (profit 400), 2026 so far earned 300 and spent 50 (profit 250).
 *
 * @return array{accounts: array<array-key, string>, year: string, periods: array<int, string>, admin: string, viewer: string, second: string}
 */
function qaStmTwoYearWorld(): array
{
    $w = qaStmWorld([
        ['1100', 'Cash', 'asset', 'cash', null, true],
        ['3100', 'Capital', 'equity', 'capital', null, true],
        ['3200', 'Retained earnings', 'equity', 'retained_earnings', null, true],
        ['4100', 'Sales', 'revenue', 'sales', null, true],
        ['6100', 'Rent', 'expense', 'operating_expense', null, true],
    ], '2025-01-01');
    $second = FinanceSeed::fiscalYear('2026-01-01');
    $a = $w['accounts'];

    stmPost('2025-01-05', $a['1100'], $a['3100'], '1000.0000');
    stmPost('2025-06-10', $a['1100'], $a['4100'], '600.0000');
    stmPost('2025-07-10', $a['6100'], $a['1100'], '200.0000');
    stmPost('2026-02-10', $a['1100'], $a['4100'], '300.0000');
    stmPost('2026-03-10', $a['6100'], $a['1100'], '50.0000');

    return $w + ['second' => $second['id']];
}

it('splits the carried result at the start of the fiscal year that holds the date, across two years (AC-44)', function () {
    $w = qaStmTwoYearWorld();

    $end2025 = stmSheet(['as_at' => '2025-12-31'], $w['viewer'])->toArray();
    $march = stmSheet(['as_at' => '2026-03-31'], $w['viewer'])->toArray();

    expect([$end2025['fiscal_year_id'], $end2025['current_year_result'], $end2025['prior_years_result'], $end2025['total_equity'], $end2025['total_assets']])->toBe([$w['year'], '400.0000', '0.0000', '1400.0000', '1400.0000'])
        ->and([$march['fiscal_year_id'], $march['current_year_result'], $march['prior_years_result'], $march['total_equity'], $march['total_assets']])->toBe([$w['second'], '250.0000', '400.0000', '1650.0000', '1650.0000'])
        ->and(qaStmFigures($march['equity'], 'balance'))->toBe(['3100' => '1000.0000'])
        ->and([$march['difference'], $march['is_balanced']])->toBe(['0.0000', true]);
});

it('keeps a closed year profit in its own profit and loss and in the balance sheet equity, once, whichever way it is carried (AC-37, AC-44, AC-46)', function () {
    $w = qaStmTwoYearWorld();
    $a = $w['accounts'];

    jrnPost([
        'source_type' => 'year_close',
        'source_id' => strtoupper((string) Str::ulid()),
        'entry_date' => '2025-12-31',
        'description' => 'Close 2025',
        'lines' => [
            ['account_id' => $a['4100'], 'debit' => '600.0000'],
            ['account_id' => $a['6100'], 'credit' => '200.0000'],
            ['account_id' => $a['3200'], 'credit' => '400.0000'],
        ],
    ], $w['admin']);

    $march = stmSheet(['as_at' => '2026-03-31'], $w['viewer'])->toArray();
    $end2025 = stmSheet(['as_at' => '2025-12-31'], $w['viewer'])->toArray();
    $profit2025 = stmProfit(['from' => '2025-01-01', 'to' => '2025-12-31'], $w['viewer'])->toArray();
    $profit2026 = stmProfit(['from' => '2026-01-01', 'to' => '2026-12-31'], $w['viewer'])->toArray();
    $both = stmProfit(['from' => '2025-07-01', 'to' => '2026-06-30'], $w['viewer'])->toArray();

    expect(qaStmFigures($march['equity'], 'balance'))->toBe(['3100' => '1000.0000', '3200' => '400.0000'])
        ->and([$march['current_year_result'], $march['prior_years_result'], $march['total_equity'], $march['difference']])->toBe(['250.0000', '0.0000', '1650.0000', '0.0000'])
        ->and([$end2025['current_year_result'], $end2025['prior_years_result'], $end2025['total_equity']])->toBe(['0.0000', '0.0000', '1400.0000'])
        ->and([$profit2025['total_revenue']['current'], $profit2025['total_operating_expenses']['current'], $profit2025['net_profit']['current']])->toBe(['600.0000', '200.0000', '400.0000'])
        ->and([$profit2026['total_revenue']['current'], $profit2026['net_profit']['current']])->toBe(['300.0000', '250.0000'])
        ->and([$both['total_revenue']['current'], $both['total_operating_expenses']['current'], $both['net_profit']['current'], $both['provisional']])->toBe(['300.0000', '250.0000', '50.0000', true]);
});

it('counts a reversal dated in a later year in that year, leaving the earlier year profit as it was (AC-39, AC-44)', function () {
    $w = qaStmTwoYearWorld();
    $rent2025 = (string) FinanceSeed::connection()->table('journal_entries')->where('entry_date', '2025-07-10')->value('id');

    jrnReverse($rent2025, '2026-01-15', 'Rent was not owed');

    $profit2025 = stmProfit(['from' => '2025-01-01', 'to' => '2025-12-31'], $w['viewer'])->toArray();
    $profit2026 = stmProfit(['from' => '2026-01-01', 'to' => '2026-12-31'], $w['viewer'])->toArray();
    $march = stmSheet(['as_at' => '2026-03-31'], $w['viewer'])->toArray();
    $tb = stmTrialBalance(['from' => '2026-01-01', 'to' => '2026-03-31'], $w['viewer'])->toArray();

    expect(qaStmFigures($profit2025['operating_expenses']))->toBe(['6100' => '200.0000'])
        ->and($profit2025['net_profit'])->toBe(['current' => '400.0000'])
        ->and(qaStmFigures($profit2026['operating_expenses']))->toBe(['6100' => '-150.0000'])
        ->and($profit2026['net_profit'])->toBe(['current' => '450.0000'])
        ->and([$march['current_year_result'], $march['prior_years_result'], $march['total_equity'], $march['total_assets'], $march['is_balanced']])->toBe(['450.0000', '400.0000', '1850.0000', '1850.0000', true])
        ->and(qaStmTbMap($tb)['6100'])->toBe(['200.0000', '0.0000', '50.0000', '200.0000', '50.0000', '0.0000'])
        ->and([$tb['is_balanced'], $tb['difference']])->toBe([true, '0.0000']);
});
