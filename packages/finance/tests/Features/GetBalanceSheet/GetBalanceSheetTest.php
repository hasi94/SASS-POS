<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Features\GetBalanceSheet;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| GetBalanceSheet on the sample ledger (T-049 plan step D4; AC-41 to AC-47)
|--------------------------------------------------------------------------
|
| The three worked dates of AC-44 are compared **whole**: the result's
| `toArray()` against a literal. The year-end closing entry (AC-46) and the
| corrupt line (AC-43) are fixtures.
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
 * Name, type, subtype, parent code, depth and postable flag of the accounts a balance sheet shows.
 *
 * @return array<array-key, array{0: string, 1: string, 2: ?string, 3: ?string, 4: int, 5: bool}>
 */
function stmBsMeta(): array
{
    return [
        '1000' => ['Assets', 'asset', null, null, 0, false],
        '1100' => ['Cash', 'asset', 'cash', '1000', 1, true],
        '1200' => ['Inventory', 'asset', 'inventory', '1000', 1, true],
        '2000' => ['Liabilities', 'liability', null, null, 0, false],
        '2100' => ['Accounts payable', 'liability', 'payable', '2000', 1, true],
        '3000' => ['Equity', 'equity', null, null, 0, false],
        '3100' => ['Capital', 'equity', 'capital', '3000', 1, true],
        '3200' => ['Retained earnings', 'equity', 'retained_earnings', '3000', 1, true],
    ];
}

/**
 * @param  array<string, mixed>  $s
 * @param  array<array-key, string>  $balances  code => balance
 * @return list<array<string, mixed>>
 */
function stmBsRows(array $s, array $balances): array
{
    $rows = [];

    foreach ($balances as $code => $balance) {
        [$name, $type, $subtype, $parent, $depth, $postable] = stmBsMeta()[(string) $code];

        $rows[] = [
            'account_id' => $s['accounts'][(string) $code],
            'code' => (string) $code,
            'name' => $name,
            'type' => $type,
            'subtype' => $subtype,
            'parent_id' => $parent === null ? null : $s['accounts'][$parent],
            'depth' => $depth,
            'is_postable' => $postable,
            'is_active' => true,
            'deleted' => false,
            'balance' => $balance,
        ];
    }

    return $rows;
}

/**
 * @param  list<array<string, mixed>>  $assets
 * @param  list<array<string, mixed>>  $liabilities
 * @param  list<array<string, mixed>>  $equity
 * @param  array{0: string, 1: string, 2: string, 3: string}  $totals  assets, liabilities, equity, liabilities and equity
 * @return array<string, mixed>
 */
function stmBsPage(string $asAt, bool $includeZero, ?string $year, ?bool $provisional, array $assets, array $liabilities, array $equity, ?string $current, string $prior, array $totals, string $difference = '0.0000', bool $balanced = true): array
{
    return [
        'as_at' => $asAt,
        'include_zero' => $includeZero,
        'fiscal_year_id' => $year,
        'provisional' => $provisional,
        'assets' => $assets,
        'liabilities' => $liabilities,
        'equity' => $equity,
        'current_year_result' => $current,
        'prior_years_result' => $prior,
        'total_assets' => $totals[0],
        'total_liabilities' => $totals[1],
        'total_equity' => $totals[2],
        'total_liabilities_and_equity' => $totals[3],
        'difference' => $difference,
        'is_balanced' => $balanced,
    ];
}

it('carries the unclosed result into equity as at 2026-02-28, 2026-01-31 and 2027-01-15, compared whole (AC-44)', function () {
    $s = stmSampleLedger();
    $equity = stmBsRows($s, ['3000' => '10000.0000', '3100' => '10000.0000']);

    expect(stmSheet(['as_at' => '2026-02-28'], $s['viewer'])->toArray())->toBe(stmBsPage(
        '2026-02-28', false, $s['year'], true,
        stmBsRows($s, ['1000' => '17299.2500', '1100' => '16299.2500', '1200' => '1000.0000']),
        [],
        $equity,
        '7299.2500', '0.0000',
        ['17299.2500', '0.0000', '17299.2500', '17299.2500'],
    ));

    expect(stmSheet(['as_at' => '2026-01-31'], $s['viewer'])->toArray())->toBe(stmBsPage(
        '2026-01-31', false, $s['year'], false,
        stmBsRows($s, ['1000' => '16499.5000', '1100' => '15499.5000', '1200' => '1000.0000']),
        stmBsRows($s, ['2000' => '4000.0000', '2100' => '4000.0000']),
        $equity,
        '2499.5000', '0.0000',
        ['16499.5000', '4000.0000', '12499.5000', '16499.5000'],
    ));

    expect(stmSheet(['as_at' => '2027-01-15'], $s['viewer'])->toArray())->toBe(stmBsPage(
        '2027-01-15', false, null, null,
        stmBsRows($s, ['1000' => '17299.2500', '1100' => '16299.2500', '1200' => '1000.0000']),
        [],
        $equity,
        null, '7299.2500',
        ['17299.2500', '0.0000', '17299.2500', '17299.2500'],
    ));
});

it('leaves a zero balance out and shows it with include_zero, the result lines always present (AC-45)', function () {
    $s = stmSampleLedger();

    $hidden = stmSheet(['as_at' => '2026-02-28'], $s['viewer'])->toArray();
    $shown = stmSheet(['as_at' => '2026-02-28', 'include_zero' => true], $s['viewer'])->toArray();

    expect(array_map(static fn (array $row): string => $row['code'], $hidden['liabilities']))->toBe([])
        ->and($shown['liabilities'])->toBe(stmBsRows($s, ['2000' => '0.0000', '2100' => '0.0000']))
        ->and($shown['equity'])->toBe(stmBsRows($s, ['3000' => '10000.0000', '3100' => '10000.0000', '3200' => '0.0000']))
        ->and($shown['include_zero'])->toBeTrue()
        ->and($shown['total_equity'])->toBe($hidden['total_equity'])
        ->and($hidden['prior_years_result'])->toBe('0.0000');
});

it('shows the rent through the reversal and the repost, the equation holding at the four dates (AC-47)', function () {
    $s = stmSampleLedger();

    $dates = [
        // as_at => [current_year_result, rent in the trial balance (null: no row)]
        '2026-01-31' => ['2499.5000', '1500.5000'],
        '2026-02-11' => ['7299.2500', '1500.5000'],
        '2026-02-12' => ['8799.7500', null],
        '2026-02-28' => ['7299.2500', '1500.5000'],
    ];

    foreach ($dates as $date => [$result, $rent]) {
        $sheet = stmSheet(['as_at' => $date], $s['viewer'])->toArray();
        $trial = stmTrialBalance(['as_at' => $date], $s['viewer'])->toArray();
        $rows = array_values(array_filter($trial['rows'], static fn (array $row): bool => $row['code'] === '6100'));
        $zeroed = array_values(array_filter(
            stmTrialBalance(['as_at' => $date, 'include_zero' => true], $s['viewer'])->toArray()['rows'],
            static fn (array $row): bool => $row['code'] === '6100',
        ));

        expect($sheet['current_year_result'])->toBe($result, $date)
            ->and($sheet['is_balanced'])->toBeTrue($date)
            ->and($sheet['difference'])->toBe('0.0000');

        if ($rent === null) {
            expect($rows)->toBe([])->and($zeroed[0]['debit'])->toBe('0.0000')->and($zeroed[0]['credit'])->toBe('0.0000');
        } else {
            expect($rows[0]['debit'])->toBe($rent, $date);
        }
    }
});

it('shows the closing entry in retained earnings and counts nothing twice, at 2026-12-31 and 2027-01-15 (AC-46)', function () {
    $s = stmSampleLedger();

    $without = [
        stmSheet(['as_at' => '2026-12-31'], $s['viewer'])->toArray(),
        stmSheet(['as_at' => '2027-01-15'], $s['viewer'])->toArray(),
    ];

    stmYearClose($s, '2026-12-31');

    $with = [
        stmSheet(['as_at' => '2026-12-31'], $s['viewer'])->toArray(),
        stmSheet(['as_at' => '2027-01-15'], $s['viewer'])->toArray(),
    ];

    foreach ([0, 1] as $index) {
        $retained = array_values(array_filter($with[$index]['equity'], static fn (array $row): bool => $row['code'] === '3200'));
        $before = array_values(array_filter($without[$index]['equity'], static fn (array $row): bool => $row['code'] === '3200'));

        expect($retained[0]['balance'])->toBe('7299.2500')
            ->and($before)->toBe([])
            ->and($with[$index]['total_equity'])->toBe($without[$index]['total_equity'])
            ->and($with[$index]['difference'])->toBe($without[$index]['difference'])
            ->and($with[$index]['is_balanced'])->toBeTrue()
            ->and($with[$index]['total_assets'])->toBe($without[$index]['total_assets']);
    }

    // The closing entry zeroed the revenue and expense accounts it names, so no result line still holds the amount.
    expect($without[0]['current_year_result'])->toBe('7299.2500')
        ->and($with[0]['current_year_result'])->toBe('0.0000')
        ->and($with[0]['prior_years_result'])->toBe('0.0000')
        ->and($without[1]['prior_years_result'])->toBe('7299.2500')
        ->and($with[1]['prior_years_result'])->toBe('0.0000')
        ->and($with[1]['current_year_result'])->toBeNull();
});

it('reports a corrupt ledger as is_balanced false with the exact difference, writing nothing (AC-43)', function () {
    $s = stmSampleLedger();
    $before = stmState();

    stmCorruptLine($s, '2026-02-20', '1100', '100.0000', '0.0000');
    $corrupt = stmState();

    $sheet = stmSheet(['as_at' => '2026-02-28'], $s['viewer'])->toArray();
    $trial = stmTrialBalance(['as_at' => '2026-02-28'], $s['viewer'])->toArray();

    expect($sheet['is_balanced'])->toBeFalse()
        ->and($sheet['difference'])->toBe('100.0000')
        ->and($sheet['total_assets'])->toBe('17399.2500')
        ->and($sheet['total_liabilities_and_equity'])->toBe('17299.2500')
        ->and($trial['is_balanced'])->toBeFalse()
        ->and($trial['difference'])->toBe('100.0000')
        ->and(stmState())->toBe($corrupt)
        ->and($corrupt['lines'])->toBe($before['lines'] + 1);
});

it('refuses branch_id with any value as branch_filter_not_supported, after unknown keys and before the date (AC-11, AC-41)', function (array $body, FinanceRefusal $reason, string $field) {
    $s = stmSampleLedger();
    $before = stmState();

    $filled = array_map(static fn (mixed $value): mixed => $value === '@branch' ? $s['branches']['B1'] : $value, $body);
    $refused = stmRefusal(fn () => stmSheet($filled, $s['viewer']));

    expect($refused->reason)->toBe($reason)->and($refused->field)->toBe($field)->and(stmState())->toBe($before);
})->with([
    'a valid branch' => [['as_at' => '2026-02-28', 'branch_id' => '@branch'], FinanceRefusal::BranchFilterNotSupported, 'branch_id'],
    'a null branch' => [['as_at' => '2026-02-28', 'branch_id' => null], FinanceRefusal::BranchFilterNotSupported, 'branch_id'],
    'a malformed branch' => [['as_at' => '2026-02-28', 'branch_id' => 'x'], FinanceRefusal::BranchFilterNotSupported, 'branch_id'],
    'a branch before an invalid date' => [['as_at' => '2026-02-30', 'branch_id' => '@branch'], FinanceRefusal::BranchFilterNotSupported, 'branch_id'],
    'a branch before a missing date' => [['branch_id' => '@branch'], FinanceRefusal::BranchFilterNotSupported, 'branch_id'],
    'an unknown key before the branch' => [['status' => 'posted', 'branch_id' => '@branch'], FinanceRefusal::UnknownField, 'status'],
    'a missing date' => [[], FinanceRefusal::InvalidDate, 'as_at'],
    'a null date' => [['as_at' => null], FinanceRefusal::InvalidDate, 'as_at'],
    'an impossible date' => [['as_at' => '2026-02-30'], FinanceRefusal::InvalidDate, 'as_at'],
    'a date before the floor' => [['as_at' => '1999-12-31'], FinanceRefusal::InvalidDate, 'as_at'],
    'a bad include_zero after a good date' => [['as_at' => '2026-02-28', 'include_zero' => 'yes'], FinanceRefusal::Validation, 'include_zero'],
    'a bad date before a bad include_zero' => [['as_at' => 'x', 'include_zero' => 'yes'], FinanceRefusal::InvalidDate, 'as_at'],
    'a comparison date is not accepted' => [['as_at' => '2026-02-28', 'compare_at' => '2026-01-31'], FinanceRefusal::UnknownField, 'compare_at'],
]);

it('checks the key before the body is read: a malformed body is not_permitted, with no Finance statement (AC-6)', function () {
    $s = stmSampleLedger();
    $other = FinanceSeed::actor('stm-bs-none', FinancePermissions::JOURNAL_VIEW, FinancePermissions::ACCOUNTS_VIEW);
    $before = stmState();

    foreach ([$other, null, 'not-a-ulid'] as $actor) {
        $run = stmStatements(fn () => stmSheet(['bogus' => 1, 'branch_id' => 'x', 'as_at' => 'x'], $actor));

        expect($run['thrown'])->toBeInstanceOf(FinanceRefused::class)
            ->and($run['thrown']?->reason)->toBe(FinanceRefusal::NotPermitted)
            ->and($run['finance'])->toBe([])
            ->and($run['begun'])->toBeFalse();
    }

    expect(stmState())->toBe($before);
});

it('reads in four statements, with or without a fiscal year, the same after the ledger has grown (AC-16)', function () {
    $s = stmSampleLedger();

    $count = static fn (string $date): int => count(stmStatements(fn () => stmSheet(['as_at' => $date], $s['viewer']))['finance']);

    expect($count('2026-02-28'))->toBe(4)->and($count('2027-01-15'))->toBe(4);

    for ($i = 1; $i <= 30; $i++) {
        $extra = FinanceSeed::account('8'.str_pad((string) $i, 3, '0', STR_PAD_LEFT), ['name' => 'Extra '.$i, 'type' => 'asset', 'subtype' => 'cash', 'normal_balance' => 'debit']);
        stmPost('2026-02-26', $extra, $s['accounts']['4100'], '1.0000');
        stmPost('2026-02-27', $extra, $s['accounts']['4100'], '2.0000');
    }

    expect($count('2026-02-28'))->toBe(4)->and($count('2027-01-15'))->toBe(4)
        ->and(stmSheet(['as_at' => '2026-02-28'], $s['viewer'])->toArray()['is_balanced'])->toBeTrue();
});

it('returns the same bytes twice, writes nothing and opens no transaction (AC-5, AC-53)', function () {
    $s = stmSampleLedger();
    $before = stmState();

    $first = json_encode(stmSheet(['as_at' => '2026-02-28', 'include_zero' => true], $s['viewer'])->toArray());
    $run = stmStatements(fn () => stmSheet(['as_at' => '2026-02-28', 'include_zero' => true], $s['viewer']));
    $second = json_encode(stmSheet(['as_at' => '2026-02-28', 'include_zero' => true], $s['viewer'])->toArray());

    expect($first)->toBe($second)
        ->and($run['thrown'])->toBeNull()
        ->and($run['begun'])->toBeFalse()
        ->and(stmState())->toBe($before);
});

it('keeps every figure when an account with lines is deactivated, and flags a soft-deleted one (AC-14)', function () {
    $s = stmSampleLedger();
    $reference = stmSheet(['as_at' => '2026-02-28'], $s['viewer'])->toArray();

    FinanceSeed::connection()->table('accounts')->where('id', $s['accounts']['1200'])->update(['is_active' => false]);
    $inactive = stmSheet(['as_at' => '2026-02-28'], $s['viewer'])->toArray();

    FinanceSeed::connection()->table('accounts')->where('id', $s['accounts']['1200'])->update(['deleted_at' => FinanceSeed::NOW]);
    $deleted = stmSheet(['as_at' => '2026-02-28'], $s['viewer'])->toArray();

    expect($inactive['total_assets'])->toBe($reference['total_assets'])
        ->and($inactive['assets'][2]['is_active'])->toBeFalse()
        ->and($inactive['assets'][2]['balance'])->toBe('1000.0000')
        ->and($deleted['assets'][2]['deleted'])->toBeTrue()
        ->and($deleted['total_assets'])->toBe($reference['total_assets']);
});

it('moves a re-parented account with its history under its new header (AC-13)', function () {
    $s = stmSampleLedger();

    $stock = FinanceSeed::header('1300', ['name' => 'Stock', 'type' => 'asset', 'normal_balance' => 'debit', 'parent_id' => $s['accounts']['1000']]);
    FinanceSeed::connection()->table('accounts')->where('id', $s['accounts']['1200'])->update(['parent_id' => $stock, 'depth' => 2]);

    $assets = stmSheet(['as_at' => '2026-02-28'], $s['viewer'])->toArray()['assets'];

    expect(array_map(static fn (array $row): string => $row['code'], $assets))->toBe(['1000', '1100', '1300', '1200'])
        ->and($assets[3]['parent_id'])->toBe($stock)
        ->and($assets[3]['depth'])->toBe(2)
        ->and($assets[3]['balance'])->toBe('1000.0000')
        ->and($assets[2]['balance'])->toBe('1000.0000')
        ->and($assets[0]['balance'])->toBe('17299.2500');
});

it('returns an overdrawn cash account negative, in assets, and the equation still holds (AC-12)', function () {
    $s = stmSampleLedger();

    stmPost('2026-02-26', $s['accounts']['6200'], $s['accounts']['1100'], '20000.0000');

    $sheet = stmSheet(['as_at' => '2026-02-28'], $s['viewer'])->toArray();
    $cash = array_values(array_filter($sheet['assets'], static fn (array $row): bool => $row['code'] === '1100'))[0];

    expect($cash['balance'])->toBe('-3700.7500')
        ->and($sheet['total_assets'])->toBe('-2700.7500')
        ->and($sheet['is_balanced'])->toBeTrue();
});

it('keeps the response keys fixed, the result lines outside the equity list (AC-42, AC-56, D-35)', function () {
    $s = stmSampleLedger();

    $sheet = stmSheet(['as_at' => '2026-02-28'], $s['viewer'])->toArray();

    expect(array_keys($sheet))->toBe([
        'as_at', 'include_zero', 'fiscal_year_id', 'provisional', 'assets', 'liabilities', 'equity',
        'current_year_result', 'prior_years_result', 'total_assets', 'total_liabilities', 'total_equity',
        'total_liabilities_and_equity', 'difference', 'is_balanced',
    ])->and(array_keys($sheet['assets'][0]))->toBe([
        'account_id', 'code', 'name', 'type', 'subtype', 'parent_id', 'depth', 'is_postable', 'is_active', 'deleted', 'balance',
    ])->and(array_key_exists('branch_id', $sheet))->toBeFalse();

    foreach ($sheet['equity'] as $row) {
        expect(in_array($row['code'], ['3000', '3100', '3200'], true))->toBeTrue();
    }
});

it('shows each postable asset at the debit minus credit of its trial balance row at the same date (AC-49)', function () {
    $s = stmSampleLedger();

    $sheet = stmSheet(['as_at' => '2026-02-28'], $s['viewer'])->toArray();
    $trial = stmTrialBalance(['as_at' => '2026-02-28'], $s['viewer'])->toArray();
    $net = [];

    foreach ($trial['rows'] as $row) {
        $net[$row['code']] = bcsub($row['debit'], $row['credit'], 4);
    }

    foreach ($sheet['assets'] as $row) {
        if ($row['is_postable']) {
            expect($row['balance'])->toBe($net[$row['code']], $row['code']);
        }
    }
});
