<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Statements;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| QA probes: header roll-ups across sections, contra accounts, nested headers
| and the zero rules, through the four handlers (T-049 QA; AC-12, AC-13,
| AC-14, AC-15, AC-34, AC-36, AC-38, AC-42, AC-45)
|--------------------------------------------------------------------------
|
| One hand-derived March ledger on a three-level chart:
|
|   1100 Cash                 +1000.5000 -100.2500 +50.0000 -300.0000 -200.0000 -40.1000 -25.0000 +25.0000 = 410.1500
|   1210 Receivables          +700.0000
|   1290 Accumulated depreciation (an asset, credit balance)  -60.0000
|   3100 Capital              700.0000 - 60.0000 = 640.0000
|   4100 Sales 1000.5000   4200 Sales returns -100.2500 (debit balance)   4310 Interest 50.0000
|   5100 Purchases (cogs) 300   5210 Wages (payroll) 200   5220 Freight in (cogs) 40.1000   5230 Rates 25 and -25 (net zero)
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
function qaStmDeepWorld(): array
{
    $w = qaStmWorld([
        ['1000', 'Assets', 'asset', null, null, false],
        ['1100', 'Cash', 'asset', 'cash', '1000', true],
        ['1200', 'Current assets', 'asset', null, '1000', false],
        ['1210', 'Receivables', 'asset', null, '1200', true],
        ['1290', 'Accumulated depreciation', 'asset', null, '1200', true],
        ['3000', 'Equity', 'equity', null, null, false],
        ['3100', 'Capital', 'equity', 'capital', '3000', true],
        ['4000', 'Revenue', 'revenue', null, null, false],
        ['4100', 'Sales', 'revenue', 'sales', '4000', true],
        ['4200', 'Sales returns', 'revenue', 'sales', '4000', true],
        ['4300', 'Other income group', 'revenue', null, '4000', false],
        ['4310', 'Interest', 'revenue', 'other_income', '4300', true],
        ['5000', 'Costs', 'expense', null, null, false],
        ['5100', 'Purchases', 'expense', 'cogs', '5000', true],
        ['5200', 'Administration', 'expense', null, '5000', false],
        ['5210', 'Wages', 'expense', 'payroll_expense', '5200', true],
        ['5220', 'Freight in', 'expense', 'cogs', '5200', true],
        ['5230', 'Rates', 'expense', 'operating_expense', '5200', true],
    ]);

    $a = $w['accounts'];

    stmPost('2026-03-01', $a['1100'], $a['4100'], '1000.5000');
    stmPost('2026-03-02', $a['4200'], $a['1100'], '100.2500');
    stmPost('2026-03-03', $a['1100'], $a['4310'], '50.0000');
    stmPost('2026-03-04', $a['5100'], $a['1100'], '300.0000');
    stmPost('2026-03-05', $a['5210'], $a['1100'], '200.0000');
    stmPost('2026-03-06', $a['5220'], $a['1100'], '40.1000');
    stmPost('2026-03-07', $a['5230'], $a['1100'], '25.0000');
    stmPost('2026-03-08', $a['1100'], $a['5230'], '25.0000');
    stmPost('2026-03-09', $a['1210'], $a['3100'], '700.0000');
    stmPost('2026-03-10', $a['3100'], $a['1290'], '60.0000');

    return $w;
}

it('rolls a header up by section: each part of a mixed header counts only in its own section, to any depth (AC-36, D-15)', function () {
    $w = qaStmDeepWorld();

    $march = stmProfit(['from' => '2026-03-01', 'to' => '2026-03-31'], $w['viewer'])->toArray();

    expect(qaStmFigures($march['revenue']))->toBe(['4000' => '950.2500', '4100' => '1000.5000', '4200' => '-100.2500', '4300' => '50.0000', '4310' => '50.0000'])
        ->and(array_column($march['revenue'], 'depth'))->toBe([0, 1, 1, 1, 2])
        ->and(qaStmFigures($march['cost_of_sales']))->toBe(['5000' => '340.1000', '5100' => '300.0000', '5200' => '40.1000', '5220' => '40.1000'])
        ->and(qaStmFigures($march['operating_expenses']))->toBe(['5000' => '200.0000', '5200' => '200.0000', '5210' => '200.0000'])
        ->and([$march['total_revenue'], $march['total_cost_of_sales'], $march['gross_profit'], $march['total_operating_expenses'], $march['net_profit']])
        ->toBe([['current' => '950.2500'], ['current' => '340.1000'], ['current' => '610.1500'], ['current' => '200.0000'], ['current' => '410.1500']]);

    // A section's total is the sum of its top-level rows, never of every row, and a header is the sum of what lies beneath it.
    expect($march['total_cost_of_sales']['current'])->toBe($march['cost_of_sales'][0]['current'])
        ->and($march['total_operating_expenses']['current'])->toBe($march['operating_expenses'][0]['current'])
        ->and($march['total_revenue']['current'])->toBe($march['revenue'][0]['current']);
});

it('shows a contra account negative in its own section, never reclassified, and nets it into its header (AC-12)', function () {
    $w = qaStmDeepWorld();

    $march = stmProfit(['from' => '2026-03-01', 'to' => '2026-03-31'], $w['viewer'])->toArray();
    $sheet = stmSheet(['as_at' => '2026-03-31'], $w['viewer'])->toArray();
    $tb = stmTrialBalance(['as_at' => '2026-03-31'], $w['viewer'])->toArray();

    expect(qaStmFigures($march['revenue'])['4200'])->toBe('-100.2500')
        ->and(qaStmFigures($sheet['assets'], 'balance'))->toBe(['1000' => '1050.1500', '1100' => '410.1500', '1200' => '640.0000', '1210' => '700.0000', '1290' => '-60.0000'])
        ->and(qaStmCodes(qaStmFigures($sheet['assets'], 'balance')))->toBe(['1000', '1100', '1200', '1210', '1290'])
        ->and(array_column($sheet['assets'], 'depth'))->toBe([0, 1, 1, 2, 2])
        ->and(qaStmTbMap($tb)['1290'])->toBe(['0.0000', '60.0000'])
        ->and(qaStmTbMap($tb)['4200'])->toBe(['100.2500', '0.0000']);
});

it('builds the balance sheet of the deep chart: nested headers, a contra asset, and the result carried into equity (AC-42, AC-44)', function () {
    $w = qaStmDeepWorld();

    $sheet = stmSheet(['as_at' => '2026-03-31'], $w['viewer'])->toArray();

    expect($sheet['liabilities'])->toBe([])
        ->and(qaStmFigures($sheet['equity'], 'balance'))->toBe(['3000' => '640.0000', '3100' => '640.0000'])
        ->and([$sheet['current_year_result'], $sheet['prior_years_result']])->toBe(['410.1500', '0.0000'])
        ->and([$sheet['total_assets'], $sheet['total_liabilities'], $sheet['total_equity'], $sheet['total_liabilities_and_equity']])->toBe(['1050.1500', '0.0000', '1050.1500', '1050.1500'])
        ->and([$sheet['difference'], $sheet['is_balanced'], $sheet['fiscal_year_id']])->toBe(['0.0000', true, $w['year']]);
});

it('keeps the flat trial balance of the deep chart in code order with every net on one side (AC-18)', function () {
    $w = qaStmDeepWorld();

    $tb = stmTrialBalance(['as_at' => '2026-03-31'], $w['viewer'])->toArray();

    expect(qaStmTbMap($tb))->toBe([
        '1100' => ['410.1500', '0.0000'],
        '1210' => ['700.0000', '0.0000'],
        '1290' => ['0.0000', '60.0000'],
        '3100' => ['0.0000', '640.0000'],
        '4100' => ['0.0000', '1000.5000'],
        '4200' => ['100.2500', '0.0000'],
        '4310' => ['0.0000', '50.0000'],
        '5100' => ['300.0000', '0.0000'],
        '5210' => ['200.0000', '0.0000'],
        '5220' => ['40.1000', '0.0000'],
    ])
        ->and([$tb['total_debit'], $tb['total_credit'], $tb['difference'], $tb['is_balanced']])->toBe(['1750.5000', '1750.5000', '0.0000', true]);
});

it('hides every header whose descendants are all zero and shows the whole tree at 0.0000 with include_zero (AC-15)', function () {
    $w = qaStmDeepWorld();
    $range = ['from' => '2026-03-07', 'to' => '2026-03-08'];

    $hidden = stmProfit($range, $w['viewer'])->toArray();
    $shown = stmProfit($range + ['include_zero' => true], $w['viewer'])->toArray();

    expect([$hidden['revenue'], $hidden['cost_of_sales'], $hidden['operating_expenses']])->toBe([[], [], []])
        ->and($hidden['net_profit'])->toBe(['current' => '0.0000'])
        ->and(qaStmFigures($shown['revenue']))->toBe(['4000' => '0.0000', '4100' => '0.0000', '4200' => '0.0000', '4300' => '0.0000', '4310' => '0.0000'])
        ->and(qaStmFigures($shown['cost_of_sales']))->toBe(['5000' => '0.0000', '5100' => '0.0000', '5200' => '0.0000', '5220' => '0.0000'])
        ->and(qaStmFigures($shown['operating_expenses']))->toBe(['5000' => '0.0000', '5200' => '0.0000', '5210' => '0.0000', '5230' => '0.0000'])
        ->and($shown['net_profit'])->toBe(['current' => '0.0000']);
});

it('compares in both directions: a row shown for one range only carries 0.0000 in the other and a negative change keeps its sign (AC-38)', function () {
    $w = qaStmDeepWorld();

    $forward = stmProfit(['from' => '2026-03-01', 'to' => '2026-03-31', 'compare_from' => '2026-04-01', 'compare_to' => '2026-04-30'], $w['viewer'])->toArray();
    $reverse = stmProfit(['from' => '2026-04-01', 'to' => '2026-04-30', 'compare_from' => '2026-03-01', 'compare_to' => '2026-03-31'], $w['viewer'])->toArray();

    expect(qaStmFigures($forward['revenue'], 'comparison'))->toBe(['4000' => '0.0000', '4100' => '0.0000', '4200' => '0.0000', '4300' => '0.0000', '4310' => '0.0000'])
        ->and(qaStmFigures($forward['revenue'], 'change'))->toBe(qaStmFigures($forward['revenue'], 'current'))
        ->and(qaStmFigures($reverse['revenue'], 'current'))->toBe(['4000' => '0.0000', '4100' => '0.0000', '4200' => '0.0000', '4300' => '0.0000', '4310' => '0.0000'])
        ->and(qaStmFigures($reverse['revenue'], 'comparison'))->toBe(['4000' => '950.2500', '4100' => '1000.5000', '4200' => '-100.2500', '4300' => '50.0000', '4310' => '50.0000'])
        ->and(qaStmFigures($reverse['revenue'], 'change'))->toBe(['4000' => '-950.2500', '4100' => '-1000.5000', '4200' => '100.2500', '4300' => '-50.0000', '4310' => '-50.0000'])
        ->and($reverse['net_profit'])->toBe(['current' => '0.0000', 'comparison' => '410.1500', 'change' => '-410.1500'])
        ->and($reverse['gross_profit'])->toBe(['current' => '0.0000', 'comparison' => '610.1500', 'change' => '-610.1500'])
        ->and($forward['net_profit'])->toBe(['current' => '410.1500', 'comparison' => '0.0000', 'change' => '410.1500']);
});

it('flags an inactive account that carries lines, admits an inactive one without lines only with include_zero, and never shows a deleted one without lines (AC-14, AC-15, D-32)', function () {
    $w = qaStmDeepWorld();
    $connection = FinanceSeed::connection();

    // 5220 carries a line and is deactivated: every figure must stay.
    $connection->table('accounts')->where('id', $w['accounts']['5220'])->update(['is_active' => false]);
    // 4800 is live and inactive with no line, 4900 is soft-deleted with no line (both under the revenue header).
    FinanceSeed::account('4800', ['name' => 'Dormant income', 'type' => 'revenue', 'subtype' => 'other_income', 'normal_balance' => 'credit', 'parent_id' => $w['accounts']['4000'], 'is_active' => false]);
    FinanceSeed::account('4900', ['name' => 'Gone income', 'type' => 'revenue', 'subtype' => 'other_income', 'normal_balance' => 'credit', 'parent_id' => $w['accounts']['4000'], 'deleted_at' => FinanceSeed::NOW]);

    $plain = stmProfit(['from' => '2026-03-01', 'to' => '2026-03-31'], $w['viewer'])->toArray();
    $zero = stmProfit(['from' => '2026-03-01', 'to' => '2026-03-31', 'include_zero' => true], $w['viewer'])->toArray();

    $fright = array_values(array_filter($plain['cost_of_sales'], static fn (array $row): bool => $row['code'] === '5220'))[0];

    expect($fright['current'])->toBe('40.1000')
        ->and([$fright['is_active'], $fright['deleted']])->toBe([false, false])
        ->and($plain['total_cost_of_sales'])->toBe(['current' => '340.1000'])
        ->and(array_key_exists('4800', qaStmFigures($plain['revenue'])))->toBeFalse()
        ->and(array_key_exists('4800', qaStmFigures($zero['revenue'])))->toBeTrue()
        ->and(qaStmFigures($zero['revenue'])['4800'])->toBe('0.0000')
        ->and(array_key_exists('4900', qaStmFigures($zero['revenue'])))->toBeFalse()
        ->and($zero['total_revenue'])->toBe(['current' => '950.2500']);
});
