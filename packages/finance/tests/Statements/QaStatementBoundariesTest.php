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
| QA probes: date and period boundaries, empty ledgers, zero nets and wide
| amounts (T-049 QA; AC-2, AC-3, AC-4, AC-9, AC-14, AC-15, AC-30, AC-44)
|--------------------------------------------------------------------------
|
| Every expected figure is derived by hand from the spec's sample ledger or
| from the small ledgers built here, never read back from the code under test.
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

// ---- an empty ledger -----------------------------------------------------

it('answers all four reports on a chart and a calendar with no entry: empty lists, zero totals, a balanced equation', function () {
    $w = qaStmWorld(qaStmSmallChart());
    $before = stmState();

    $tb = stmTrialBalance(['as_at' => '2026-06-30'], $w['viewer'])->toArray();
    $period = stmTrialBalance(['from' => '2026-03-01', 'to' => '2026-03-31'], $w['viewer'])->toArray();
    $zeros = stmTrialBalance(['as_at' => '2026-06-30', 'include_zero' => true], $w['viewer'])->toArray();
    $ledger = stmLedger(['account_id' => $w['accounts']['1100'], 'from' => '2026-03-01', 'to' => '2026-03-31'], $w['viewer'])->toArray();
    $profit = stmProfit(['from' => '2026-03-01', 'to' => '2026-03-31'], $w['viewer'])->toArray();
    $sheet = stmSheet(['as_at' => '2026-06-30'], $w['viewer'])->toArray();

    expect($tb['rows'])->toBe([])
        ->and([$tb['total_debit'], $tb['total_credit'], $tb['difference'], $tb['is_balanced'], $tb['provisional'], $tb['paged']])->toBe(['0.0000', '0.0000', '0.0000', true, true, false])
        ->and($period['rows'])->toBe([])
        ->and([$period['total_opening_debit'], $period['total_movement_credit'], $period['total_closing_debit'], $period['difference'], $period['is_balanced']])->toBe(['0.0000', '0.0000', '0.0000', '0.0000', true])
        ->and(qaStmCodes(qaStmTbMap($zeros)))->toBe(['1100', '3100', '4100', '6100'])
        ->and(array_unique(array_merge(...array_values(qaStmTbMap($zeros)))))->toBe(['0.0000'])
        ->and($ledger['rows'])->toBe([])
        ->and([$ledger['opening_balance'], $ledger['total_debit'], $ledger['total_credit'], $ledger['closing_balance']])->toBe(['0.0000', '0.0000', '0.0000', '0.0000'])
        ->and([$ledger['next_after_entry_date'], $ledger['next_after_number'], $ledger['next_after_line_no']])->toBe([null, null, null])
        ->and([$profit['revenue'], $profit['cost_of_sales'], $profit['operating_expenses']])->toBe([[], [], []])
        ->and($profit['net_profit'])->toBe(['current' => '0.0000'])
        ->and($profit['gross_profit'])->toBe(['current' => '0.0000'])
        ->and([$sheet['assets'], $sheet['liabilities'], $sheet['equity']])->toBe([[], [], []])
        ->and([$sheet['current_year_result'], $sheet['prior_years_result'], $sheet['total_assets'], $sheet['total_equity'], $sheet['difference'], $sheet['is_balanced']])->toBe(['0.0000', '0.0000', '0.0000', '0.0000', '0.0000', true])
        ->and($sheet['fiscal_year_id'])->toBe($w['year'])
        ->and(stmState())->toBe($before);
});

it('answers all four reports with no chart and no calendar at all: nothing to list, provisional and the year null, never an error', function () {
    $viewer = FinanceSeed::actor('qa-bare-viewer', FinancePermissions::REPORTS_VIEW);

    $tb = stmTrialBalance(['as_at' => '2026-06-30'], $viewer)->toArray();
    $profit = stmProfit(['from' => '2026-03-01', 'to' => '2026-03-31'], $viewer)->toArray();
    $sheet = stmSheet(['as_at' => '2026-06-30'], $viewer)->toArray();

    expect($tb['rows'])->toBe([])
        ->and([$tb['provisional'], $tb['is_balanced']])->toBe([null, true])
        ->and($profit['provisional'])->toBeNull()
        ->and($profit['net_profit'])->toBe(['current' => '0.0000'])
        ->and([$sheet['fiscal_year_id'], $sheet['current_year_result'], $sheet['prior_years_result'], $sheet['provisional'], $sheet['is_balanced']])->toBe([null, null, '0.0000', null, true]);

    $missing = stmRefusal(fn () => stmLedger(['account_id' => strtoupper((string) Str::ulid()), 'from' => '2026-03-01', 'to' => '2026-03-31'], $viewer));

    expect($missing->reason)->toBe(FinanceRefusal::AccountNotFound)
        ->and($missing->field)->toBe('account_id');
});

// ---- as-at boundaries: an entry's own date is inside --------------------------

it('counts an entry on the very day asked for and none after it, as at each boundary of the first weeks', function (string $asAt, array $expected, string $total, ?bool $provisional) {
    $s = stmSampleLedger();

    $report = stmTrialBalance(['as_at' => $asAt], $s['viewer'])->toArray();

    expect(qaStmTbMap($report))->toBe($expected)
        ->and([$report['total_debit'], $report['total_credit'], $report['difference'], $report['is_balanced'], $report['provisional']])->toBe([$total, $total, '0.0000', true, $provisional]);
})->with([
    'the day before the first entry' => ['2026-01-01', [], '0.0000', false],
    'the first entry\'s own date' => ['2026-01-02', ['1100' => ['10000.0000', '0.0000'], '3100' => ['0.0000', '10000.0000']], '10000.0000', false],
    'the day before JE-000003 and JE-000004' => ['2026-01-14', ['1100' => ['10000.0000', '0.0000'], '1200' => ['4000.0000', '0.0000'], '2100' => ['0.0000', '4000.0000'], '3100' => ['0.0000', '10000.0000']], '14000.0000', false],
    'the date of JE-000003 and JE-000004 (both counted)' => ['2026-01-15', ['1100' => ['17000.0000', '0.0000'], '1200' => ['1000.0000', '0.0000'], '2100' => ['0.0000', '4000.0000'], '3100' => ['0.0000', '10000.0000'], '4100' => ['0.0000', '7000.0000'], '5000' => ['3000.0000', '0.0000']], '21000.0000', false],
    'the day before JE-000005' => ['2026-01-19', ['1100' => ['17000.0000', '0.0000'], '1200' => ['1000.0000', '0.0000'], '2100' => ['0.0000', '4000.0000'], '3100' => ['0.0000', '10000.0000'], '4100' => ['0.0000', '7000.0000'], '5000' => ['3000.0000', '0.0000']], '21000.0000', false],
    'the date of JE-000005, an entry that is later reversed' => ['2026-01-20', ['1100' => ['15499.5000', '0.0000'], '1200' => ['1000.0000', '0.0000'], '2100' => ['0.0000', '4000.0000'], '3100' => ['0.0000', '10000.0000'], '4100' => ['0.0000', '7000.0000'], '5000' => ['3000.0000', '0.0000'], '6100' => ['1500.5000', '0.0000']], '21000.0000', false],
]);

it('reads the sample ledger at the two ends of the allowed date range: nothing before the first entry, everything at the last day', function () {
    $s = stmSampleLedger();

    $first = stmTrialBalance(['as_at' => '2000-01-01'], $s['viewer'])->toArray();
    $last = stmTrialBalance(['as_at' => '2099-12-31'], $s['viewer'])->toArray();

    expect($first['rows'])->toBe([])
        ->and($first['provisional'])->toBeNull()
        ->and(qaStmCodes(qaStmTbMap($last)))->toBe(['1100', '1200', '3100', '4100', '5000', '6100', '6200'])
        ->and([$last['total_debit'], $last['total_credit'], $last['is_balanced'], $last['provisional']])->toBe(['22000.0000', '22000.0000', true, null]);

    foreach (['1999-12-31', '2100-01-01'] as $bad) {
        $refused = stmRefusal(fn () => stmTrialBalance(['as_at' => $bad], $s['viewer']));

        expect($refused->reason)->toBe(FinanceRefusal::InvalidDate)
            ->and($refused->field)->toBe('as_at');
    }
});

// ---- period trial balance: single days and a quiet day --------------------------

it('reads a one-day period: only that day\'s lines are movement, everything before it is opening (AC-20)', function () {
    $s = stmSampleLedger();

    $day = stmTrialBalance(['from' => '2026-02-05', 'to' => '2026-02-05'], $s['viewer'])->toArray();
    $map = qaStmTbMap($day);

    expect($map['1100'])->toBe(['15499.5000', '0.0000', '0.0000', '200.2500', '15299.2500', '0.0000'])
        ->and($map['6200'])->toBe(['0.0000', '0.0000', '200.2500', '0.0000', '200.2500', '0.0000'])
        ->and(qaStmCodes($map))->toBe(['1100', '1200', '2100', '3100', '4100', '5000', '6100', '6200'])
        ->and([$day['total_opening_debit'], $day['total_opening_credit'], $day['total_movement_debit'], $day['total_movement_credit'], $day['total_closing_debit'], $day['total_closing_credit']])
        ->toBe(['21000.0000', '21000.0000', '200.2500', '200.2500', '21000.0000', '21000.0000'])
        ->and([$day['difference'], $day['is_balanced'], $day['provisional']])->toBe(['0.0000', true, true]);
});

it('reads a one-day period with no entry on it: every balance carried as opening, no movement, closing equal to opening', function () {
    $s = stmSampleLedger();

    $quiet = stmTrialBalance(['from' => '2026-02-01', 'to' => '2026-02-01'], $s['viewer'])->toArray();

    foreach (qaStmTbMap($quiet) as $code => $figures) {
        expect([$figures[2], $figures[3]])->toBe(['0.0000', '0.0000'], $code.' has no movement')
            ->and([$figures[0], $figures[1]])->toBe([$figures[4], $figures[5]], $code.' closes as it opened');
    }

    expect(qaStmCodes(qaStmTbMap($quiet)))->toBe(['1100', '1200', '2100', '3100', '4100', '5000', '6100'])
        ->and([$quiet['total_movement_debit'], $quiet['total_movement_credit']])->toBe(['0.0000', '0.0000']);
});

// ---- profit and loss: ranges at the edge of a period and of the calendar ---------

it('reads a one-day profit and loss on the day of two entries and on a day that is later reversed (AC-2, AC-39)', function () {
    $s = stmSampleLedger();

    $fifteenth = stmProfit(['from' => '2026-01-15', 'to' => '2026-01-15'], $s['viewer'])->toArray();
    $twentieth = stmProfit(['from' => '2026-01-20', 'to' => '2026-01-20'], $s['viewer'])->toArray();

    expect(qaStmFigures($fifteenth['revenue']))->toBe(['4000' => '7000.0000', '4100' => '7000.0000'])
        ->and(qaStmFigures($fifteenth['cost_of_sales']))->toBe(['5000' => '3000.0000'])
        ->and($fifteenth['operating_expenses'])->toBe([])
        ->and([$fifteenth['gross_profit']['current'], $fifteenth['net_profit']['current'], $fifteenth['provisional']])->toBe(['4000.0000', '4000.0000', false])
        ->and(qaStmFigures($twentieth['operating_expenses']))->toBe(['6000' => '1500.5000', '6100' => '1500.5000'])
        ->and([$twentieth['total_revenue']['current'], $twentieth['net_profit']['current']])->toBe(['0.0000', '-1500.5000']);
});

it('reads the days around a month end: a range between two months that holds no entry is all zero and touches both periods', function () {
    $s = stmSampleLedger();

    $quiet = stmProfit(['from' => '2026-01-31', 'to' => '2026-02-01'], $s['viewer'])->toArray();

    expect([$quiet['revenue'], $quiet['cost_of_sales'], $quiet['operating_expenses']])->toBe([[], [], []])
        ->and($quiet['net_profit'])->toBe(['current' => '0.0000'])
        ->and($quiet['provisional'])->toBeTrue();
});

it('sets provisional from the periods a range touches, even when part of the range lies outside the calendar (AC-3)', function (string $from, string $to, ?bool $provisional) {
    $s = stmSampleLedger();

    expect(stmProfit(['from' => $from, 'to' => $to], $s['viewer'])->toArray()['provisional'])->toBe($provisional);
})->with([
    'before the year into a closed January' => ['2025-12-15', '2026-01-15', false],
    'December into the year after, which has no calendar' => ['2026-12-20', '2027-01-10', true],
    'wholly in a year with no calendar' => ['2027-01-01', '2027-01-31', null],
    'wholly before the calendar' => ['2025-01-01', '2025-12-31', null],
]);

it('counts the profit of the days before a range that starts mid-year only when the range reaches them', function () {
    $s = stmSampleLedger();

    $partial = stmProfit(['from' => '2025-12-15', 'to' => '2026-01-15'], $s['viewer'])->toArray();

    expect([$partial['total_revenue']['current'], $partial['total_cost_of_sales']['current'], $partial['total_operating_expenses']['current'], $partial['net_profit']['current']])
        ->toBe(['7000.0000', '3000.0000', '0.0000', '4000.0000']);
});

// ---- balance sheet: the first and last day of the fiscal year, and outside it ----

it('splits the result at the fiscal year\'s own first and last day, and has no year the day before or after it (AC-44)', function () {
    $s = stmSampleLedger();

    $before = stmSheet(['as_at' => '2025-12-31'], $s['viewer'])->toArray();
    $first = stmSheet(['as_at' => '2026-01-01'], $s['viewer'])->toArray();
    $second = stmSheet(['as_at' => '2026-01-02'], $s['viewer'])->toArray();
    $last = stmSheet(['as_at' => '2026-12-31'], $s['viewer'])->toArray();
    $after = stmSheet(['as_at' => '2027-01-01'], $s['viewer'])->toArray();

    expect([$before['fiscal_year_id'], $before['current_year_result'], $before['prior_years_result'], $before['provisional'], $before['assets']])->toBe([null, null, '0.0000', null, []])
        ->and([$first['fiscal_year_id'], $first['current_year_result'], $first['prior_years_result'], $first['total_assets'], $first['provisional']])->toBe([$s['year'], '0.0000', '0.0000', '0.0000', false])
        ->and(qaStmFigures($second['assets'], 'balance'))->toBe(['1000' => '10000.0000', '1100' => '10000.0000'])
        ->and(qaStmFigures($second['equity'], 'balance'))->toBe(['3000' => '10000.0000', '3100' => '10000.0000'])
        ->and([$second['total_assets'], $second['total_equity'], $second['is_balanced']])->toBe(['10000.0000', '10000.0000', true])
        ->and([$last['fiscal_year_id'], $last['current_year_result'], $last['prior_years_result'], $last['total_equity'], $last['provisional']])->toBe([$s['year'], '7299.2500', '0.0000', '17299.2500', true])
        ->and([$after['fiscal_year_id'], $after['current_year_result'], $after['prior_years_result'], $after['total_equity'], $after['provisional'], $after['is_balanced']])->toBe([null, null, '7299.2500', '17299.2500', null, true]);
});

it('keeps the equation and the total equity as the reading moves day by day across the start of the fiscal year (AC-48, AC-49, AC-50)', function () {
    $s = stmSampleLedger();
    $previous = null;
    $day = new \DateTimeImmutable('2025-12-29');
    $checked = 0;

    while ($day <= new \DateTimeImmutable('2026-03-06')) {
        $date = $day->format('Y-m-d');
        $tb = stmTrialBalance(['as_at' => $date], $s['viewer'])->toArray();
        $sheet = stmSheet(['as_at' => $date], $s['viewer'])->toArray();

        expect($tb['is_balanced'])->toBeTrue($date.' trial balance')
            ->and($tb['difference'])->toBe('0.0000')
            ->and($sheet['is_balanced'])->toBeTrue($date.' balance sheet')
            ->and($sheet['difference'])->toBe('0.0000');

        if ($previous !== null) {
            // The change in equity over one day is that day's profit plus the day's own equity movement.
            $profit = stmProfit(['from' => $date, 'to' => $date], $s['viewer'])->toArray();
            $movement = stmTrialBalance(['from' => $date, 'to' => $date], $s['viewer'])->toArray();
            $equityMovement = '0';

            foreach ($movement['rows'] as $row) {
                if ($row['type'] === 'equity') {
                    $equityMovement = bcadd(bcsub((string) $row['movement_credit'], (string) $row['movement_debit'], 4), $equityMovement, 4);
                }
            }

            $change = bcsub((string) $sheet['total_equity'], $previous, 4);
            $expected = bcadd((string) $profit['net_profit']['current'], $equityMovement, 4);

            expect($change)->toBe($expected, $date.' change in equity');
            $checked++;
        }

        $previous = (string) $sheet['total_equity'];
        $day = $day->modify('+1 day');
    }

    expect($checked)->toBe(67);
});

// ---- a handler-level range bound, three slices -----------------------------------

it('accepts a range of exactly 3660 days and refuses one of 3661, naming the end, in every slice that takes a range', function () {
    $s = stmSampleLedger();
    $cash = $s['accounts']['1100'];

    expect(stmTrialBalance(['from' => '2026-01-01', 'to' => '2036-01-08'], $s['viewer'])->toArray()['to'])->toBe('2036-01-08')
        ->and(stmProfit(['from' => '2026-01-01', 'to' => '2036-01-08'], $s['viewer'])->toArray()['to'])->toBe('2036-01-08')
        ->and(stmLedger(['account_id' => $cash, 'from' => '2026-01-01', 'to' => '2036-01-08'], $s['viewer'])->toArray()['to'])->toBe('2036-01-08')
        ->and(stmProfit(['from' => '2026-01-01', 'to' => '2026-01-31', 'compare_from' => '2026-01-01', 'compare_to' => '2036-01-08'], $s['viewer'])->toArray()['compare_to'])->toBe('2036-01-08');

    $calls = [
        'trial balance' => [fn () => stmTrialBalance(['from' => '2026-01-01', 'to' => '2036-01-09'], $s['viewer']), 'to'],
        'profit and loss' => [fn () => stmProfit(['from' => '2026-01-01', 'to' => '2036-01-09'], $s['viewer']), 'to'],
        'general ledger' => [fn () => stmLedger(['account_id' => $cash, 'from' => '2026-01-01', 'to' => '2036-01-09'], $s['viewer']), 'to'],
        'comparison range' => [fn () => stmProfit(['from' => '2026-01-01', 'to' => '2026-01-31', 'compare_from' => '2026-01-01', 'compare_to' => '2036-01-09'], $s['viewer']), 'compare_to'],
    ];

    foreach ($calls as $name => [$call, $field]) {
        $refused = stmRefusal($call);

        expect($refused->reason)->toBe(FinanceRefusal::RangeTooLarge, $name)
            ->and($refused->field)->toBe($field)
            ->and($refused->context)->toBe(['days' => 3661, 'max' => 3660]);
    }
});

// ---- accounts whose net is zero ---------------------------------------------------

it('lists an account that nets to zero in the general ledger, the period trial balance and the balance sheet with include_zero, and nowhere else', function () {
    $s = stmSampleLedger();
    $payable = $s['accounts']['2100'];

    $ledger = stmLedger(['account_id' => $payable, 'from' => '2026-01-01', 'to' => '2026-02-28'], $s['viewer'])->toArray();
    $period = stmTrialBalance(['from' => '2026-01-01', 'to' => '2026-02-28'], $s['viewer'])->toArray();
    $sheet = stmSheet(['as_at' => '2026-02-28'], $s['viewer'])->toArray();
    $sheetZero = stmSheet(['as_at' => '2026-02-28', 'include_zero' => true], $s['viewer'])->toArray();
    $asAt = stmTrialBalance(['as_at' => '2026-02-28'], $s['viewer'])->toArray();

    expect(array_map(static fn (array $row): array => [$row['entry_number'], $row['debit'], $row['credit'], $row['running_balance']], $ledger['rows']))
        ->toBe([['JE-000002', '0.0000', '4000.0000', '4000.0000'], ['JE-000009', '4000.0000', '0.0000', '0.0000']])
        ->and([$ledger['total_debit'], $ledger['total_credit'], $ledger['closing_balance']])->toBe(['4000.0000', '4000.0000', '0.0000'])
        ->and(qaStmTbMap($period)['2100'])->toBe(['0.0000', '0.0000', '4000.0000', '4000.0000', '0.0000', '0.0000'])
        ->and(array_key_exists('2100', qaStmTbMap($asAt)))->toBeFalse()
        ->and(qaStmFigures($sheet['liabilities'], 'balance'))->toBe([])
        ->and(qaStmFigures($sheetZero['liabilities'], 'balance'))->toBe(['2000' => '0.0000', '2100' => '0.0000'])
        ->and(qaStmFigures($sheetZero['equity'], 'balance'))->toBe(['3000' => '10000.0000', '3100' => '10000.0000', '3200' => '0.0000'])
        ->and($sheetZero['total_liabilities'])->toBe('0.0000');
});

// ---- wide amounts on the stand-in -------------------------------------------------

it('sums three lines of 99999999999999.0000 to a total wider than one line can hold, in full, with no exponent (AC-4)', function () {
    $w = qaStmWorld(qaStmSmallChart());

    foreach (['2026-03-01', '2026-03-02', '2026-03-03'] as $date) {
        stmPost($date, $w['accounts']['1100'], $w['accounts']['3100'], '99999999999999.0000');
    }

    $tb = stmTrialBalance(['as_at' => '2026-03-31'], $w['viewer'])->toArray();
    $ledger = stmLedger(['account_id' => $w['accounts']['1100'], 'from' => '2026-03-01', 'to' => '2026-03-31'], $w['viewer'])->toArray();
    $sheet = stmSheet(['as_at' => '2026-03-31'], $w['viewer'])->toArray();
    $period = stmTrialBalance(['from' => '2026-03-02', 'to' => '2026-03-31'], $w['viewer'])->toArray();

    expect(qaStmTbMap($tb))->toBe(['1100' => ['299999999999997.0000', '0.0000'], '3100' => ['0.0000', '299999999999997.0000']])
        ->and([$tb['total_debit'], $tb['difference'], $tb['is_balanced']])->toBe(['299999999999997.0000', '0.0000', true])
        ->and(array_map(static fn (array $row): string => $row['running_balance'], $ledger['rows']))->toBe(['99999999999999.0000', '199999999999998.0000', '299999999999997.0000'])
        ->and([$ledger['total_debit'], $ledger['closing_balance']])->toBe(['299999999999997.0000', '299999999999997.0000'])
        ->and([$sheet['total_assets'], $sheet['total_equity'], $sheet['difference'], $sheet['is_balanced']])->toBe(['299999999999997.0000', '299999999999997.0000', '0.0000', true])
        ->and(qaStmTbMap($period)['1100'])->toBe(['99999999999999.0000', '0.0000', '199999999999998.0000', '0.0000', '299999999999997.0000', '0.0000'])
        ->and(json_encode([$tb, $ledger, $sheet]))->not->toContain('E+');
});

it('returns a well-formed four-place string for an amount at the stored decimal\'s limit; exact digits are an engine clause (E-4)', function () {
    $w = qaStmWorld(qaStmSmallChart());

    stmPost('2026-03-01', $w['accounts']['1100'], $w['accounts']['3100'], '99999999999999.9999');

    $tb = stmTrialBalance(['as_at' => '2026-03-31'], $w['viewer'])->toArray();

    // The stand-in stores a DECIMAL as a binary number, so these 18 significant digits are NOT asserted exact: only that the
    // answer is a four-place decimal string, never an exponent, never a refusal, and that both sides agree.
    expect($tb['total_debit'])->toMatch('/\A\d{14,15}\.\d{4}\z/')
        ->and($tb['total_debit'])->toBe($tb['total_credit'])
        ->and($tb['difference'])->toBe('0.0000')
        ->and($tb['is_balanced'])->toBeTrue();
});

// ---- provisional is read from every period the window touches, in every report --------------------

/**
 * A calendar in which P01 is open, P02 and P03 are closed and P04 is open, so the periods a window touches decide the flag.
 *
 * @return array{accounts: array<array-key, string>, year: string, periods: array<int, string>, admin: string, viewer: string}
 */
function qaStmMixedCalendarWorld(): array
{
    return qaStmWorld(qaStmSmallChart(), '2026-01-01', [2 => 'closed', 3 => 'closed']);
}

it('sets a period trial balance\'s provisional from every period between from and to, not only the one that holds to (AC-3)', function (string $from, string $to, ?bool $provisional) {
    $w = qaStmMixedCalendarWorld();

    expect(stmTrialBalance(['from' => $from, 'to' => $to], $w['viewer'])->toArray()['provisional'])->toBe($provisional);
})->with([
    'an open period into a closed one' => ['2026-01-10', '2026-02-10', true],
    'two closed periods' => ['2026-02-10', '2026-03-20', false],
    'a closed period into an open one' => ['2026-03-10', '2026-04-10', true],
    'one closed day' => ['2026-02-10', '2026-02-10', false],
    'an open December into a year with no calendar' => ['2026-12-20', '2027-01-10', true],
    'a range that starts before the calendar and ends in a closed period' => ['2025-12-01', '2026-02-10', true],
]);

it('sets a general ledger\'s provisional from every period between from and to (AC-3)', function (string $from, string $to, ?bool $provisional) {
    $w = qaStmMixedCalendarWorld();

    expect(stmLedger(['account_id' => $w['accounts']['1100'], 'from' => $from, 'to' => $to], $w['viewer'])->toArray()['provisional'])->toBe($provisional);
})->with([
    'a closed period into an open one' => ['2026-02-10', '2026-04-10', true],
    'an open period into a closed one' => ['2026-01-10', '2026-02-10', true],
    'two closed periods' => ['2026-02-10', '2026-03-20', false],
    'wholly outside the calendar' => ['2027-02-10', '2027-03-20', null],
]);

it('sets a profit and loss provisional from the comparison range as well as the main one, and a balance sheet from the period of its date (AC-3)', function () {
    $w = qaStmMixedCalendarWorld();
    $closed = ['from' => '2026-02-10', 'to' => '2026-03-20'];

    expect(stmProfit($closed, $w['viewer'])->toArray()['provisional'])->toBeFalse()
        ->and(stmProfit($closed + ['compare_from' => '2026-04-01', 'compare_to' => '2026-04-10'], $w['viewer'])->toArray()['provisional'])->toBeTrue()
        ->and(stmProfit(['from' => '2026-04-01', 'to' => '2026-04-10', 'compare_from' => '2026-02-10', 'compare_to' => '2026-03-20'], $w['viewer'])->toArray()['provisional'])->toBeTrue()
        ->and(stmProfit($closed + ['compare_from' => '2026-02-01', 'compare_to' => '2026-02-05'], $w['viewer'])->toArray()['provisional'])->toBeFalse()
        ->and(stmProfit($closed + ['compare_from' => '2025-01-01', 'compare_to' => '2025-01-31'], $w['viewer'])->toArray()['provisional'])->toBeFalse()
        ->and(stmSheet(['as_at' => '2026-02-15'], $w['viewer'])->toArray()['provisional'])->toBeFalse()
        ->and(stmSheet(['as_at' => '2026-04-15'], $w['viewer'])->toArray()['provisional'])->toBeTrue()
        ->and(stmSheet(['as_at' => '2025-12-31'], $w['viewer'])->toArray()['provisional'])->toBeNull()
        ->and(stmTrialBalance(['as_at' => '2026-02-15'], $w['viewer'])->toArray()['provisional'])->toBeFalse()
        ->and(stmTrialBalance(['as_at' => '2026-04-15'], $w['viewer'])->toArray()['provisional'])->toBeTrue();
});

// ---- the general ledger's range: a line on the first day, a line on the last day --------------------

it('reads the general ledger range inclusive at both ends: a line on from and a line on to are in, the day before and the day after are not (AC-2, AC-26, AC-28)', function () {
    $w = qaStmWorld(qaStmSmallChart());
    $a = $w['accounts'];

    stmPost('2026-02-28', $a['1100'], $a['3100'], '7.0000');
    stmPost('2026-03-01', $a['1100'], $a['3100'], '11.0000');
    stmPost('2026-03-15', $a['3100'], $a['1100'], '3.0000');
    stmPost('2026-03-31', $a['1100'], $a['3100'], '13.0000');
    stmPost('2026-04-01', $a['1100'], $a['3100'], '17.0000');

    $month = stmLedger(['account_id' => $a['1100'], 'from' => '2026-03-01', 'to' => '2026-03-31'], $w['viewer'])->toArray();
    $first = stmLedger(['account_id' => $a['1100'], 'from' => '2026-03-01', 'to' => '2026-03-01'], $w['viewer'])->toArray();
    $last = stmLedger(['account_id' => $a['1100'], 'from' => '2026-03-31', 'to' => '2026-03-31'], $w['viewer'])->toArray();
    $tb = qaStmTbMap(stmTrialBalance(['from' => '2026-03-01', 'to' => '2026-03-31'], $w['viewer'])->toArray());

    expect(qaStmPageRows($month))->toBe([['JE-000002', 1, '18.0000'], ['JE-000003', 2, '15.0000'], ['JE-000004', 1, '28.0000']])
        ->and([$month['opening_balance'], $month['total_debit'], $month['total_credit'], $month['closing_balance']])->toBe(['7.0000', '24.0000', '3.0000', '28.0000'])
        ->and(qaStmPageRows($first))->toBe([['JE-000002', 1, '18.0000']])
        ->and([$first['opening_balance'], $first['total_debit'], $first['total_credit'], $first['closing_balance']])->toBe(['7.0000', '11.0000', '0.0000', '18.0000'])
        ->and(qaStmPageRows($last))->toBe([['JE-000004', 1, '28.0000']])
        ->and([$last['opening_balance'], $last['total_debit'], $last['closing_balance']])->toBe(['15.0000', '13.0000', '28.0000'])
        ->and($tb['1100'])->toBe(['7.0000', '0.0000', '24.0000', '3.0000', '28.0000', '0.0000']);
});
