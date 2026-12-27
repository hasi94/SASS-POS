<?php

namespace Flexipos\Finance\Tests\Statements;

use Brick\Math\BigDecimal;
use Flexipos\Contracts\Finance\AccountType;
use Flexipos\Finance\Statements\BalanceSheetAssembler;
use Flexipos\Finance\Statements\ChartAccount;
use Flexipos\Finance\Statements\ChartTree;
use Flexipos\Finance\Statements\Figures;
use Flexipos\Finance\Statements\LedgerAccount;
use Flexipos\Finance\Statements\LedgerAssembler;
use Flexipos\Finance\Statements\NaturalSign;
use Flexipos\Finance\Statements\ProfitAndLossAssembler;
use Flexipos\Finance\Statements\Provisional;
use Flexipos\Finance\Statements\StatementRow;
use Flexipos\Finance\Statements\TrialBalanceAssembler;
use Flexipos\Finance\Statements\TrialBalanceRow;
use LogicException;
use RuntimeException;

/*
|--------------------------------------------------------------------------
| The statements' pure assembly (T-049 plan step B2)
|--------------------------------------------------------------------------
|
| AC-3, AC-4 (PHP half), AC-11 to AC-15, AC-18 to AC-21, AC-26 to AC-29,
| AC-34 to AC-36, AC-38, AC-42 to AC-45. No database and no container: the
| chart and the journal's sums are hand-built arrays of strings, exactly what
| the reads hand over, and the figures are the spec's hand-checked ones for the
| sample ledger.
*/

// ---- the fixture: the sample chart and its sums ----------------------------

function stmAsmId(string $code): string
{
    return 'ID'.$code;
}

function stmAsmAccount(
    string $code,
    string $name,
    string $type,
    ?string $subtype,
    ?string $parent,
    bool $postable,
    int $depth,
    bool $active = true,
    bool $deleted = false,
): ChartAccount {
    return new ChartAccount(
        stmAsmId($code),
        $parent === null ? null : stmAsmId($parent),
        $code,
        $name,
        AccountType::from($type),
        $subtype,
        $depth,
        $postable,
        $active,
        $deleted,
    );
}

/**
 * @return list<ChartAccount>
 */
function stmAsmChart(): array
{
    return [
        stmAsmAccount('1000', 'Assets', 'asset', null, null, false, 0),
        stmAsmAccount('1100', 'Cash', 'asset', 'cash', '1000', true, 1),
        stmAsmAccount('1200', 'Inventory', 'asset', 'inventory', '1000', true, 1),
        stmAsmAccount('2000', 'Liabilities', 'liability', null, null, false, 0),
        stmAsmAccount('2100', 'Accounts payable', 'liability', 'payable', '2000', true, 1),
        stmAsmAccount('3000', 'Equity', 'equity', null, null, false, 0),
        stmAsmAccount('3100', 'Capital', 'equity', 'capital', '3000', true, 1),
        stmAsmAccount('3200', 'Retained earnings', 'equity', 'retained_earnings', '3000', true, 1),
        stmAsmAccount('4000', 'Revenue', 'revenue', null, null, false, 0),
        stmAsmAccount('4100', 'Sales', 'revenue', 'sales', '4000', true, 1),
        stmAsmAccount('5000', 'Cost of goods sold', 'expense', 'cogs', null, true, 0),
        stmAsmAccount('6000', 'Expenses', 'expense', null, null, false, 0),
        stmAsmAccount('6100', 'Rent', 'expense', 'operating_expense', '6000', true, 1),
        stmAsmAccount('6200', 'Fuel', 'expense', 'operating_expense', '6000', true, 1),
    ];
}

/**
 * One account's four sums, the four-decimal strings the journal read hands over.
 *
 * @return array{opening_debit: string, opening_credit: string, movement_debit: string, movement_credit: string}
 */
function stmAsmSum(string $openingDebit, string $openingCredit, string $movementDebit, string $movementCredit): array
{
    return [
        'opening_debit' => $openingDebit,
        'opening_credit' => $openingCredit,
        'movement_debit' => $movementDebit,
        'movement_credit' => $movementCredit,
    ];
}

/**
 * The sample ledger as at 2026-02-28 with no split: everything is movement.
 *
 * @return array<string, array{opening_debit: string, opening_credit: string, movement_debit: string, movement_credit: string}>
 */
function stmAsmPosition(): array
{
    $z = '0.0000';

    return [
        stmAsmId('1100') => stmAsmSum($z, $z, '23500.5000', '7201.2500'),
        stmAsmId('1200') => stmAsmSum($z, $z, '4000.0000', '3000.0000'),
        stmAsmId('2100') => stmAsmSum($z, $z, '4000.0000', '4000.0000'),
        stmAsmId('3100') => stmAsmSum($z, $z, $z, '10000.0000'),
        stmAsmId('4100') => stmAsmSum($z, $z, $z, '12000.0000'),
        stmAsmId('5000') => stmAsmSum($z, $z, '3000.0000', $z),
        stmAsmId('6100') => stmAsmSum($z, $z, '3001.0000', '1500.5000'),
        stmAsmId('6200') => stmAsmSum($z, $z, '200.2500', $z),
    ];
}

/**
 * The sample ledger for 2026-02-01 to 2026-02-28: opening is January, movement is February.
 *
 * @return array<string, array{opening_debit: string, opening_credit: string, movement_debit: string, movement_credit: string}>
 */
function stmAsmFebruary(): array
{
    $z = '0.0000';

    return [
        stmAsmId('1100') => stmAsmSum('17000.0000', '1500.5000', '6500.5000', '5700.7500'),
        stmAsmId('1200') => stmAsmSum('4000.0000', '3000.0000', $z, $z),
        stmAsmId('2100') => stmAsmSum($z, '4000.0000', '4000.0000', $z),
        stmAsmId('3100') => stmAsmSum($z, '10000.0000', $z, $z),
        stmAsmId('4100') => stmAsmSum($z, '7000.0000', $z, '5000.0000'),
        stmAsmId('5000') => stmAsmSum('3000.0000', $z, $z, $z),
        stmAsmId('6100') => stmAsmSum('1500.5000', $z, '1500.5000', '1500.5000'),
        stmAsmId('6200') => stmAsmSum($z, $z, '200.2500', $z),
    ];
}

/**
 * Profit and loss sums, one entry per range: [main, comparison].
 *
 * @return array<string, list<array{debit: string, credit: string}>>
 */
function stmAsmProfit(): array
{
    $z = ['debit' => '0.0000', 'credit' => '0.0000'];

    return [
        // Asset rows come back from the journal read too; no section takes them.
        stmAsmId('1100') => [['debit' => '6500.5000', 'credit' => '5700.7500'], ['debit' => '17000.0000', 'credit' => '1500.5000']],
        stmAsmId('4100') => [['debit' => '0.0000', 'credit' => '5000.0000'], ['debit' => '0.0000', 'credit' => '7000.0000']],
        stmAsmId('5000') => [$z, ['debit' => '3000.0000', 'credit' => '0.0000']],
        stmAsmId('6100') => [['debit' => '1500.5000', 'credit' => '1500.5000'], ['debit' => '1500.5000', 'credit' => '0.0000']],
        stmAsmId('6200') => [['debit' => '200.2500', 'credit' => '0.0000'], $z],
    ];
}

/**
 * The codes of a map keyed by code, as strings: PHP turns a numeric-string key into an integer.
 *
 * @param  array<array-key, mixed>  $map
 * @return list<string>
 */
function stmAsmKeys(array $map): array
{
    return array_map(\strval(...), array_keys($map));
}

/**
 * @param  list<TrialBalanceRow>  $rows
 * @return array<array-key, array<string, string>>
 */
function stmAsmByCode(array $rows): array
{
    $byCode = [];

    foreach ($rows as $row) {
        $byCode[$row->code] = $row->figures;
    }

    return $byCode;
}

/**
 * @param  list<StatementRow>  $rows
 * @return array<array-key, array<string, string>>
 */
function stmAsmRowsByCode(array $rows): array
{
    $byCode = [];

    foreach ($rows as $row) {
        $byCode[$row->code] = $row->figures;
    }

    return $byCode;
}

// ---- natural sign (AC-12) -------------------------------------------------

it('takes debit minus credit for an asset and an expense, credit minus debit for the other three', function (string $type, string $expected) {
    $net = NaturalSign::of(AccountType::from($type), BigDecimal::of('100.0000'), BigDecimal::of('30.2500'));

    expect(Figures::text($net))->toBe($expected);
})->with([
    'asset' => ['asset', '69.7500'],
    'expense' => ['expense', '69.7500'],
    'liability' => ['liability', '-69.7500'],
    'equity' => ['equity', '-69.7500'],
    'revenue' => ['revenue', '-69.7500'],
]);

it('returns an account on the opposite side of its type negative, never reclassified', function () {
    // A cash account overdrawn, a liability in debit, a revenue account with more debits than credits.
    expect(Figures::text(NaturalSign::of(AccountType::Asset, BigDecimal::of('10'), BigDecimal::of('25.5'))))->toBe('-15.5000')
        ->and(Figures::text(NaturalSign::of(AccountType::Liability, BigDecimal::of('900'), BigDecimal::of('100'))))->toBe('-800.0000')
        ->and(Figures::text(NaturalSign::of(AccountType::Revenue, BigDecimal::of('50'), BigDecimal::of('0'))))->toBe('-50.0000');
});

it('decides by the type alone: a revenue account with an expense subtype name is still revenue', function () {
    $odd = stmAsmAccount('4900', 'Odd', 'revenue', 'cogs', null, true, 0);
    $rows = ProfitAndLossAssembler::build([$odd], [stmAsmId('4900') => [['debit' => '0.0000', 'credit' => '40.0000']]], false, false);

    expect(stmAsmRowsByCode($rows['revenue']))->toBe(['4900' => ['current' => '40.0000']])
        ->and($rows['cost_of_sales'])->toBe([])
        ->and($rows['totals']['total_revenue'])->toBe(['current' => '40.0000'])
        ->and($rows['totals']['total_cost_of_sales'])->toBe(['current' => '0.0000']);
});

// ---- trial balance: as at (AC-11, AC-18, AC-19) ---------------------------

it('places each net in one column and totals the columns, as at 2026-02-28 (AC-18)', function () {
    $tb = TrialBalanceAssembler::asAt(stmAsmChart(), stmAsmPosition(), false, false);

    expect(stmAsmByCode($tb['rows']))->toBe([
        '1100' => ['debit' => '16299.2500', 'credit' => '0.0000'],
        '1200' => ['debit' => '1000.0000', 'credit' => '0.0000'],
        '3100' => ['debit' => '0.0000', 'credit' => '10000.0000'],
        '4100' => ['debit' => '0.0000', 'credit' => '12000.0000'],
        '5000' => ['debit' => '3000.0000', 'credit' => '0.0000'],
        '6100' => ['debit' => '1500.5000', 'credit' => '0.0000'],
        '6200' => ['debit' => '200.2500', 'credit' => '0.0000'],
    ])->and($tb['totals'])->toBe(['total_debit' => '22000.0000', 'total_credit' => '22000.0000'])
        ->and($tb['difference'])->toBe('0.0000')
        ->and($tb['is_balanced'])->toBeTrue();
});

it('lists every live postable account with include_zero, zero ones at 0.0000 both sides (AC-18)', function () {
    $tb = TrialBalanceAssembler::asAt(stmAsmChart(), stmAsmPosition(), true, false);

    expect(stmAsmKeys(stmAsmByCode($tb['rows'])))->toBe(['1100', '1200', '2100', '3100', '3200', '4100', '5000', '6100', '6200'])
        ->and(stmAsmByCode($tb['rows'])['2100'])->toBe(['debit' => '0.0000', 'credit' => '0.0000'])
        ->and(stmAsmByCode($tb['rows'])['3200'])->toBe(['debit' => '0.0000', 'credit' => '0.0000'])
        ->and($tb['totals'])->toBe(['total_debit' => '22000.0000', 'total_credit' => '22000.0000']);
});

it('orders rows by code and puts the as-at row keys in the fixed order (AC-18, AC-56)', function () {
    $tb = TrialBalanceAssembler::asAt(stmAsmChart(), stmAsmPosition(), false, false);

    expect(array_keys($tb['rows'][0]->toArray()))->toBe([
        'account_id', 'code', 'name', 'type', 'subtype', 'is_active', 'deleted', 'debit', 'credit',
    ])->and($tb['rows'][0]->toArray()['account_id'])->toBe(stmAsmId('1100'));
});

it('leaves is_balanced null under a branch filter and still reports the difference (AC-11)', function () {
    $sums = [stmAsmId('6100') => stmAsmSum('0.0000', '0.0000', '1500.5000', '0.0000')];
    $tb = TrialBalanceAssembler::asAt(stmAsmChart(), $sums, false, true);

    expect(stmAsmByCode($tb['rows']))->toBe(['6100' => ['debit' => '1500.5000', 'credit' => '0.0000']])
        ->and($tb['totals'])->toBe(['total_debit' => '1500.5000', 'total_credit' => '0.0000'])
        ->and($tb['difference'])->toBe('1500.5000')
        ->and($tb['is_balanced'])->toBeNull();
});

it('reports an unbalanced ledger as is_balanced false with the exact difference, never repaired (AC-18)', function () {
    $sums = [
        stmAsmId('1100') => stmAsmSum('0.0000', '0.0000', '100.0000', '0.0000'),
        stmAsmId('4100') => stmAsmSum('0.0000', '0.0000', '0.0000', '99.9999'),
    ];
    $tb = TrialBalanceAssembler::asAt(stmAsmChart(), $sums, false, false);

    expect($tb['difference'])->toBe('0.0001')->and($tb['is_balanced'])->toBeFalse();
});

// ---- trial balance: period (AC-20, AC-21) ---------------------------------

it('gives opening, gross movement and closing for February, each net on one side (AC-20)', function () {
    $tb = TrialBalanceAssembler::period(stmAsmChart(), stmAsmFebruary(), false, false);

    $row = static fn (string $od, string $oc, string $md, string $mc, string $cd, string $cc): array => [
        'opening_debit' => $od, 'opening_credit' => $oc, 'movement_debit' => $md, 'movement_credit' => $mc, 'closing_debit' => $cd, 'closing_credit' => $cc,
    ];

    expect(stmAsmByCode($tb['rows']))->toBe([
        '1100' => $row('15499.5000', '0.0000', '6500.5000', '5700.7500', '16299.2500', '0.0000'),
        '1200' => $row('1000.0000', '0.0000', '0.0000', '0.0000', '1000.0000', '0.0000'),
        '2100' => $row('0.0000', '4000.0000', '4000.0000', '0.0000', '0.0000', '0.0000'),
        '3100' => $row('0.0000', '10000.0000', '0.0000', '0.0000', '0.0000', '10000.0000'),
        '4100' => $row('0.0000', '7000.0000', '0.0000', '5000.0000', '0.0000', '12000.0000'),
        '5000' => $row('3000.0000', '0.0000', '0.0000', '0.0000', '3000.0000', '0.0000'),
        '6100' => $row('1500.5000', '0.0000', '1500.5000', '1500.5000', '1500.5000', '0.0000'),
        '6200' => $row('0.0000', '0.0000', '200.2500', '0.0000', '200.2500', '0.0000'),
    ])->and($tb['totals'])->toBe([
        'total_opening_debit' => '21000.0000',
        'total_opening_credit' => '21000.0000',
        'total_movement_debit' => '12201.2500',
        'total_movement_credit' => '12201.2500',
        'total_closing_debit' => '22000.0000',
        'total_closing_credit' => '22000.0000',
    ])->and($tb['difference'])->toBe('0.0000')
        ->and($tb['is_balanced'])->toBeTrue();
});

it('has closing equal to opening plus movement debit minus movement credit for every row (AC-20)', function () {
    $sums = stmAsmFebruary();
    $tb = TrialBalanceAssembler::period(stmAsmChart(), $sums, true, false);

    foreach ($tb['rows'] as $row) {
        $stored = $sums[$row->accountId] ?? stmAsmSum('0.0000', '0.0000', '0.0000', '0.0000');
        $f = $row->figures;
        $opening = BigDecimal::of($f['opening_debit'])->minus($f['opening_credit']);
        $movement = BigDecimal::of($stored['movement_debit'])->minus($stored['movement_credit']);
        $closing = BigDecimal::of($f['closing_debit'])->minus($f['closing_credit']);

        expect((string) $closing)->toBe((string) $opening->plus($movement), $row->code);
    }
});

it('keeps the period row keys apart from the as-at ones and has no debit or credit key (AC-20, AC-56)', function () {
    $tb = TrialBalanceAssembler::period(stmAsmChart(), stmAsmFebruary(), false, false);

    expect(array_keys($tb['rows'][0]->toArray()))->toBe([
        'account_id', 'code', 'name', 'type', 'subtype', 'is_active', 'deleted',
        'opening_debit', 'opening_credit', 'movement_debit', 'movement_credit', 'closing_debit', 'closing_credit',
    ])->and(array_keys($tb['totals']))->toBe([
        'total_opening_debit', 'total_opening_credit', 'total_movement_debit', 'total_movement_credit', 'total_closing_debit', 'total_closing_credit',
    ]);
});

it('shows a row with activity in the period but a zero closing, and one with equal debit and credit inside it (AC-21)', function () {
    $z = '0.0000';
    $sums = [
        stmAsmId('2100') => stmAsmSum($z, '4000.0000', '4000.0000', $z),
        stmAsmId('1200') => stmAsmSum($z, $z, '70.0000', '70.0000'),
    ];
    $tb = TrialBalanceAssembler::period(stmAsmChart(), $sums, false, false);

    expect(stmAsmKeys(stmAsmByCode($tb['rows'])))->toBe(['1200', '2100'])
        ->and(stmAsmByCode($tb['rows'])['1200']['closing_debit'])->toBe('0.0000')
        ->and(stmAsmByCode($tb['rows'])['1200']['movement_credit'])->toBe('70.0000');
});

it('hides a period row whose four figures are all zero unless include_zero admits it (AC-21)', function () {
    $z = '0.0000';
    $sums = [stmAsmId('1200') => stmAsmSum('50.0000', '50.0000', '10.0000', '10.0000')];
    $hidden = TrialBalanceAssembler::period(stmAsmChart(), $sums, false, false);

    // Opening net zero, closing net zero, but the movement is not zero: shown.
    expect(stmAsmKeys(stmAsmByCode($hidden['rows'])))->toBe(['1200']);

    $none = [stmAsmId('1200') => stmAsmSum($z, $z, $z, $z)];

    expect(TrialBalanceAssembler::period(stmAsmChart(), $none, false, false)['rows'])->toBe([])
        ->and(stmAsmKeys(stmAsmByCode(TrialBalanceAssembler::period(stmAsmChart(), $none, true, false)['rows'])))
        ->toBe(['1100', '1200', '2100', '3100', '3200', '4100', '5000', '6100', '6200']);
});

it('reports false for is_balanced when the closing pair is equal but the opening and movement pairs are not (D-34)', function () {
    $z = '0.0000';
    // An opening debit of 10 on cash and a movement credit of 10 on sales: the closing position balances, the other two pairs do not.
    $sums = [
        stmAsmId('1100') => stmAsmSum('10.0000', $z, $z, $z),
        stmAsmId('4100') => stmAsmSum($z, $z, $z, '10.0000'),
    ];
    $tb = TrialBalanceAssembler::period(stmAsmChart(), $sums, false, false);

    expect($tb['totals']['total_closing_debit'])->toBe('10.0000')
        ->and($tb['totals']['total_closing_credit'])->toBe('10.0000')
        ->and($tb['difference'])->toBe('0.0000')
        ->and($tb['totals']['total_opening_debit'])->toBe('10.0000')
        ->and($tb['totals']['total_opening_credit'])->toBe('0.0000')
        ->and($tb['is_balanced'])->toBeFalse();
});

it('leaves a period trial balance filtered by branch with is_balanced null (AC-11, AC-20)', function () {
    $tb = TrialBalanceAssembler::period(stmAsmChart(), [stmAsmId('6200') => stmAsmSum('0.0000', '0.0000', '200.2500', '0.0000')], false, true);

    expect($tb['is_balanced'])->toBeNull()->and($tb['difference'])->toBe('200.2500');
});

// ---- inactive and deleted accounts (AC-14, AC-15, D-32) -------------------

it('counts every line of an inactive account in the same figures (AC-14)', function () {
    $chart = stmAsmChart();
    $reference = TrialBalanceAssembler::asAt($chart, stmAsmPosition(), false, false);

    $chart[13] = stmAsmAccount('6200', 'Fuel', 'expense', 'operating_expense', '6000', true, 1, false);
    $deactivated = TrialBalanceAssembler::asAt($chart, stmAsmPosition(), false, false);

    expect($deactivated['totals'])->toBe($reference['totals'])
        ->and(stmAsmByCode($deactivated['rows']))->toBe(stmAsmByCode($reference['rows']))
        ->and($deactivated['rows'][6]->isActive)->toBeFalse();
});

it('shows a deleted account that has a counted line, flagged, and never one without a line (D-32)', function () {
    $chart = stmAsmChart();
    $chart[] = stmAsmAccount('7000', 'Gone with lines', 'expense', 'other_expense', '6000', true, 1, true, true);
    $chart[] = stmAsmAccount('7100', 'Gone without lines', 'expense', 'other_expense', '6000', true, 1, true, true);
    $sums = stmAsmPosition();
    $sums[stmAsmId('7000')] = stmAsmSum('0.0000', '0.0000', '5.0000', '0.0000');

    foreach ([false, true] as $includeZero) {
        $tb = TrialBalanceAssembler::asAt($chart, $sums, $includeZero, false);
        $codes = array_map(static fn (TrialBalanceRow $row): string => $row->code, $tb['rows']);

        expect(in_array('7000', $codes, true))->toBeTrue()
            ->and(in_array('7100', $codes, true))->toBeFalse();
    }

    $row = array_values(array_filter(
        TrialBalanceAssembler::asAt($chart, $sums, false, false)['rows'],
        static fn (TrialBalanceRow $row): bool => $row->code === '7000',
    ))[0];

    expect($row->deleted)->toBeTrue()->and($row->toArray()['deleted'])->toBeTrue();
});

it('shows an inactive live account with no line only with include_zero (AC-14, AC-15)', function () {
    $chart = stmAsmChart();
    $chart[8 + 5] = stmAsmAccount('6200', 'Fuel', 'expense', 'operating_expense', '6000', true, 1, false);
    $sums = stmAsmPosition();
    unset($sums[stmAsmId('6200')]);

    expect(in_array('6200', stmAsmKeys(stmAsmByCode(TrialBalanceAssembler::asAt($chart, $sums, false, false)['rows'])), true))->toBeFalse()
        ->and(in_array('6200', stmAsmKeys(stmAsmByCode(TrialBalanceAssembler::asAt($chart, $sums, true, false)['rows'])), true))->toBeTrue();
});

it('refuses to drop a line whose account the chart read does not hold', function () {
    $sums = stmAsmPosition();
    $sums['IDMISSING'] = stmAsmSum('0.0000', '0.0000', '1.0000', '0.0000');

    TrialBalanceAssembler::asAt(stmAsmChart(), $sums, false, false);
})->throws(RuntimeException::class);

// ---- the tree (AC-13, D-15) -----------------------------------------------

it('orders depth first, siblings by code then id, never by anything else (AC-13)', function () {
    $chart = [
        stmAsmAccount('9', 'Nine', 'asset', null, null, false, 0),
        stmAsmAccount('10', 'Ten', 'asset', null, null, false, 0),
        stmAsmAccount('10B', 'Child b', 'asset', 'cash', '10', true, 1),
        stmAsmAccount('10A', 'Child a', 'asset', 'cash', '10', true, 1),
        stmAsmAccount('9A', 'Nine child', 'asset', 'cash', '9', true, 1),
    ];

    // Byte order, so "10" sorts before "9": two numeric-looking codes are not compared as numbers.
    expect(array_map(static fn (ChartAccount $a): string => $a->code, (new ChartTree($chart))->depthFirst()))
        ->toBe(['10', '10A', '10B', '9', '9A']);
});

it('breaks a tie between siblings with one code by their ids', function () {
    $a = new ChartAccount('B-id', null, '1000', 'Second', AccountType::Asset, null, 0, true, true, false);
    $b = new ChartAccount('A-id', null, '1000', 'First', AccountType::Asset, null, 0, true, true, false);

    expect(array_map(static fn (ChartAccount $x): string => $x->id, (new ChartTree([$a, $b]))->depthFirst()))->toBe(['A-id', 'B-id']);
});

it('makes an account whose parent is not in the read a root, dropping nothing (AC-13)', function () {
    $orphan = new ChartAccount('O', 'NOT-THERE', '1500', 'Orphan', AccountType::Asset, 'cash', 3, true, true, false);
    $tree = new ChartTree([$orphan, ...stmAsmChart()]);

    expect(array_map(static fn (ChartAccount $a): string => $a->code, $tree->depthFirst()))->toContain('1500')
        ->and(count($tree->depthFirst()))->toBe(15);
});

it('refuses a chart whose parent links form a cycle, naming ids and nothing else, rather than dropping the accounts in it', function () {
    $root = new ChartAccount('R', null, '1000', 'Root', AccountType::Asset, null, 0, false, true, false);
    $a = new ChartAccount('CYCLE-A', 'CYCLE-B', '1100', 'Name of the first', AccountType::Asset, 'cash', 1, true, true, false);
    $b = new ChartAccount('CYCLE-B', 'CYCLE-A', '1200', 'Name of the second', AccountType::Asset, 'cash', 1, true, true, false);
    $self = new ChartAccount('SELF', 'SELF', '1300', 'Name of the third', AccountType::Asset, 'cash', 1, true, true, false);

    try {
        new ChartTree([$root, $a, $b, $self]);
    } catch (RuntimeException $thrown) {
        $message = $thrown->getMessage();

        expect(str_contains($message, 'CYCLE-A') && str_contains($message, 'CYCLE-B') && str_contains($message, 'SELF'))->toBeTrue()
            ->and(str_contains($message, 'Name of the') || str_contains($message, '1100'))->toBeFalse();

        return;
    }

    throw new LogicException('The cyclic chart was accepted.');
});

it('places a re-parented account under its new parent with its whole history (AC-13)', function () {
    $chart = stmAsmChart();
    // 6100 Rent moves under 5000-less root 6000's sibling: re-parent it to a new header 6500.
    $chart[] = stmAsmAccount('6500', 'Premises', 'expense', null, '6000', false, 1);
    $chart[12] = stmAsmAccount('6100', 'Rent', 'expense', 'operating_expense', '6500', true, 2);

    $built = ProfitAndLossAssembler::build($chart, stmAsmProfit(), false, true);

    // Depth first: 6000, its child 6200, then its child 6500 and 6500's own child 6100.
    expect(array_map(static fn (StatementRow $row): string => $row->code, $built['operating_expenses']))->toBe(['6000', '6200', '6500', '6100'])
        ->and($built['operating_expenses'][2]->parentId)->toBe(stmAsmId('6000'))
        ->and($built['operating_expenses'][3]->parentId)->toBe(stmAsmId('6500'))
        ->and($built['operating_expenses'][3]->depth)->toBe(2)
        ->and($built['operating_expenses'][2]->figures)->toBe(['current' => '0.0000', 'comparison' => '1500.5000', 'change' => '-1500.5000']);
});

// ---- profit and loss (AC-34 to AC-38) -------------------------------------

it('builds February, January and the two months, each compared whole (AC-36)', function () {
    $z = '0.0000';
    $february = ProfitAndLossAssembler::build(stmAsmChart(), array_map(
        static fn (array $ranges): array => [$ranges[0]],
        stmAsmProfit(),
    ), false, false);

    expect(stmAsmRowsByCode($february['revenue']))->toBe(['4000' => ['current' => '5000.0000'], '4100' => ['current' => '5000.0000']])
        ->and($february['cost_of_sales'])->toBe([])
        ->and(stmAsmRowsByCode($february['operating_expenses']))->toBe(['6000' => ['current' => '200.2500'], '6200' => ['current' => '200.2500']])
        ->and($february['totals'])->toBe([
            'total_revenue' => ['current' => '5000.0000'],
            'total_cost_of_sales' => ['current' => $z],
            'gross_profit' => ['current' => '5000.0000'],
            'total_operating_expenses' => ['current' => '200.2500'],
            'net_profit' => ['current' => '4799.7500'],
        ]);

    $january = ProfitAndLossAssembler::build(stmAsmChart(), array_map(
        static fn (array $ranges): array => [$ranges[1]],
        stmAsmProfit(),
    ), false, false);

    expect(stmAsmRowsByCode($january['cost_of_sales']))->toBe(['5000' => ['current' => '3000.0000']])
        ->and(stmAsmRowsByCode($january['operating_expenses']))->toBe(['6000' => ['current' => '1500.5000'], '6100' => ['current' => '1500.5000']])
        ->and($january['totals'])->toBe([
            'total_revenue' => ['current' => '7000.0000'],
            'total_cost_of_sales' => ['current' => '3000.0000'],
            'gross_profit' => ['current' => '4000.0000'],
            'total_operating_expenses' => ['current' => '1500.5000'],
            'net_profit' => ['current' => '2499.5000'],
        ]);
});

it('covers the two months in one range with the spec totals (AC-36)', function () {
    $sums = [
        stmAsmId('4100') => [['debit' => '0.0000', 'credit' => '12000.0000']],
        stmAsmId('5000') => [['debit' => '3000.0000', 'credit' => '0.0000']],
        stmAsmId('6100') => [['debit' => '3001.0000', 'credit' => '1500.5000']],
        stmAsmId('6200') => [['debit' => '200.2500', 'credit' => '0.0000']],
    ];
    $built = ProfitAndLossAssembler::build(stmAsmChart(), $sums, false, false);

    expect($built['totals'])->toBe([
        'total_revenue' => ['current' => '12000.0000'],
        'total_cost_of_sales' => ['current' => '3000.0000'],
        'gross_profit' => ['current' => '9000.0000'],
        'total_operating_expenses' => ['current' => '1700.7500'],
        'net_profit' => ['current' => '7299.2500'],
    ]);
});

it('hides an account whose gross movement nets to zero, and shows it for the month it has a figure (AC-35)', function () {
    $built = ProfitAndLossAssembler::build(stmAsmChart(), stmAsmProfit(), false, true);

    // 6100 nets 0.0000 in the main range (February) but 1500.5000 in the comparison (January): shown with a comparison.
    expect(stmAsmRowsByCode($built['operating_expenses'])['6100'])->toBe(['current' => '0.0000', 'comparison' => '1500.5000', 'change' => '-1500.5000']);

    $februaryOnly = ProfitAndLossAssembler::build(stmAsmChart(), array_map(static fn (array $r): array => [$r[0]], stmAsmProfit()), false, false);

    expect(in_array('6100', stmAsmKeys(stmAsmRowsByCode($februaryOnly['operating_expenses'])), true))->toBeFalse();
});

it('compares February against January per row, header and total (AC-38)', function () {
    $built = ProfitAndLossAssembler::build(stmAsmChart(), stmAsmProfit(), false, true);

    expect(stmAsmRowsByCode($built['revenue']))->toBe([
        '4000' => ['current' => '5000.0000', 'comparison' => '7000.0000', 'change' => '-2000.0000'],
        '4100' => ['current' => '5000.0000', 'comparison' => '7000.0000', 'change' => '-2000.0000'],
    ])->and(stmAsmRowsByCode($built['cost_of_sales']))->toBe([
        '5000' => ['current' => '0.0000', 'comparison' => '3000.0000', 'change' => '-3000.0000'],
    ])->and(stmAsmRowsByCode($built['operating_expenses']))->toBe([
        '6000' => ['current' => '200.2500', 'comparison' => '1500.5000', 'change' => '-1300.2500'],
        '6100' => ['current' => '0.0000', 'comparison' => '1500.5000', 'change' => '-1500.5000'],
        '6200' => ['current' => '200.2500', 'comparison' => '0.0000', 'change' => '200.2500'],
    ])->and($built['totals']['gross_profit'])->toBe(['current' => '5000.0000', 'comparison' => '4000.0000', 'change' => '1000.0000'])
        ->and($built['totals']['net_profit'])->toBe(['current' => '4799.7500', 'comparison' => '2499.5000', 'change' => '2300.2500']);
});

it('carries no comparison or change key without a comparison (AC-38)', function () {
    $built = ProfitAndLossAssembler::build(stmAsmChart(), array_map(static fn (array $r): array => [$r[0]], stmAsmProfit()), false, false);

    foreach ([...$built['revenue'], ...$built['operating_expenses']] as $row) {
        expect(array_keys($row->figures))->toBe(['current']);
    }

    foreach ($built['totals'] as $line) {
        expect(array_keys($line))->toBe(['current']);
    }
});

it('puts a header whose children fall in two sections in both, each with its own part only (AC-36, D-15)', function () {
    $chart = stmAsmChart();
    $chart[] = stmAsmAccount('6300', 'Direct cost', 'expense', 'cogs', '6000', true, 1);
    $sums = stmAsmProfit();
    $sums[stmAsmId('6300')] = [['debit' => '40.0000', 'credit' => '0.0000'], ['debit' => '0.0000', 'credit' => '0.0000']];

    $built = ProfitAndLossAssembler::build($chart, $sums, false, true);

    expect(stmAsmRowsByCode($built['cost_of_sales'])['6000'])->toBe(['current' => '40.0000', 'comparison' => '0.0000', 'change' => '40.0000'])
        ->and(stmAsmRowsByCode($built['cost_of_sales'])['6300'])->toBe(['current' => '40.0000', 'comparison' => '0.0000', 'change' => '40.0000'])
        // The operating part of 6000 does not count the cogs child.
        ->and(stmAsmRowsByCode($built['operating_expenses'])['6000'])->toBe(['current' => '200.2500', 'comparison' => '1500.5000', 'change' => '-1300.2500'])
        ->and(array_key_exists('6300', stmAsmRowsByCode($built['operating_expenses'])))->toBeFalse();
});

it('puts other income and an untyped-subtype revenue account in revenue and an untyped expense in operating expenses (AC-34)', function () {
    $chart = [
        stmAsmAccount('4100', 'Sales', 'revenue', 'sales', null, true, 0),
        stmAsmAccount('4200', 'Other income', 'revenue', 'other_income', null, true, 0),
        stmAsmAccount('4300', 'No subtype', 'revenue', null, null, true, 0),
        stmAsmAccount('6900', 'No subtype expense', 'expense', null, null, true, 0),
        stmAsmAccount('6950', 'Payroll', 'expense', 'payroll_expense', null, true, 0),
        stmAsmAccount('1100', 'Cash', 'asset', 'cash', null, true, 0),
    ];
    $sums = [
        stmAsmId('4100') => [['debit' => '0.0000', 'credit' => '1.0000']],
        stmAsmId('4200') => [['debit' => '0.0000', 'credit' => '2.0000']],
        stmAsmId('4300') => [['debit' => '0.0000', 'credit' => '4.0000']],
        stmAsmId('6900') => [['debit' => '8.0000', 'credit' => '0.0000']],
        stmAsmId('6950') => [['debit' => '16.0000', 'credit' => '0.0000']],
        stmAsmId('1100') => [['debit' => '500.0000', 'credit' => '0.0000']],
    ];
    $built = ProfitAndLossAssembler::build($chart, $sums, false, false);

    expect(stmAsmKeys(stmAsmRowsByCode($built['revenue'])))->toBe(['4100', '4200', '4300'])
        ->and(stmAsmKeys(stmAsmRowsByCode($built['operating_expenses'])))->toBe(['6900', '6950'])
        ->and($built['totals']['net_profit'])->toBe(['current' => '-17.0000']);
});

it('takes a section total as the sum of its top-level rows (AC-36)', function () {
    $built = ProfitAndLossAssembler::build(stmAsmChart(), stmAsmProfit(), false, true);

    $topLevel = array_values(array_filter($built['operating_expenses'], static fn (StatementRow $row): bool => $row->parentId === null));

    expect($topLevel)->toHaveCount(1)
        ->and($topLevel[0]->figures)->toBe($built['totals']['total_operating_expenses']);
});

it('shows every live postable account with include_zero and every header with a shown descendant (AC-15)', function () {
    $built = ProfitAndLossAssembler::build(stmAsmChart(), [], true, false);

    expect(stmAsmKeys(stmAsmRowsByCode($built['revenue'])))->toBe(['4000', '4100'])
        ->and(stmAsmKeys(stmAsmRowsByCode($built['cost_of_sales'])))->toBe(['5000'])
        ->and(stmAsmKeys(stmAsmRowsByCode($built['operating_expenses'])))->toBe(['6000', '6100', '6200'])
        ->and($built['totals']['net_profit'])->toBe(['current' => '0.0000']);

    $none = ProfitAndLossAssembler::build(stmAsmChart(), [], false, false);

    expect($none['revenue'])->toBe([])->and($none['cost_of_sales'])->toBe([])->and($none['operating_expenses'])->toBe([]);
});

it('returns a loss negative (AC-34)', function () {
    $built = ProfitAndLossAssembler::build(stmAsmChart(), [stmAsmId('6200') => [['debit' => '75.5000', 'credit' => '0.0000']]], false, false);

    expect($built['totals']['net_profit'])->toBe(['current' => '-75.5000']);
});

// ---- balance sheet (AC-42 to AC-45) ---------------------------------------

it('builds the balance sheet as at 2026-02-28 compared whole (AC-44)', function () {
    $sheet = BalanceSheetAssembler::build(stmAsmChart(), stmAsmPosition(), true, false);

    expect(stmAsmRowsByCode($sheet['assets']))->toBe([
        '1000' => ['balance' => '17299.2500'],
        '1100' => ['balance' => '16299.2500'],
        '1200' => ['balance' => '1000.0000'],
    ])->and($sheet['liabilities'])->toBe([])
        ->and(stmAsmRowsByCode($sheet['equity']))->toBe(['3000' => ['balance' => '10000.0000'], '3100' => ['balance' => '10000.0000']])
        ->and($sheet['current_year_result'])->toBe('7299.2500')
        ->and($sheet['prior_years_result'])->toBe('0.0000')
        ->and($sheet['totals'])->toBe([
            'total_assets' => '17299.2500',
            'total_liabilities' => '0.0000',
            'total_equity' => '17299.2500',
            'total_liabilities_and_equity' => '17299.2500',
        ])->and($sheet['difference'])->toBe('0.0000')
        ->and($sheet['is_balanced'])->toBeTrue();
});

it('shows a liability and its header as at 2026-01-31 (AC-44)', function () {
    $z = '0.0000';
    $sums = [
        stmAsmId('1100') => stmAsmSum($z, $z, '17000.0000', '1500.5000'),
        stmAsmId('1200') => stmAsmSum($z, $z, '4000.0000', '3000.0000'),
        stmAsmId('2100') => stmAsmSum($z, $z, $z, '4000.0000'),
        stmAsmId('3100') => stmAsmSum($z, $z, $z, '10000.0000'),
        stmAsmId('4100') => stmAsmSum($z, $z, $z, '7000.0000'),
        stmAsmId('5000') => stmAsmSum($z, $z, '3000.0000', $z),
        stmAsmId('6100') => stmAsmSum($z, $z, '1500.5000', $z),
    ];
    $sheet = BalanceSheetAssembler::build(stmAsmChart(), $sums, true, false);

    expect(stmAsmRowsByCode($sheet['liabilities']))->toBe(['2000' => ['balance' => '4000.0000'], '2100' => ['balance' => '4000.0000']])
        ->and($sheet['current_year_result'])->toBe('2499.5000')
        ->and($sheet['totals'])->toBe([
            'total_assets' => '16499.5000',
            'total_liabilities' => '4000.0000',
            'total_equity' => '12499.5000',
            'total_liabilities_and_equity' => '16499.5000',
        ])->and($sheet['is_balanced'])->toBeTrue();
});

it('splits the result at the fiscal year: prior years from the opening bucket, the current year from the movement', function () {
    $z = '0.0000';
    $sums = [
        stmAsmId('1100') => stmAsmSum('500.0000', $z, '300.0000', $z),
        stmAsmId('3100') => stmAsmSum($z, '100.0000', $z, $z),
        stmAsmId('4100') => stmAsmSum($z, '400.0000', $z, '350.0000'),
        stmAsmId('6100') => stmAsmSum($z, $z, '50.0000', $z),
    ];
    $sheet = BalanceSheetAssembler::build(stmAsmChart(), $sums, true, false);

    expect($sheet['prior_years_result'])->toBe('400.0000')
        ->and($sheet['current_year_result'])->toBe('300.0000')
        ->and($sheet['totals']['total_equity'])->toBe('800.0000')
        ->and($sheet['difference'])->toBe('0.0000');
});

it('carries the whole result as prior years and a null current year when no fiscal year contains the date (AC-44)', function () {
    $sheet = BalanceSheetAssembler::build(stmAsmChart(), stmAsmPosition(), false, false);

    expect($sheet['current_year_result'])->toBeNull()
        ->and($sheet['prior_years_result'])->toBe('7299.2500')
        ->and($sheet['totals']['total_equity'])->toBe('17299.2500')
        ->and($sheet['is_balanced'])->toBeTrue();
});

it('returns a corrupt difference as is_balanced false with the exact figure, never plugged (AC-43)', function () {
    $z = '0.0000';
    $sums = [
        stmAsmId('1100') => stmAsmSum($z, $z, '100.0000', $z),
        stmAsmId('3100') => stmAsmSum($z, $z, $z, '99.9000'),
    ];
    $sheet = BalanceSheetAssembler::build(stmAsmChart(), $sums, true, false);

    expect($sheet['difference'])->toBe('0.1000')->and($sheet['is_balanced'])->toBeFalse();
});

it('hides a zero balance unless include_zero admits it, and always carries the two result lines (AC-45)', function () {
    $sums = stmAsmPosition();
    $hidden = BalanceSheetAssembler::build(stmAsmChart(), $sums, true, false);
    $shown = BalanceSheetAssembler::build(stmAsmChart(), $sums, true, true);

    expect(array_key_exists('2100', stmAsmRowsByCode($hidden['liabilities'])))->toBeFalse()
        ->and(stmAsmRowsByCode($shown['liabilities']))->toBe(['2000' => ['balance' => '0.0000'], '2100' => ['balance' => '0.0000']])
        ->and(stmAsmRowsByCode($shown['equity'])['3200'])->toBe(['balance' => '0.0000'])
        ->and($hidden['prior_years_result'])->toBe('0.0000')
        ->and($shown['totals'])->toBe($hidden['totals']);
});

it('returns an overdrawn cash account and a liability in debit negative, in their own sections (AC-12)', function () {
    $z = '0.0000';
    $sums = [
        stmAsmId('1100') => stmAsmSum($z, $z, '10.0000', '25.5000'),
        stmAsmId('2100') => stmAsmSum($z, $z, '900.0000', '100.0000'),
    ];
    $sheet = BalanceSheetAssembler::build(stmAsmChart(), $sums, true, false);

    expect(stmAsmRowsByCode($sheet['assets']))->toBe(['1000' => ['balance' => '-15.5000'], '1100' => ['balance' => '-15.5000']])
        ->and(stmAsmRowsByCode($sheet['liabilities']))->toBe(['2000' => ['balance' => '-800.0000'], '2100' => ['balance' => '-800.0000']])
        ->and($sheet['totals']['total_liabilities'])->toBe('-800.0000');
});

it('keeps the balance sheet response keys fixed and puts the result lines outside the equity list (AC-42, AC-56)', function () {
    $sheet = BalanceSheetAssembler::build(stmAsmChart(), stmAsmPosition(), true, false);

    expect(array_keys($sheet))->toBe(['assets', 'liabilities', 'equity', 'totals', 'current_year_result', 'prior_years_result', 'difference', 'is_balanced'])
        ->and(array_keys($sheet['assets'][0]->toArray()))->toBe([
            'account_id', 'code', 'name', 'type', 'subtype', 'parent_id', 'depth', 'is_postable', 'is_active', 'deleted', 'balance',
        ]);

    foreach ($sheet['equity'] as $row) {
        expect(in_array($row->code, ['3000', '3100'], true))->toBeTrue();
    }
});

// ---- the general ledger (AC-26 to AC-30) ----------------------------------

function stmAsmLine(string $number, string $date, int $line, string $debit, string $credit, string $status = 'posted', ?string $reversalOf = null): object
{
    return (object) [
        'entry_id' => 'E'.$number,
        'entry_number' => $number,
        'entry_date' => $date,
        'entry_status' => $status,
        'source_type' => 'manual',
        'source_id' => null,
        'reversal_of_id' => $reversalOf,
        'reversed_by_id' => null,
        'line_no' => $line,
        'entry_description' => 'Description '.$number,
        'memo' => null,
        'branch_id' => null,
        'debit' => $debit,
        'credit' => $credit,
    ];
}

/**
 * @return list<object>
 */
function stmAsmCashRows(): array
{
    return [
        stmAsmLine('JE-000006', '2026-02-05', 2, '0.0000', '200.2500'),
        stmAsmLine('JE-000007', '2026-02-10', 1, '5000.0000', '0.0000'),
        stmAsmLine('JE-000008', '2026-02-12', 1, '1500.5000', '0.0000'),
        stmAsmLine('JE-000009', '2026-02-20', 2, '0.0000', '4000.0000'),
        stmAsmLine('JE-000010', '2026-02-25', 2, '0.0000', '1500.5000'),
    ];
}

function stmAsmCash(): ChartAccount
{
    return stmAsmChart()[1];
}

it('runs the cash account through February exactly as AC-28 lists it', function () {
    $sums = [
        'opening_debit' => '17000.0000', 'opening_credit' => '1500.5000',
        'range_debit' => '6500.5000', 'range_credit' => '5700.7500',
        'before_debit' => '0.0000', 'before_credit' => '0.0000',
    ];
    $page = LedgerAssembler::build(stmAsmCash(), $sums, stmAsmCashRows(), 50);

    expect($page['opening_balance'])->toBe('15499.5000')
        ->and(array_map(static fn ($row): string => $row->runningBalance, $page['rows']))->toBe(['15299.2500', '20299.2500', '21799.7500', '17799.7500', '16299.2500'])
        ->and($page['total_debit'])->toBe('6500.5000')
        ->and($page['total_credit'])->toBe('5700.7500')
        ->and($page['closing_balance'])->toBe('16299.2500')
        ->and($page['next_after_entry_date'])->toBeNull()
        ->and($page['next_after_number'])->toBeNull()
        ->and($page['next_after_line_no'])->toBeNull();
});

it('returns the ledger row keys in the fixed order with the stored text, and nothing of the poster (AC-27, AC-55)', function () {
    $sums = ['opening_debit' => '0.0000', 'opening_credit' => '0.0000', 'range_debit' => '1.0000', 'range_credit' => '0.0000', 'before_debit' => '0.0000', 'before_credit' => '0.0000'];
    $page = LedgerAssembler::build(stmAsmCash(), $sums, [stmAsmLine('JE-000001', '2026-01-02', 1, '1.0000', '0.0000')], 5);

    expect(array_keys($page['rows'][0]->toArray()))->toBe([
        'entry_id', 'entry_number', 'entry_date', 'entry_status', 'source_type', 'source_id', 'reversal_of_id', 'reversed_by_id',
        'line_no', 'entry_description', 'memo', 'branch_id', 'debit', 'credit', 'running_balance',
    ])->and($page['rows'][0]->toArray()['entry_description'])->toBe('Description JE-000001');
});

it('continues the running balance across pages from the balance before the page (AC-28, AC-29)', function () {
    $rows = stmAsmCashRows();
    $opening = ['opening_debit' => '17000.0000', 'opening_credit' => '1500.5000', 'range_debit' => '6500.5000', 'range_credit' => '5700.7500'];

    $pageOne = LedgerAssembler::build(stmAsmCash(), $opening + ['before_debit' => '0.0000', 'before_credit' => '0.0000'], array_slice($rows, 0, 3), 2);

    expect(count($pageOne['rows']))->toBe(2)
        ->and($pageOne['next_after_entry_date'])->toBe('2026-02-10')
        ->and($pageOne['next_after_number'])->toBe('JE-000007')
        ->and($pageOne['next_after_line_no'])->toBe(1);

    // Page two: the sums before the page are the first two rows (debit 5000.0000, credit 200.2500).
    $pageTwo = LedgerAssembler::build(stmAsmCash(), $opening + ['before_debit' => '5000.0000', 'before_credit' => '200.2500'], array_slice($rows, 2, 3), 2);

    expect(array_map(static fn ($row): string => $row->runningBalance, $pageTwo['rows']))->toBe(['21799.7500', '17799.7500'])
        ->and($pageTwo['next_after_number'])->toBe('JE-000009');

    $pageThree = LedgerAssembler::build(stmAsmCash(), $opening + ['before_debit' => '6500.5000', 'before_credit' => '4200.2500'], array_slice($rows, 4, 1), 2);

    expect(array_map(static fn ($row): string => $row->runningBalance, $pageThree['rows']))->toBe(['16299.2500'])
        ->and($pageThree['next_after_number'])->toBeNull()
        ->and($pageThree['closing_balance'])->toBe('16299.2500');
});

it('uses the natural sign of a credit-normal account for its running balance (AC-28)', function () {
    $sales = stmAsmChart()[9];
    $sums = ['opening_debit' => '0.0000', 'opening_credit' => '0.0000', 'range_debit' => '0.0000', 'range_credit' => '12000.0000', 'before_debit' => '0.0000', 'before_credit' => '0.0000'];
    $rows = [stmAsmLine('JE-000003', '2026-01-15', 2, '0.0000', '7000.0000'), stmAsmLine('JE-000007', '2026-02-10', 2, '0.0000', '5000.0000')];
    $page = LedgerAssembler::build($sales, $sums, $rows, 50);

    expect(array_map(static fn ($row): string => $row->runningBalance, $page['rows']))->toBe(['7000.0000', '12000.0000'])
        ->and($page['opening_balance'])->toBe('0.0000')
        ->and($page['closing_balance'])->toBe('12000.0000');
});

it('answers an empty range with the opening balance, zero totals and no row (AC-30)', function () {
    $sums = ['opening_debit' => '17000.0000', 'opening_credit' => '1500.5000', 'range_debit' => '0.0000', 'range_credit' => '0.0000', 'before_debit' => '0.0000', 'before_credit' => '0.0000'];
    $page = LedgerAssembler::build(stmAsmCash(), $sums, [], 50);

    expect($page['rows'])->toBe([])
        ->and($page['opening_balance'])->toBe('15499.5000')
        ->and($page['closing_balance'])->toBe('15499.5000')
        ->and($page['total_debit'])->toBe('0.0000')
        ->and($page['total_credit'])->toBe('0.0000')
        ->and($page['next_after_number'])->toBeNull();
});

it('derives the ledger header normal_balance from the type, never a stored label (AC-26, D-37)', function () {
    $header = LedgerAccount::of(stmAsmCash())->toArray();

    expect(array_keys($header))->toBe(['account_id', 'code', 'name', 'type', 'subtype', 'normal_balance', 'is_active', 'deleted'])
        ->and($header['normal_balance'])->toBe('debit')
        ->and(LedgerAccount::of(stmAsmChart()[9])->toArray()['normal_balance'])->toBe('credit');
});

// ---- provisional (AC-3) ---------------------------------------------------

it('is null with no period, false when every period is closed and true otherwise (AC-3)', function () {
    $closed = (object) ['status' => 'closed'];
    $soft = (object) ['status' => 'soft_closed'];
    $open = (object) ['status' => 'open'];

    expect(Provisional::of([]))->toBeNull()
        ->and(Provisional::of([$closed]))->toBeFalse()
        ->and(Provisional::of([$closed, $closed]))->toBeFalse()
        ->and(Provisional::of([$closed, $soft]))->toBeTrue()
        ->and(Provisional::of([$open]))->toBeTrue()
        ->and(Provisional::of([$closed, $open, $closed]))->toBeTrue();
});

// ---- exactness (AC-4 PHP half) --------------------------------------------

it('adds 99999999999999.9999 and 0.0001 on one account to 100000000000000.0000, in full and unrounded', function () {
    // The opening bucket holds the near-maximum amount and the movement bucket the last 0.0001.
    $sums = [stmAsmId('1100') => stmAsmSum('99999999999999.9999', '0.0000', '0.0001', '0.0000')];
    $tb = TrialBalanceAssembler::asAt(stmAsmChart(), $sums, false, false);

    expect($tb['rows'][0]->figures['debit'])->toBe('100000000000000.0000')
        ->and($tb['totals']['total_debit'])->toBe('100000000000000.0000')
        ->and($tb['totals']['total_credit'])->toBe('0.0000')
        ->and($tb['difference'])->toBe('100000000000000.0000');
});

it('sums three wide accounts under one header exactly in a balance sheet', function () {
    $chart = [
        stmAsmAccount('1000', 'Assets', 'asset', null, null, false, 0),
        stmAsmAccount('1100', 'A', 'asset', 'cash', '1000', true, 1),
        stmAsmAccount('1200', 'B', 'asset', 'cash', '1000', true, 1),
        stmAsmAccount('1300', 'C', 'asset', 'cash', '1000', true, 1),
    ];
    $wide = stmAsmSum('0.0000', '0.0000', '99999999999999.9999', '0.0000');
    $sheet = BalanceSheetAssembler::build($chart, [stmAsmId('1100') => $wide, stmAsmId('1200') => $wide, stmAsmId('1300') => $wide], true, false);

    expect(stmAsmRowsByCode($sheet['assets'])['1000'])->toBe(['balance' => '299999999999999.9997'])
        ->and($sheet['totals']['total_assets'])->toBe('299999999999999.9997')
        ->and($sheet['difference'])->toBe('299999999999999.9997');
});

it('takes a wide difference and a wide change exactly, with no exponent', function () {
    $chart = [stmAsmAccount('4100', 'Sales', 'revenue', 'sales', null, true, 0)];
    $built = ProfitAndLossAssembler::build($chart, [
        stmAsmId('4100') => [['debit' => '0.0000', 'credit' => '99999999999999.9999'], ['debit' => '99999999999999.9999', 'credit' => '0.0000']],
    ], false, true);

    expect($built['totals']['net_profit'])->toBe([
        'current' => '99999999999999.9999',
        'comparison' => '-99999999999999.9999',
        'change' => '199999999999999.9998',
    ])->and($built['totals']['net_profit']['change'])->not->toContain('E');
});

it('never produces a negative zero (AC-4)', function () {
    $z = Figures::zero();
    $driver = Figures::of('-0.0000');

    expect(Figures::text($z->negated()))->toBe('0.0000')
        ->and(Figures::text(BigDecimal::of('1.5000')->minus(BigDecimal::of('1.5000'))))->toBe('0.0000')
        ->and(Figures::text($driver))->toBe('0.0000')
        ->and(Figures::text(Figures::stored('-0.0000')))->toBe('0.0000')
        ->and(Figures::text(Figures::stored(0)))->toBe('0.0000')
        ->and(Figures::text(Figures::stored(-0.0)))->toBe('0.0000');

    [$debit, $credit] = Figures::columns($driver);

    expect(Figures::text($debit))->toBe('0.0000')->and(Figures::text($credit))->toBe('0.0000');
});

it('reads a stored sum however the driver hands it back: string, integer or double', function () {
    expect(Figures::text(Figures::stored('7000.0000')))->toBe('7000.0000')
        ->and(Figures::text(Figures::stored(7000)))->toBe('7000.0000')
        ->and(Figures::text(Figures::stored(1500.5)))->toBe('1500.5000')
        ->and(Figures::text(Figures::stored('0.1')))->toBe('0.1000');
});

it('names the stand-in\'s double sums exactly for amounts that are not exact binary fractions', function () {
    // 0.1 + 0.2 in a binary double is 0.30000000000000004: read through Amounts it is 0.3000, and added in PHP exactly.
    $sum = Figures::stored(0.1)->plus(Figures::stored(0.2));

    expect(Figures::text($sum))->toBe('0.3000');
});

it('has a stable flat trial balance row order when two accounts share a code', function () {
    $chart = [
        new ChartAccount('B', null, '1000', 'Second', AccountType::Asset, null, 0, true, true, false),
        new ChartAccount('A', null, '1000', 'First', AccountType::Asset, null, 0, true, true, false),
    ];
    $sums = ['A' => stmAsmSum('0.0000', '0.0000', '1.0000', '0.0000'), 'B' => stmAsmSum('0.0000', '0.0000', '2.0000', '0.0000')];
    $tb = TrialBalanceAssembler::asAt($chart, $sums, false, false);

    expect(array_map(static fn (TrialBalanceRow $row): string => $row->accountId, $tb['rows']))->toBe(['A', 'B']);
});
