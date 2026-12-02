<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Features\GetTrialBalance;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Journal\StatementReads;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Support\TenantConnection;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| GetTrialBalance on the sample ledger (T-049 plan step D1; AC-1 to AC-11,
| AC-14 to AC-23, AC-56)
|--------------------------------------------------------------------------
|
| Every worked example of the spec is compared **whole**: the result's
| `toArray()` against a literal, so a missing, extra or reordered key is a
| failure. The sample ledger is the spec's: ten entries, JE-000005 reversed by
| JE-000008, P01 closed, P02 open, two branches.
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
 * Name, type and subtype of the postable accounts of the sample chart, by code.
 *
 * @return array<array-key, array{0: string, 1: string, 2: string}>
 */
function stmTbMeta(): array
{
    return [
        '1100' => ['Cash', 'asset', 'cash'],
        '1200' => ['Inventory', 'asset', 'inventory'],
        '2100' => ['Accounts payable', 'liability', 'payable'],
        '3100' => ['Capital', 'equity', 'capital'],
        '3200' => ['Retained earnings', 'equity', 'retained_earnings'],
        '4100' => ['Sales', 'revenue', 'sales'],
        '5000' => ['Cost of goods sold', 'expense', 'cogs'],
        '6100' => ['Rent', 'expense', 'operating_expense'],
        '6200' => ['Fuel', 'expense', 'operating_expense'],
    ];
}

/**
 * @param  array<string, mixed>  $s
 * @param  array<string, string>  $figures  the mode's figure keys in order
 * @return array<string, mixed>
 */
function stmTbRow(array $s, string $code, array $figures, bool $active = true, bool $deleted = false): array
{
    [$name, $type, $subtype] = stmTbMeta()[$code];

    return [
        'account_id' => $s['accounts'][$code],
        'code' => $code,
        'name' => $name,
        'type' => $type,
        'subtype' => $subtype,
        'is_active' => $active,
        'deleted' => $deleted,
        ...$figures,
    ];
}

/**
 * @param  array<string, mixed>  $s
 * @param  array<array-key, array{0: string, 1: string}>  $byCode  code => [debit, credit]
 * @return list<array<string, mixed>>
 */
function stmTbAsAtRows(array $s, array $byCode): array
{
    $rows = [];

    foreach ($byCode as $code => [$debit, $credit]) {
        $rows[] = stmTbRow($s, (string) $code, ['debit' => $debit, 'credit' => $credit]);
    }

    return $rows;
}

/**
 * @param  array<string, mixed>  $s
 * @param  array<array-key, array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string}>  $byCode  code => the six period figures
 * @return list<array<string, mixed>>
 */
function stmTbPeriodRows(array $s, array $byCode): array
{
    $rows = [];

    foreach ($byCode as $code => $f) {
        $rows[] = stmTbRow($s, (string) $code, [
            'opening_debit' => $f[0], 'opening_credit' => $f[1], 'movement_debit' => $f[2],
            'movement_credit' => $f[3], 'closing_debit' => $f[4], 'closing_credit' => $f[5],
        ]);
    }

    return $rows;
}

/**
 * @param  list<array<string, mixed>>  $rows
 * @return array<string, mixed>
 */
function stmTbAsAt(string $asAt, array $rows, string $debit, string $credit, ?bool $provisional, ?bool $balanced = true, ?string $branch = null, bool $includeZero = false, ?string $difference = null): array
{
    return [
        'as_at' => $asAt,
        'from' => null,
        'to' => null,
        'branch_id' => $branch,
        'include_zero' => $includeZero,
        'paged' => false,
        'provisional' => $provisional,
        'rows' => $rows,
        'total_debit' => $debit,
        'total_credit' => $credit,
        'difference' => $difference ?? '0.0000',
        'is_balanced' => $balanced,
    ];
}

const STM_TB_FEBRUARY_ASAT = [
    '1100' => ['16299.2500', '0.0000'],
    '1200' => ['1000.0000', '0.0000'],
    '3100' => ['0.0000', '10000.0000'],
    '4100' => ['0.0000', '12000.0000'],
    '5000' => ['3000.0000', '0.0000'],
    '6100' => ['1500.5000', '0.0000'],
    '6200' => ['200.2500', '0.0000'],
];

it('answers the position as at 2026-02-28 exactly as AC-18 lists it, compared whole', function () {
    $s = stmSampleLedger();

    $result = stmTrialBalance(['as_at' => '2026-02-28'], $s['viewer'])->toArray();

    expect($result)->toBe(stmTbAsAt('2026-02-28', stmTbAsAtRows($s, STM_TB_FEBRUARY_ASAT), '22000.0000', '22000.0000', true));
});

it('lists every live postable account with include_zero, 2100 and 3200 at 0.0000 both sides (AC-18)', function () {
    $s = stmSampleLedger();

    $rows = stmTbAsAtRows($s, [
        '1100' => ['16299.2500', '0.0000'],
        '1200' => ['1000.0000', '0.0000'],
        '2100' => ['0.0000', '0.0000'],
        '3100' => ['0.0000', '10000.0000'],
        '3200' => ['0.0000', '0.0000'],
        '4100' => ['0.0000', '12000.0000'],
        '5000' => ['3000.0000', '0.0000'],
        '6100' => ['1500.5000', '0.0000'],
        '6200' => ['200.2500', '0.0000'],
    ]);

    expect(stmTrialBalance(['as_at' => '2026-02-28', 'include_zero' => true], $s['viewer'])->toArray())
        ->toBe(stmTbAsAt('2026-02-28', $rows, '22000.0000', '22000.0000', true, true, null, true));
});

it('answers the position as at 2026-01-31, with 2100 credit 4000.0000 and no 6200, JE-000005 counted once (AC-1, AC-19)', function () {
    $s = stmSampleLedger();

    $rows = stmTbAsAtRows($s, [
        '1100' => ['15499.5000', '0.0000'],
        '1200' => ['1000.0000', '0.0000'],
        '2100' => ['0.0000', '4000.0000'],
        '3100' => ['0.0000', '10000.0000'],
        '4100' => ['0.0000', '7000.0000'],
        '5000' => ['3000.0000', '0.0000'],
        '6100' => ['1500.5000', '0.0000'],
    ]);

    expect(stmTrialBalance(['as_at' => '2026-01-31'], $s['viewer'])->toArray())
        ->toBe(stmTbAsAt('2026-01-31', $rows, '21000.0000', '21000.0000', false));
});

it('answers February as a period with opening, gross movement and closing, compared whole (AC-20, AC-22)', function () {
    $s = stmSampleLedger();

    $rows = stmTbPeriodRows($s, [
        '1100' => ['15499.5000', '0.0000', '6500.5000', '5700.7500', '16299.2500', '0.0000'],
        '1200' => ['1000.0000', '0.0000', '0.0000', '0.0000', '1000.0000', '0.0000'],
        '2100' => ['0.0000', '4000.0000', '4000.0000', '0.0000', '0.0000', '0.0000'],
        '3100' => ['0.0000', '10000.0000', '0.0000', '0.0000', '0.0000', '10000.0000'],
        '4100' => ['0.0000', '7000.0000', '0.0000', '5000.0000', '0.0000', '12000.0000'],
        '5000' => ['3000.0000', '0.0000', '0.0000', '0.0000', '3000.0000', '0.0000'],
        '6100' => ['1500.5000', '0.0000', '1500.5000', '1500.5000', '1500.5000', '0.0000'],
        '6200' => ['0.0000', '0.0000', '200.2500', '0.0000', '200.2500', '0.0000'],
    ]);

    expect(stmTrialBalance(['from' => '2026-02-01', 'to' => '2026-02-28'], $s['viewer'])->toArray())->toBe([
        'as_at' => null,
        'from' => '2026-02-01',
        'to' => '2026-02-28',
        'branch_id' => null,
        'include_zero' => false,
        'paged' => false,
        'provisional' => true,
        'rows' => $rows,
        'total_opening_debit' => '21000.0000',
        'total_opening_credit' => '21000.0000',
        'total_movement_debit' => '12201.2500',
        'total_movement_credit' => '12201.2500',
        'total_closing_debit' => '22000.0000',
        'total_closing_credit' => '22000.0000',
        'difference' => '0.0000',
        'is_balanced' => true,
    ]);
});

it('shows a reversed entry and its reversal as gross movement, each in the period of its date (AC-22)', function () {
    $s = stmSampleLedger();

    $january = stmTrialBalance(['from' => '2026-01-01', 'to' => '2026-01-31'], $s['viewer'])->toArray();
    $rent = array_values(array_filter($january['rows'], static fn (array $row): bool => $row['code'] === '6100'))[0];

    expect($rent['movement_debit'])->toBe('1500.5000')
        ->and($rent['movement_credit'])->toBe('0.0000')
        ->and($january['provisional'])->toBeFalse()
        ->and($january['total_opening_debit'])->toBe('0.0000')
        ->and($january['total_closing_debit'])->toBe('21000.0000')
        ->and($january['is_balanced'])->toBeTrue();
});

it('filters by branch and leaves is_balanced null, B1 as at 2026-02-28 being one row (AC-10, AC-11)', function () {
    $s = stmSampleLedger();
    $b1 = $s['branches']['B1'];

    $expected = stmTbAsAt('2026-02-28', stmTbAsAtRows($s, ['6100' => ['1500.5000', '0.0000']]), '1500.5000', '0.0000', true, null, $b1, false, '1500.5000');

    expect(stmTrialBalance(['as_at' => '2026-02-28', 'branch_id' => strtolower($b1)], $s['viewer'])->toArray())->toBe($expected);
});

it('leaves is_balanced null for a branch period report and counts a line by its own branch (AC-11)', function () {
    $s = stmSampleLedger();

    $result = stmTrialBalance(['from' => '2026-02-01', 'to' => '2026-02-28', 'branch_id' => $s['branches']['B2']], $s['viewer'])->toArray();

    expect(array_map(static fn (array $row): string => $row['code'], $result['rows']))->toBe(['6200'])
        ->and($result['total_closing_debit'])->toBe('200.2500')
        ->and($result['difference'])->toBe('200.2500')
        ->and($result['is_balanced'])->toBeNull();
});

it('answers a well-formed branch that names no line with an empty report, not a refusal (AC-10, D-9)', function () {
    $s = stmSampleLedger();

    $result = stmTrialBalance(['as_at' => '2026-02-28', 'branch_id' => '01J8Z9X3K4M5N6P7Q8R9S0T1V2'], $s['viewer'])->toArray();

    expect($result['rows'])->toBe([])
        ->and($result['total_debit'])->toBe('0.0000')
        ->and($result['is_balanced'])->toBeNull();
});

it('counts every non-draft entry once, whatever its date, and never a draft (AC-1, AC-2)', function () {
    $s = stmSampleLedger();
    $reference = stmTrialBalance(['as_at' => '2026-02-28'], $s['viewer'])->toArray();

    stmDraft($s, '2026-02-15', '6200', '1100', '999.0000');

    expect(stmTrialBalance(['as_at' => '2026-02-28'], $s['viewer'])->toArray())->toBe($reference)
        ->and(stmTrialBalance(['as_at' => '2026-01-14'], $s['viewer'])->toArray()['total_debit'])->toBe('14000.0000');
});

it('sets provisional false, true and null from the periods the window touches (AC-3)', function () {
    $s = stmSampleLedger();
    $provisional = static fn (array $body): ?bool => stmTrialBalance($body, $s['viewer'])->toArray()['provisional'];

    expect($provisional(['as_at' => '2026-01-31']))->toBeFalse()
        ->and($provisional(['as_at' => '2026-02-28']))->toBeTrue()
        ->and($provisional(['from' => '2026-01-01', 'to' => '2026-01-31']))->toBeFalse()
        ->and($provisional(['from' => '2026-02-01', 'to' => '2026-02-28']))->toBeTrue()
        ->and($provisional(['from' => '2026-01-01', 'to' => '2026-02-28']))->toBeTrue()
        ->and($provisional(['as_at' => '2027-01-15']))->toBeNull();
});

it('keeps every figure when an account with lines is deactivated, and still lists it (AC-14)', function () {
    $s = stmSampleLedger();
    $reference = stmTrialBalance(['as_at' => '2026-02-28'], $s['viewer'])->toArray();

    FinanceSeed::connection()->table('accounts')->where('id', $s['accounts']['6200'])->update(['is_active' => false]);

    $after = stmTrialBalance(['as_at' => '2026-02-28'], $s['viewer'])->toArray();
    $fuel = array_values(array_filter($after['rows'], static fn (array $row): bool => $row['code'] === '6200'))[0];

    expect($fuel['is_active'])->toBeFalse()
        ->and($fuel['debit'])->toBe('200.2500')
        ->and($after['total_debit'])->toBe($reference['total_debit'])
        ->and($after['total_credit'])->toBe($reference['total_credit'])
        ->and(array_map(static fn (array $row): string => $row['debit'].'/'.$row['credit'], $after['rows']))
        ->toBe(array_map(static fn (array $row): string => $row['debit'].'/'.$row['credit'], $reference['rows']));
});

it('lists a soft-deleted account that carries lines, flagged, and never one without a line (AC-14, D-32)', function () {
    $s = stmSampleLedger();
    $now = FinanceSeed::NOW;

    FinanceSeed::connection()->table('accounts')->where('id', $s['accounts']['6200'])->update(['deleted_at' => $now]);
    FinanceSeed::connection()->table('accounts')->where('id', $s['accounts']['3200'])->update(['deleted_at' => $now]);

    foreach ([false, true] as $includeZero) {
        $rows = stmTrialBalance(['as_at' => '2026-02-28', 'include_zero' => $includeZero], $s['viewer'])->toArray()['rows'];
        $codes = array_map(static fn (array $row): string => $row['code'], $rows);
        $fuel = array_values(array_filter($rows, static fn (array $row): bool => $row['code'] === '6200'))[0];

        expect(in_array('6200', $codes, true))->toBeTrue()
            ->and($fuel['deleted'])->toBeTrue()
            ->and($fuel['debit'])->toBe('200.2500')
            ->and(in_array('3200', $codes, true))->toBeFalse();
    }
});

it('refuses the mode faults as validation, naming the field AC-17 fixes', function (array $body, string $field) {
    $s = stmSampleLedger();
    $before = stmState();

    $refused = stmRefusal(fn () => stmTrialBalance($body, $s['viewer']));

    expect($refused->reason)->toBe(FinanceRefusal::Validation)
        ->and($refused->field)->toBe($field)
        ->and(stmState())->toBe($before);
})->with([
    'neither mode' => [[], 'as_at'],
    'neither mode, only options' => [['include_zero' => true], 'as_at'],
    'as_at with from' => [['as_at' => '2026-02-28', 'from' => '2026-02-01'], 'from'],
    'as_at with to' => [['as_at' => '2026-02-28', 'to' => '2026-02-28'], 'to'],
    'as_at with both' => [['as_at' => '2026-02-28', 'from' => '2026-02-01', 'to' => '2026-02-28'], 'from'],
    'from alone' => [['from' => '2026-02-01'], 'to'],
    'to alone' => [['to' => '2026-02-28'], 'from'],
    'as_at null with from' => [['as_at' => null, 'from' => '2026-02-01'], 'from'],
]);

it('refuses an unknown key before the mode, and a bad date after it, as unknown_field and invalid_date (AC-8, AC-9)', function () {
    $s = stmSampleLedger();

    $unknown = stmRefusal(fn () => stmTrialBalance(['status' => 'posted', 'currency' => 'LKR'], $s['viewer']));
    $badDate = stmRefusal(fn () => stmTrialBalance(['as_at' => '2026-02-30'], $s['viewer']));
    $nullDate = stmRefusal(fn () => stmTrialBalance(['as_at' => null], $s['viewer']));

    expect($unknown->reason)->toBe(FinanceRefusal::UnknownField)
        ->and($unknown->field)->toBe('status')
        ->and($unknown->context)->toBe(['fields' => ['status', 'currency']])
        ->and($badDate->reason)->toBe(FinanceRefusal::InvalidDate)
        ->and($badDate->field)->toBe('as_at')
        ->and($nullDate->reason)->toBe(FinanceRefusal::InvalidDate);
});

it('judges its checks in the AC-7 order, each earlier fault beating the next', function (array $body, FinanceRefusal $reason, string $field) {
    $s = stmSampleLedger();

    $refused = stmRefusal(fn () => stmTrialBalance($body, $s['viewer']));

    expect($refused->reason)->toBe($reason)->and($refused->field)->toBe($field);
})->with([
    'unknown key over a mode fault' => [['bogus' => 1], FinanceRefusal::UnknownField, 'bogus'],
    'a mode fault over a bad date' => [['as_at' => 'x', 'from' => 'y'], FinanceRefusal::Validation, 'from'],
    'a bad from over a bad to' => [['from' => 'x', 'to' => 'y'], FinanceRefusal::InvalidDate, 'from'],
    'a bad to over an invalid range' => [['from' => '2026-02-28', 'to' => 'y'], FinanceRefusal::InvalidDate, 'to'],
    'an invalid range over a bad branch' => [['from' => '2026-03-01', 'to' => '2026-02-01', 'branch_id' => 'x'], FinanceRefusal::InvalidRange, 'from'],
    'a too large range over a bad branch' => [['from' => '2000-01-01', 'to' => '2020-01-01', 'branch_id' => 'x'], FinanceRefusal::RangeTooLarge, 'to'],
    'a bad date over a bad branch' => [['as_at' => 'x', 'branch_id' => 'x', 'include_zero' => 'x'], FinanceRefusal::InvalidDate, 'as_at'],
    'a bad branch over a bad include_zero' => [['as_at' => '2026-02-28', 'branch_id' => 'x', 'include_zero' => 'x'], FinanceRefusal::InvalidBranch, 'branch_id'],
    'a bad include_zero last' => [['as_at' => '2026-02-28', 'include_zero' => 'x'], FinanceRefusal::Validation, 'include_zero'],
]);

it('refuses a range over 3660 days with the counts as context, writing nothing (AC-9)', function () {
    $s = stmSampleLedger();
    $before = stmState();

    $refused = stmRefusal(fn () => stmTrialBalance(['from' => '2000-01-01', 'to' => '2020-01-01'], $s['viewer']));

    expect($refused->reason)->toBe(FinanceRefusal::RangeTooLarge)
        ->and($refused->context)->toBe(['days' => 7306, 'max' => 3660])
        ->and(stmState())->toBe($before);
});

it('checks the key before the body is read: a malformed body is not_permitted, with no Finance statement (AC-6)', function () {
    $s = stmSampleLedger();
    $other = FinanceSeed::actor('stm-journal-only', FinancePermissions::JOURNAL_VIEW, FinancePermissions::ACCOUNTS_VIEW);
    $before = stmState();

    foreach ([$other, null, 'not-a-ulid', strtoupper((string) Str::ulid())] as $actor) {
        $run = stmStatements(fn () => stmTrialBalance(['bogus' => 1, 'as_at' => 'x'], $actor));

        expect($run['thrown'])->toBeInstanceOf(FinanceRefused::class)
            ->and($run['thrown']?->reason)->toBe(FinanceRefusal::NotPermitted)
            ->and($run['finance'])->toBe([])
            ->and($run['begun'])->toBeFalse();
    }

    expect(stmState())->toBe($before);
});

it('reads in a constant number of statements, whatever the number of accounts and entries (AC-16, AC-23)', function () {
    $s = stmSampleLedger();

    $count = static fn (array $body): int => count(stmStatements(fn () => stmTrialBalance($body, $s['viewer']))['finance']);

    expect($count(['as_at' => '2026-02-28']))->toBe(3)
        ->and($count(['from' => '2026-02-01', 'to' => '2026-02-28']))->toBe(3)
        ->and($count(['as_at' => '2026-02-28', 'branch_id' => $s['branches']['B1'], 'include_zero' => true]))->toBe(3);

    $cash = $s['accounts']['1100'];

    for ($i = 1; $i <= 40; $i++) {
        $extra = FinanceSeed::account('9'.str_pad((string) $i, 3, '0', STR_PAD_LEFT), ['name' => 'Extra '.$i, 'type' => 'expense', 'subtype' => 'operating_expense', 'normal_balance' => 'debit']);

        if ($i <= 30) {
            stmPost('2026-02-26', $extra, $cash, '1.0000');
            stmPost('2026-02-27', $extra, $cash, '2.0000');
        }
    }

    $result = stmTrialBalance(['as_at' => '2026-02-28'], $s['viewer'])->toArray();

    expect($count(['as_at' => '2026-02-28']))->toBe(3)
        ->and($count(['from' => '2026-02-01', 'to' => '2026-02-28']))->toBe(3)
        ->and(count($result['rows']))->toBe(7 + 30)
        ->and($result['paged'])->toBeFalse()
        ->and($result['is_balanced'])->toBeTrue()
        ->and($result['total_debit'])->toBe($result['total_credit']);
});

it('returns the same bytes twice on an unchanged ledger and writes nothing and opens no transaction (AC-5, AC-53)', function () {
    $s = stmSampleLedger();
    $before = stmState();

    $first = json_encode(stmTrialBalance(['as_at' => '2026-02-28', 'include_zero' => true], $s['viewer'])->toArray());
    $run = stmStatements(fn () => stmTrialBalance(['as_at' => '2026-02-28', 'include_zero' => true], $s['viewer']));
    $second = json_encode(stmTrialBalance(['as_at' => '2026-02-28', 'include_zero' => true], $s['viewer'])->toArray());

    expect($first)->toBe($second)
        ->and($run['thrown'])->toBeNull()
        ->and($run['begun'])->toBeFalse()
        ->and(stmState())->toBe($before);
});

it('keeps the as-at and period response keys fixed, each mode\'s row and total keys apart (AC-56)', function () {
    $s = stmSampleLedger();

    $asAt = stmTrialBalance(['as_at' => '2026-02-28'], $s['viewer'])->toArray();
    $period = stmTrialBalance(['from' => '2026-02-01', 'to' => '2026-02-28'], $s['viewer'])->toArray();

    expect(array_keys($asAt))->toBe(['as_at', 'from', 'to', 'branch_id', 'include_zero', 'paged', 'provisional', 'rows', 'total_debit', 'total_credit', 'difference', 'is_balanced'])
        ->and(array_keys($period))->toBe([
            'as_at', 'from', 'to', 'branch_id', 'include_zero', 'paged', 'provisional', 'rows',
            'total_opening_debit', 'total_opening_credit', 'total_movement_debit', 'total_movement_credit', 'total_closing_debit', 'total_closing_credit',
            'difference', 'is_balanced',
        ])
        ->and(array_keys($asAt['rows'][0]))->toBe(['account_id', 'code', 'name', 'type', 'subtype', 'is_active', 'deleted', 'debit', 'credit'])
        ->and(array_keys($period['rows'][0]))->toBe([
            'account_id', 'code', 'name', 'type', 'subtype', 'is_active', 'deleted',
            'opening_debit', 'opening_credit', 'movement_debit', 'movement_credit', 'closing_debit', 'closing_credit',
        ]);
});

it('reads the journal before the chart, so an account committed between the two reads is placed, not dropped (SP-1, M11)', function () {
    $s = stmSampleLedger();
    $cash = $s['accounts']['1100'];

    // A reads class that, just before its journal statement, commits a new account with a posting on it. Read in
    // this order the new account is in the journal read and the chart read that follows it; with the chart read
    // first its row would be missing and the totals would disagree.
    $racing = new class(app(TenantConnection::class), $cash) extends StatementReads
    {
        public function __construct(TenantConnection $tenant, private readonly string $cash)
        {
            parent::__construct($tenant);
        }

        public function positionSumsUnlocked(?string $split, string $upTo, ?string $branchId): array
        {
            $account = FinanceSeed::account('6300', ['name' => 'Late', 'type' => 'expense', 'subtype' => 'operating_expense', 'normal_balance' => 'debit']);
            stmPost('2026-02-26', $account, $this->cash, '10.0000');

            return parent::positionSumsUnlocked($split, $upTo, $branchId);
        }
    };

    app()->instance(StatementReads::class, $racing);

    $result = stmTrialBalance(['as_at' => '2026-02-28'], $s['viewer'])->toArray();
    $codes = array_map(static fn (array $row): string => $row['code'], $result['rows']);

    expect($codes)->toContain('6300')
        ->and($result['total_debit'])->toBe('22000.0000')
        ->and($result['total_credit'])->toBe('22000.0000')
        ->and($result['is_balanced'])->toBeTrue();
});
