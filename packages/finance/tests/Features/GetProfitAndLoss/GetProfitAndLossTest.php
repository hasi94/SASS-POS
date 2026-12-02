<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Features\GetProfitAndLoss;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| GetProfitAndLoss on the sample ledger (T-049 plan step D3; AC-33 to AC-40)
|--------------------------------------------------------------------------
|
| The worked periods of AC-36 and the comparison of AC-38 are compared
| **whole**: the result's `toArray()` against a literal. The year-end closing
| entry (AC-37) is a fixture posted through the posting service.
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/statement-fixture.php';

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
 * Name, type, subtype, parent code, depth and postable flag of the accounts a profit and loss shows.
 *
 * @return array<string, array{0: string, 1: string, 2: ?string, 3: ?string, 4: int, 5: bool}>
 */
function stmPlMeta(): array
{
    return [
        '4000' => ['Revenue', 'revenue', null, null, 0, false],
        '4100' => ['Sales', 'revenue', 'sales', '4000', 1, true],
        '4200' => ['Other income', 'revenue', 'other_income', '4000', 1, true],
        '4300' => ['No subtype income', 'revenue', null, '4000', 1, true],
        '5000' => ['Cost of goods sold', 'expense', 'cogs', null, 0, true],
        '6000' => ['Expenses', 'expense', null, null, 0, false],
        '6100' => ['Rent', 'expense', 'operating_expense', '6000', 1, true],
        '6200' => ['Fuel', 'expense', 'operating_expense', '6000', 1, true],
        '6300' => ['Direct cost', 'expense', 'cogs', '6000', 1, true],
        '6900' => ['No subtype expense', 'expense', null, '6000', 1, true],
    ];
}

/**
 * @param  array<string, mixed>  $s
 * @param  array<string, string>  $figures
 * @return array<string, mixed>
 */
function stmPlRow(array $s, string $code, array $figures, bool $active = true, bool $deleted = false): array
{
    [$name, $type, $subtype, $parent, $depth, $postable] = stmPlMeta()[$code];

    return [
        'account_id' => $s['accounts'][$code],
        'code' => $code,
        'name' => $name,
        'type' => $type,
        'subtype' => $subtype,
        'parent_id' => $parent === null ? null : $s['accounts'][$parent],
        'depth' => $depth,
        'is_postable' => $postable,
        'is_active' => $active,
        'deleted' => $deleted,
        ...$figures,
    ];
}

/**
 * @param  array<string, array<string, string>>  $byCode
 * @param  array<string, mixed>  $s
 * @return list<array<string, mixed>>
 */
function stmPlRows(array $s, array $byCode): array
{
    $rows = [];

    foreach ($byCode as $code => $figures) {
        $rows[] = stmPlRow($s, (string) $code, $figures);
    }

    return $rows;
}

/**
 * @param  list<array<string, mixed>>  $revenue
 * @param  list<array<string, mixed>>  $cost
 * @param  list<array<string, mixed>>  $operating
 * @param  array<string, array<string, string>>  $totals
 * @return array<string, mixed>
 */
function stmPlPage(string $from, string $to, ?string $compareFrom, ?string $compareTo, ?string $branch, bool $includeZero, ?bool $provisional, array $revenue, array $cost, array $operating, array $totals): array
{
    return [
        'from' => $from,
        'to' => $to,
        'compare_from' => $compareFrom,
        'compare_to' => $compareTo,
        'branch_id' => $branch,
        'include_zero' => $includeZero,
        'provisional' => $provisional,
        'revenue' => $revenue,
        'cost_of_sales' => $cost,
        'operating_expenses' => $operating,
        ...$totals,
    ];
}

/**
 * @param  array<string, string>  $current  the five computed lines' current figures
 * @return array<string, array<string, string>>
 */
function stmPlTotals(string $revenue, string $cost, string $gross, string $operating, string $net): array
{
    return [
        'total_revenue' => ['current' => $revenue],
        'total_cost_of_sales' => ['current' => $cost],
        'gross_profit' => ['current' => $gross],
        'total_operating_expenses' => ['current' => $operating],
        'net_profit' => ['current' => $net],
    ];
}

function stmPlCur(string $value): array
{
    return ['current' => $value];
}

it('builds February, January and the two months exactly as AC-36 lists them, compared whole', function () {
    $s = stmSampleLedger();

    expect(stmProfit(['from' => '2026-02-01', 'to' => '2026-02-28'], $s['viewer'])->toArray())->toBe(stmPlPage(
        '2026-02-01', '2026-02-28', null, null, null, false, true,
        stmPlRows($s, ['4000' => stmPlCur('5000.0000'), '4100' => stmPlCur('5000.0000')]),
        [],
        stmPlRows($s, ['6000' => stmPlCur('200.2500'), '6200' => stmPlCur('200.2500')]),
        stmPlTotals('5000.0000', '0.0000', '5000.0000', '200.2500', '4799.7500'),
    ));

    expect(stmProfit(['from' => '2026-01-01', 'to' => '2026-01-31'], $s['viewer'])->toArray())->toBe(stmPlPage(
        '2026-01-01', '2026-01-31', null, null, null, false, false,
        stmPlRows($s, ['4000' => stmPlCur('7000.0000'), '4100' => stmPlCur('7000.0000')]),
        stmPlRows($s, ['5000' => stmPlCur('3000.0000')]),
        stmPlRows($s, ['6000' => stmPlCur('1500.5000'), '6100' => stmPlCur('1500.5000')]),
        stmPlTotals('7000.0000', '3000.0000', '4000.0000', '1500.5000', '2499.5000'),
    ));

    expect(stmProfit(['from' => '2026-01-01', 'to' => '2026-02-28'], $s['viewer'])->toArray())->toBe(stmPlPage(
        '2026-01-01', '2026-02-28', null, null, null, false, true,
        stmPlRows($s, ['4000' => stmPlCur('12000.0000'), '4100' => stmPlCur('12000.0000')]),
        stmPlRows($s, ['5000' => stmPlCur('3000.0000')]),
        stmPlRows($s, ['6000' => stmPlCur('1700.7500'), '6100' => stmPlCur('1500.5000'), '6200' => stmPlCur('200.2500')]),
        stmPlTotals('12000.0000', '3000.0000', '9000.0000', '1700.7500', '7299.2500'),
    ));
});

it('compares February against January per row, header and total, compared whole (AC-38)', function () {
    $s = stmSampleLedger();

    $cmp = static fn (string $current, string $comparison, string $change): array => ['current' => $current, 'comparison' => $comparison, 'change' => $change];

    expect(stmProfit(['from' => '2026-02-01', 'to' => '2026-02-28', 'compare_from' => '2026-01-01', 'compare_to' => '2026-01-31'], $s['viewer'])->toArray())->toBe(stmPlPage(
        '2026-02-01', '2026-02-28', '2026-01-01', '2026-01-31', null, false, true,
        stmPlRows($s, [
            '4000' => $cmp('5000.0000', '7000.0000', '-2000.0000'),
            '4100' => $cmp('5000.0000', '7000.0000', '-2000.0000'),
        ]),
        stmPlRows($s, ['5000' => $cmp('0.0000', '3000.0000', '-3000.0000')]),
        stmPlRows($s, [
            '6000' => $cmp('200.2500', '1500.5000', '-1300.2500'),
            '6100' => $cmp('0.0000', '1500.5000', '-1500.5000'),
            '6200' => $cmp('200.2500', '0.0000', '200.2500'),
        ]),
        [
            'total_revenue' => $cmp('5000.0000', '7000.0000', '-2000.0000'),
            'total_cost_of_sales' => $cmp('0.0000', '3000.0000', '-3000.0000'),
            'gross_profit' => $cmp('5000.0000', '4000.0000', '1000.0000'),
            'total_operating_expenses' => $cmp('200.2500', '1500.5000', '-1300.2500'),
            'net_profit' => $cmp('4799.7500', '2499.5000', '2300.2500'),
        ],
    ));
});

it('allows a comparison that overlaps, precedes or is longer than the main range (D-26)', function () {
    $s = stmSampleLedger();

    $overlap = stmProfit(['from' => '2026-01-01', 'to' => '2026-01-31', 'compare_from' => '2026-01-15', 'compare_to' => '2026-02-28'], $s['viewer'])->toArray();

    expect($overlap['total_revenue'])->toBe(['current' => '7000.0000', 'comparison' => '12000.0000', 'change' => '-5000.0000'])
        ->and($overlap['net_profit']['change'])->toBe('-4799.7500');
});

it('leaves out an account whose gross movement nets to zero, and shows it with include_zero (AC-35, AC-39)', function () {
    $s = stmSampleLedger();

    $feb = stmProfit(['from' => '2026-02-01', 'to' => '2026-02-28'], $s['viewer'])->toArray();
    $all = stmProfit(['from' => '2026-02-01', 'to' => '2026-02-28', 'include_zero' => true], $s['viewer'])->toArray();

    expect(array_map(static fn (array $row): string => $row['code'], $feb['operating_expenses']))->toBe(['6000', '6200'])
        ->and(array_map(static fn (array $row): string => $row['code'], $all['revenue']))->toBe(['4000', '4100'])
        ->and(array_map(static fn (array $row): string => $row['code'], $all['cost_of_sales']))->toBe(['5000'])
        ->and(array_map(static fn (array $row): string => $row['code'], $all['operating_expenses']))->toBe(['6000', '6100', '6200'])
        ->and($all['cost_of_sales'][0]['current'])->toBe('0.0000')
        ->and($all['operating_expenses'][1]['current'])->toBe('0.0000')
        ->and($all['net_profit'])->toBe($feb['net_profit']);
});

it('filters by branch: B1 January and February, B2 February, a loss negative (AC-10, AC-40)', function () {
    $s = stmSampleLedger();
    $b1 = $s['branches']['B1'];
    $b2 = $s['branches']['B2'];

    expect(stmProfit(['from' => '2026-01-01', 'to' => '2026-01-31', 'branch_id' => $b1], $s['viewer'])->toArray())->toBe(stmPlPage(
        '2026-01-01', '2026-01-31', null, null, $b1, false, false,
        [],
        [],
        stmPlRows($s, ['6000' => stmPlCur('1500.5000'), '6100' => stmPlCur('1500.5000')]),
        stmPlTotals('0.0000', '0.0000', '0.0000', '1500.5000', '-1500.5000'),
    ));

    $febB1 = stmProfit(['from' => '2026-02-01', 'to' => '2026-02-28', 'branch_id' => strtolower($b1)], $s['viewer'])->toArray();

    expect($febB1['revenue'])->toBe([])
        ->and($febB1['operating_expenses'])->toBe([])
        ->and($febB1['net_profit'])->toBe(['current' => '0.0000'])
        ->and($febB1['branch_id'])->toBe($b1);

    expect(stmProfit(['from' => '2026-02-01', 'to' => '2026-02-28', 'branch_id' => $b2], $s['viewer'])->toArray())->toBe(stmPlPage(
        '2026-02-01', '2026-02-28', null, null, $b2, false, true,
        [],
        [],
        stmPlRows($s, ['6000' => stmPlCur('200.2500'), '6200' => stmPlCur('200.2500')]),
        stmPlTotals('0.0000', '0.0000', '0.0000', '200.2500', '-200.2500'),
    ));
});

it('shows a header whose children fall in two sections in both, each with its part only (AC-36, D-15)', function () {
    $s = stmSampleLedger();

    $direct = FinanceSeed::account('6300', ['name' => 'Direct cost', 'type' => 'expense', 'subtype' => 'cogs', 'normal_balance' => 'debit', 'parent_id' => $s['accounts']['6000']]);
    $s['accounts']['6300'] = $direct;
    stmPost('2026-02-15', $direct, $s['accounts']['1100'], '50.0000');

    $page = stmProfit(['from' => '2026-02-01', 'to' => '2026-02-28'], $s['viewer'])->toArray();

    expect($page['cost_of_sales'])->toBe(stmPlRows($s, ['6000' => stmPlCur('50.0000'), '6300' => stmPlCur('50.0000')]))
        ->and($page['operating_expenses'])->toBe(stmPlRows($s, ['6000' => stmPlCur('200.2500'), '6200' => stmPlCur('200.2500')]))
        ->and($page['total_cost_of_sales'])->toBe(['current' => '50.0000'])
        ->and($page['total_operating_expenses'])->toBe(['current' => '200.2500'])
        ->and($page['net_profit'])->toBe(['current' => '4749.7500']);
});

it('puts other income and a no-subtype revenue account in revenue, a no-subtype expense in operating expenses, and never an asset (AC-34)', function () {
    $s = stmSampleLedger();
    $cash = $s['accounts']['1100'];

    foreach ([['4200', 'other_income'], ['4300', null]] as [$code, $subtype]) {
        $s['accounts'][$code] = FinanceSeed::account($code, ['name' => stmPlMeta()[$code][0], 'type' => 'revenue', 'subtype' => $subtype, 'normal_balance' => 'credit', 'parent_id' => $s['accounts']['4000']]);
    }

    $s['accounts']['6900'] = FinanceSeed::account('6900', ['name' => 'No subtype expense', 'type' => 'expense', 'subtype' => null, 'normal_balance' => 'debit', 'parent_id' => $s['accounts']['6000']]);

    stmPost('2026-02-16', $cash, $s['accounts']['4200'], '11.0000');
    stmPost('2026-02-17', $cash, $s['accounts']['4300'], '22.0000');
    stmPost('2026-02-18', $s['accounts']['6900'], $cash, '33.0000');

    $page = stmProfit(['from' => '2026-02-01', 'to' => '2026-02-28'], $s['viewer'])->toArray();
    $codes = static fn (array $rows): array => array_map(static fn (array $row): string => $row['code'], $rows);

    expect($codes($page['revenue']))->toBe(['4000', '4100', '4200', '4300'])
        ->and($codes($page['operating_expenses']))->toBe(['6000', '6200', '6900'])
        ->and($page['total_revenue'])->toBe(['current' => '5033.0000'])
        ->and($page['total_operating_expenses'])->toBe(['current' => '233.2500']);

    foreach ([...$page['revenue'], ...$page['cost_of_sales'], ...$page['operating_expenses']] as $row) {
        expect(in_array($row['type'], ['revenue', 'expense'], true))->toBeTrue();
    }
});

it('leaves a year_close entry and the entry that reverses it out of every figure, while the trial balance moves (AC-37, M14)', function () {
    $s = stmSampleLedger();
    $range = ['from' => '2026-01-01', 'to' => '2026-12-31'];

    $reference = stmProfit($range, $s['viewer'])->toArray();
    $trialBefore = stmTrialBalance(['as_at' => '2026-12-31'], $s['viewer'])->toArray();

    $closing = stmYearClose($s, '2026-12-31');

    $afterClose = stmProfit($range, $s['viewer'])->toArray();
    $trialAfter = stmTrialBalance(['as_at' => '2026-12-31'], $s['viewer'])->toArray();

    jrnReverse($closing->id, '2026-12-31', 'Reopen the year');

    $afterReversal = stmProfit($range, $s['viewer'])->toArray();

    expect($reference['net_profit'])->toBe(['current' => '7299.2500'])
        ->and($afterClose)->toBe($reference)
        // M14: dropping the reversal half of the exclusion makes this figure the sum of a closing and its undoing.
        ->and($afterReversal)->toBe($reference)
        ->and($trialAfter['rows'])->not->toBe($trialBefore['rows'])
        ->and(array_map(static fn (array $row): string => $row['code'], $trialAfter['rows']))->toContain('3200');
});

it('counts a period_close entry like any other (AC-37)', function () {
    $s = stmSampleLedger();

    stmPost('2026-02-27', $s['accounts']['6200'], $s['accounts']['1100'], '10.0000', ['source_type' => 'period_close', 'source_id' => strtoupper((string) Str::ulid())]);

    expect(stmProfit(['from' => '2026-02-01', 'to' => '2026-02-28'], $s['viewer'])->toArray()['total_operating_expenses'])->toBe(['current' => '210.2500']);
});

it('keeps every figure when an account with lines is deactivated, and flags a soft-deleted one (AC-14)', function () {
    $s = stmSampleLedger();
    $range = ['from' => '2026-02-01', 'to' => '2026-02-28'];
    $reference = stmProfit($range, $s['viewer'])->toArray();

    FinanceSeed::connection()->table('accounts')->where('id', $s['accounts']['6200'])->update(['is_active' => false]);
    $inactive = stmProfit($range, $s['viewer'])->toArray();

    FinanceSeed::connection()->table('accounts')->where('id', $s['accounts']['6200'])->update(['deleted_at' => FinanceSeed::NOW]);
    $deleted = stmProfit($range, $s['viewer'])->toArray();

    expect($inactive['net_profit'])->toBe($reference['net_profit'])
        ->and($inactive['operating_expenses'][1]['is_active'])->toBeFalse()
        ->and($inactive['operating_expenses'][1]['current'])->toBe('200.2500')
        ->and($deleted['operating_expenses'][1]['deleted'])->toBeTrue()
        ->and($deleted['net_profit'])->toBe($reference['net_profit']);
});

it('refuses the comparison pair when only one half is given, naming the missing one, and judges the ranges (AC-33)', function () {
    $s = stmSampleLedger();
    $base = ['from' => '2026-02-01', 'to' => '2026-02-28'];

    $noTo = stmRefusal(fn () => stmProfit($base + ['compare_from' => '2026-01-01'], $s['viewer']));
    $noFrom = stmRefusal(fn () => stmProfit($base + ['compare_to' => '2026-01-31'], $s['viewer']));
    $reversed = stmRefusal(fn () => stmProfit($base + ['compare_from' => '2026-02-01', 'compare_to' => '2026-01-01'], $s['viewer']));
    $large = stmRefusal(fn () => stmProfit($base + ['compare_from' => '2000-01-01', 'compare_to' => '2020-01-01'], $s['viewer']));
    $nullHalf = stmRefusal(fn () => stmProfit($base + ['compare_from' => null, 'compare_to' => '2026-01-31'], $s['viewer']));

    expect($noTo->reason)->toBe(FinanceRefusal::Validation)->and($noTo->field)->toBe('compare_to')
        ->and($noFrom->reason)->toBe(FinanceRefusal::Validation)->and($noFrom->field)->toBe('compare_from')
        ->and($reversed->reason)->toBe(FinanceRefusal::InvalidRange)->and($reversed->field)->toBe('compare_from')
        ->and($large->reason)->toBe(FinanceRefusal::RangeTooLarge)->and($large->field)->toBe('compare_to')
        ->and($large->context)->toBe(['days' => 7306, 'max' => 3660])
        ->and($nullHalf->reason)->toBe(FinanceRefusal::InvalidDate)->and($nullHalf->field)->toBe('compare_from');
});

it('judges its checks in the AC-7 order, each earlier fault beating the next', function (array $body, FinanceRefusal $reason, string $field) {
    $s = stmSampleLedger();
    $before = stmState();

    $refused = stmRefusal(fn () => stmProfit($body, $s['viewer']));

    expect($refused->reason)->toBe($reason)->and($refused->field)->toBe($field)->and(stmState())->toBe($before);
})->with([
    'an unknown key first' => [['bogus' => 1, 'from' => 'x'], FinanceRefusal::UnknownField, 'bogus'],
    'a missing from' => [['to' => '2026-02-28'], FinanceRefusal::InvalidDate, 'from'],
    'a missing to' => [['from' => '2026-02-01'], FinanceRefusal::InvalidDate, 'to'],
    'a bad from over a bad to' => [['from' => 'x', 'to' => 'y'], FinanceRefusal::InvalidDate, 'from'],
    'a range over a pair fault' => [['from' => '2026-03-01', 'to' => '2026-02-01', 'compare_from' => '2026-01-01'], FinanceRefusal::InvalidRange, 'from'],
    'a pair fault over a bad compare date' => [['from' => '2026-02-01', 'to' => '2026-02-28', 'compare_from' => 'x'], FinanceRefusal::Validation, 'compare_to'],
    'a bad compare_from over a bad compare_to' => [['from' => '2026-02-01', 'to' => '2026-02-28', 'compare_from' => 'x', 'compare_to' => 'y'], FinanceRefusal::InvalidDate, 'compare_from'],
    'a comparison range over a bad branch' => [['from' => '2026-02-01', 'to' => '2026-02-28', 'compare_from' => '2026-02-02', 'compare_to' => '2026-02-01', 'branch_id' => 'x'], FinanceRefusal::InvalidRange, 'compare_from'],
    'a bad branch over a bad include_zero' => [['from' => '2026-02-01', 'to' => '2026-02-28', 'branch_id' => 'x', 'include_zero' => 'x'], FinanceRefusal::InvalidBranch, 'branch_id'],
    'a bad include_zero last' => [['from' => '2026-02-01', 'to' => '2026-02-28', 'include_zero' => 1], FinanceRefusal::Validation, 'include_zero'],
]);

it('checks the key before the body is read: a malformed body is not_permitted, with no Finance statement (AC-6)', function () {
    $s = stmSampleLedger();
    $other = FinanceSeed::actor('stm-pl-none', FinancePermissions::JOURNAL_VIEW, FinancePermissions::ACCOUNTS_VIEW);
    $before = stmState();

    foreach ([$other, null, 'not-a-ulid'] as $actor) {
        $run = stmStatements(fn () => stmProfit(['bogus' => 1, 'from' => 'x'], $actor));

        expect($run['thrown'])->toBeInstanceOf(FinanceRefused::class)
            ->and($run['thrown']->reason)->toBe(FinanceRefusal::NotPermitted)
            ->and($run['finance'])->toBe([])
            ->and($run['begun'])->toBeFalse();
    }

    expect(stmState())->toBe($before);
});

it('reads in three statements with and without a comparison, and the same after the ledger has grown (AC-16)', function () {
    $s = stmSampleLedger();

    $count = static fn (array $body): int => count(stmStatements(fn () => stmProfit($body, $s['viewer']))['finance']);
    $plain = ['from' => '2026-02-01', 'to' => '2026-02-28'];
    $compared = $plain + ['compare_from' => '2026-01-01', 'compare_to' => '2026-01-31'];

    expect($count($plain))->toBe(3)->and($count($compared))->toBe(3);

    for ($i = 1; $i <= 30; $i++) {
        $extra = FinanceSeed::account('7'.str_pad((string) $i, 3, '0', STR_PAD_LEFT), ['name' => 'Extra '.$i, 'type' => 'expense', 'subtype' => 'operating_expense', 'normal_balance' => 'debit']);
        stmPost('2026-02-26', $extra, $s['accounts']['1100'], '1.0000');
        stmPost('2026-02-27', $extra, $s['accounts']['1100'], '2.0000');
    }

    expect($count($plain))->toBe(3)->and($count($compared))->toBe(3)
        ->and(stmProfit($plain, $s['viewer'])->toArray()['total_operating_expenses'])->toBe(['current' => '290.2500']);
});

it('returns the same bytes twice, writes nothing and opens no transaction (AC-5, AC-53)', function () {
    $s = stmSampleLedger();
    $before = stmState();
    $body = ['from' => '2026-01-01', 'to' => '2026-02-28', 'compare_from' => '2025-01-01', 'compare_to' => '2025-12-31', 'include_zero' => true];

    $first = json_encode(stmProfit($body, $s['viewer'])->toArray());
    $run = stmStatements(fn () => stmProfit($body, $s['viewer']));
    $second = json_encode(stmProfit($body, $s['viewer'])->toArray());

    expect($first)->toBe($second)
        ->and($run['thrown'])->toBeNull()
        ->and($run['begun'])->toBeFalse()
        ->and(stmState())->toBe($before);
});

it('keeps the response keys fixed, the computed lines as top-level objects (AC-56, D-35)', function () {
    $s = stmSampleLedger();

    $plain = stmProfit(['from' => '2026-02-01', 'to' => '2026-02-28'], $s['viewer'])->toArray();
    $compared = stmProfit(['from' => '2026-02-01', 'to' => '2026-02-28', 'compare_from' => '2026-01-01', 'compare_to' => '2026-01-31'], $s['viewer'])->toArray();

    expect(array_keys($plain))->toBe([
        'from', 'to', 'compare_from', 'compare_to', 'branch_id', 'include_zero', 'provisional',
        'revenue', 'cost_of_sales', 'operating_expenses',
        'total_revenue', 'total_cost_of_sales', 'gross_profit', 'total_operating_expenses', 'net_profit',
    ])->and(array_keys($plain['revenue'][0]))->toBe([
        'account_id', 'code', 'name', 'type', 'subtype', 'parent_id', 'depth', 'is_postable', 'is_active', 'deleted', 'current',
    ])->and(array_keys($compared['revenue'][0]))->toBe([
        'account_id', 'code', 'name', 'type', 'subtype', 'parent_id', 'depth', 'is_postable', 'is_active', 'deleted', 'current', 'comparison', 'change',
    ])->and(array_keys($plain['net_profit']))->toBe(['current'])
        ->and(array_keys($compared['net_profit']))->toBe(['current', 'comparison', 'change']);
});
