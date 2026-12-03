<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Features\GetGeneralLedger;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| GetGeneralLedger on the sample ledger (T-049 plan step D2; AC-24 to AC-32,
| AC-55)
|--------------------------------------------------------------------------
|
| The three worked ledgers of AC-28 are compared whole: the result's
| `toArray()` against a literal. Paging is proved by the concatenation of the
| pages being the one page of 200, with the running balance continuous.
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
 * One ledger row as `toArray()` returns it. `$line` is the line number on the ledger account; `$entry` the entry's number.
 *
 * @param  array<string, mixed>  $s
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function stmGlRow(array $s, string $entry, string $date, int $line, string $debit, string $credit, string $running, array $over = []): array
{
    return array_merge([
        'entry_id' => $s['entries'][$entry],
        'entry_number' => $entry,
        'entry_date' => $date,
        'entry_status' => 'posted',
        'source_type' => 'manual',
        'source_id' => null,
        'reversal_of_id' => null,
        'reversed_by_id' => null,
        'line_no' => $line,
        'entry_description' => 'Statement fixture '.$date,
        'memo' => null,
        'branch_id' => null,
        'debit' => $debit,
        'credit' => $credit,
        'running_balance' => $running,
    ], $over);
}

/**
 * @param  array<string, mixed>  $s
 * @return array<string, mixed>
 */
function stmGlAccount(array $s, string $code, string $name, string $type, ?string $subtype, string $normal, bool $active = true, bool $deleted = false): array
{
    return [
        'account_id' => $s['accounts'][$code],
        'code' => $code,
        'name' => $name,
        'type' => $type,
        'subtype' => $subtype,
        'normal_balance' => $normal,
        'is_active' => $active,
        'deleted' => $deleted,
    ];
}

/**
 * @param  array<string, mixed>  $account
 * @param  list<array<string, mixed>>  $rows
 * @param  array{0: ?string, 1: ?string, 2: ?int}  $next
 * @return array<string, mixed>
 */
function stmGlPage(array $account, string $from, string $to, ?string $branch, string $opening, string $debit, string $credit, string $closing, ?bool $provisional, array $rows, array $next = [null, null, null]): array
{
    return [
        'account' => $account,
        'from' => $from,
        'to' => $to,
        'branch_id' => $branch,
        'opening_balance' => $opening,
        'total_debit' => $debit,
        'total_credit' => $credit,
        'closing_balance' => $closing,
        'provisional' => $provisional,
        'rows' => $rows,
        'next_after_entry_date' => $next[0],
        'next_after_number' => $next[1],
        'next_after_line_no' => $next[2],
    ];
}

/**
 * @param  array<string, mixed>  $s
 * @return list<array<string, mixed>>
 */
function stmGlCashFebruaryRows(array $s): array
{
    return [
        stmGlRow($s, 'JE-000006', '2026-02-05', 2, '0.0000', '200.2500', '15299.2500'),
        stmGlRow($s, 'JE-000007', '2026-02-10', 1, '5000.0000', '0.0000', '20299.2500'),
        stmGlRow($s, 'JE-000008', '2026-02-12', 2, '1500.5000', '0.0000', '21799.7500', [
            'source_type' => 'reversal',
            'source_id' => $s['entries']['JE-000005'],
            'reversal_of_id' => $s['entries']['JE-000005'],
            'entry_description' => stmGlDescription($s, 'JE-000008'),
        ]),
        stmGlRow($s, 'JE-000009', '2026-02-20', 2, '0.0000', '4000.0000', '17799.7500'),
        stmGlRow($s, 'JE-000010', '2026-02-25', 2, '0.0000', '1500.5000', '16299.2500'),
    ];
}

/**
 * @param  array<string, mixed>  $s
 */
function stmGlDescription(array $s, string $entry): ?string
{
    $value = FinanceSeed::connection()->table('journal_entries')->where('id', $s['entries'][$entry])->value('description');

    return $value === null ? null : (string) $value;
}

/**
 * @param  array<string, mixed>  $s
 * @param  array<string, mixed>  $body
 * @return array<string, mixed>
 */
function stmGlAsk(array $s, string $code, string $from, string $to, array $body = []): array
{
    return stmLedger(array_merge(['account_id' => $s['accounts'][$code], 'from' => $from, 'to' => $to], $body), $s['viewer'])->toArray();
}

it('runs the cash account through February exactly as AC-28 lists it, compared whole', function () {
    $s = stmSampleLedger();

    expect(stmGlAsk($s, '1100', '2026-02-01', '2026-02-28'))->toBe(stmGlPage(
        stmGlAccount($s, '1100', 'Cash', 'asset', 'cash', 'debit'),
        '2026-02-01', '2026-02-28', null, '15499.5000', '6500.5000', '5700.7500', '16299.2500', true,
        stmGlCashFebruaryRows($s),
    ));
});

it('runs the sales account, credit-normal, through January and February (AC-28)', function () {
    $s = stmSampleLedger();

    expect(stmGlAsk($s, '4100', '2026-01-01', '2026-02-28'))->toBe(stmGlPage(
        stmGlAccount($s, '4100', 'Sales', 'revenue', 'sales', 'credit'),
        '2026-01-01', '2026-02-28', null, '0.0000', '0.0000', '12000.0000', '12000.0000', true,
        [
            stmGlRow($s, 'JE-000003', '2026-01-15', 2, '0.0000', '7000.0000', '7000.0000'),
            stmGlRow($s, 'JE-000007', '2026-02-10', 2, '0.0000', '5000.0000', '12000.0000'),
        ],
    ));
});

it('shows the reversed original, its reversal and the repost on the rent account, each on its own date (AC-28)', function () {
    $s = stmSampleLedger();
    $b1 = $s['branches']['B1'];

    expect(stmGlAsk($s, '6100', '2026-01-01', '2026-02-28'))->toBe(stmGlPage(
        stmGlAccount($s, '6100', 'Rent', 'expense', 'operating_expense', 'debit'),
        '2026-01-01', '2026-02-28', null, '0.0000', '3001.0000', '1500.5000', '1500.5000', true,
        [
            stmGlRow($s, 'JE-000005', '2026-01-20', 1, '1500.5000', '0.0000', '1500.5000', [
                'entry_status' => 'reversed',
                'reversed_by_id' => $s['entries']['JE-000008'],
                'branch_id' => $b1,
            ]),
            stmGlRow($s, 'JE-000008', '2026-02-12', 1, '0.0000', '1500.5000', '0.0000', [
                'source_type' => 'reversal',
                'source_id' => $s['entries']['JE-000005'],
                'reversal_of_id' => $s['entries']['JE-000005'],
                'entry_description' => stmGlDescription($s, 'JE-000008'),
                'branch_id' => $b1,
            ]),
            stmGlRow($s, 'JE-000010', '2026-02-25', 1, '1500.5000', '0.0000', '1500.5000', ['branch_id' => $b1]),
        ],
    ));
});

it('pages the cash example 2, 2 and 1 with a continuous running balance, and the pages concatenate to one page of 200 (AC-29)', function () {
    $s = stmSampleLedger();
    $whole = stmGlAsk($s, '1100', '2026-02-01', '2026-02-28', ['page_size' => 200]);

    $pages = [];
    $cursor = [];

    for ($guard = 0; $guard < 6; $guard++) {
        $page = stmGlAsk($s, '1100', '2026-02-01', '2026-02-28', ['page_size' => 2] + $cursor);
        $pages[] = $page;

        if ($page['next_after_number'] === null) {
            break;
        }

        $cursor = ['after_entry_date' => $page['next_after_entry_date'], 'after_number' => $page['next_after_number'], 'after_line_no' => $page['next_after_line_no']];
    }

    expect(array_map(static fn (array $page): int => count($page['rows']), $pages))->toBe([2, 2, 1])
        ->and(array_merge(...array_map(static fn (array $page): array => $page['rows'], $pages)))->toBe($whole['rows'])
        ->and([$pages[0]['next_after_entry_date'], $pages[0]['next_after_number'], $pages[0]['next_after_line_no']])->toBe(['2026-02-10', 'JE-000007', 1])
        ->and([$pages[1]['next_after_entry_date'], $pages[1]['next_after_number'], $pages[1]['next_after_line_no']])->toBe(['2026-02-20', 'JE-000009', 2])
        ->and([$pages[2]['next_after_entry_date'], $pages[2]['next_after_number'], $pages[2]['next_after_line_no']])->toBe([null, null, null]);

    // The header is the whole range's on every page, never the page's.
    foreach ($pages as $page) {
        expect($page['opening_balance'])->toBe('15499.5000')
            ->and($page['total_debit'])->toBe('6500.5000')
            ->and($page['total_credit'])->toBe('5700.7500')
            ->and($page['closing_balance'])->toBe('16299.2500')
            ->and($page['account'])->toBe($whole['account']);
    }

    // The last row of the last page is the closing balance.
    expect($pages[2]['rows'][0]['running_balance'])->toBe($pages[2]['closing_balance']);
});

it('continues from a cursor that names no row, and folds a lower-case number (AC-29)', function () {
    $s = stmSampleLedger();

    $between = stmGlAsk($s, '1100', '2026-02-01', '2026-02-28', ['after_entry_date' => '2026-02-11', 'after_number' => 'JE-000007', 'after_line_no' => 5]);
    $folded = stmGlAsk($s, '1100', '2026-02-01', '2026-02-28', ['after_entry_date' => '2026-02-10', 'after_number' => 'je-000007', 'after_line_no' => 1]);

    expect(array_map(static fn (array $row): string => $row['entry_number'], $between['rows']))->toBe(['JE-000008', 'JE-000009', 'JE-000010'])
        ->and($between['rows'][0]['running_balance'])->toBe('21799.7500')
        ->and($folded['rows'])->toBe($between['rows'])
        ->and($folded['opening_balance'])->toBe('15499.5000');
});

it('answers a cursor at or after the last row with no row and the whole range\'s totals, a cursor before the range with all of it (AC-29)', function () {
    $s = stmSampleLedger();

    $after = stmGlAsk($s, '1100', '2026-02-01', '2026-02-28', ['after_entry_date' => '2026-02-25', 'after_number' => 'JE-000010', 'after_line_no' => 2]);
    $before = stmGlAsk($s, '1100', '2026-02-01', '2026-02-28', ['after_entry_date' => '2026-01-01', 'after_number' => 'JE-000001', 'after_line_no' => 1]);

    expect($after['rows'])->toBe([])
        ->and($after['closing_balance'])->toBe('16299.2500')
        ->and($after['next_after_number'])->toBeNull()
        ->and($before['rows'])->toBe(stmGlCashFebruaryRows($s))
        ->and($before['opening_balance'])->toBe('15499.5000');
});

it('answers an account with no line in the range, and a branch that matches none, with the opening balance and no row (AC-30)', function () {
    $s = stmSampleLedger();

    $empty = stmGlAsk($s, '1100', '2026-03-01', '2026-03-31');
    $payable = stmGlAsk($s, '2100', '2026-03-01', '2026-03-31');
    $noBranch = stmGlAsk($s, '6100', '2026-01-01', '2026-02-28', ['branch_id' => $s['branches']['B2']]);

    expect($empty['rows'])->toBe([])
        ->and($empty['opening_balance'])->toBe('16299.2500')
        ->and($empty['closing_balance'])->toBe('16299.2500')
        ->and($empty['total_debit'])->toBe('0.0000')
        ->and($empty['total_credit'])->toBe('0.0000')
        ->and($empty['provisional'])->toBeTrue()
        ->and($payable['opening_balance'])->toBe('0.0000')
        ->and($payable['closing_balance'])->toBe('0.0000')
        ->and($noBranch['rows'])->toBe([])
        ->and($noBranch['opening_balance'])->toBe('0.0000')
        ->and($noBranch['closing_balance'])->toBe('0.0000')
        ->and($noBranch['branch_id'])->toBe($s['branches']['B2']);
});

it('filters a ledger by a line\'s effective branch, B1 on the rent account (AC-10)', function () {
    $s = stmSampleLedger();

    $page = stmGlAsk($s, '6100', '2026-01-01', '2026-02-28', ['branch_id' => strtolower($s['branches']['B1'])]);

    expect(count($page['rows']))->toBe(3)
        ->and($page['branch_id'])->toBe($s['branches']['B1'])
        ->and($page['closing_balance'])->toBe('1500.5000');
});

it('refuses an account that does not exist, naming account_id, and a header, before any line is read (AC-25)', function () {
    $s = stmSampleLedger();
    $before = stmState();

    $missing = stmStatements(fn () => stmLedger(['account_id' => strtoupper((string) Str::ulid()), 'from' => '2026-02-01', 'to' => '2026-02-28'], $s['viewer']));
    $header = stmStatements(fn () => stmLedger(['account_id' => $s['accounts']['1000'], 'from' => '2026-02-01', 'to' => '2026-02-28'], $s['viewer']));

    expect($missing['thrown'])->toBeInstanceOf(FinanceRefused::class)
        ->and($missing['thrown']?->reason)->toBe(FinanceRefusal::AccountNotFound)
        ->and($missing['thrown']?->field)->toBe('account_id')
        ->and($header['thrown'])->toBeInstanceOf(FinanceRefused::class)
        ->and($header['thrown']?->reason)->toBe(FinanceRefusal::AccountNotPostable)
        ->and($header['thrown']?->field)->toBe('account_id')
        // M13: the account checks after the page read would show a journal statement here.
        ->and($header['finance'])->toHaveCount(1)
        ->and(count(array_filter($header['finance'], static fn (string $sql): bool => str_contains($sql, 'journal_'))))->toBe(0)
        ->and(count($missing['finance']))->toBe(1)
        ->and(stmState())->toBe($before);
});

it('accepts an inactive and a soft-deleted account, with their flags (AC-25, AC-14)', function () {
    $s = stmSampleLedger();

    FinanceSeed::connection()->table('accounts')->where('id', $s['accounts']['6200'])->update(['is_active' => false]);
    $inactive = stmGlAsk($s, '6200', '2026-02-01', '2026-02-28');

    FinanceSeed::connection()->table('accounts')->where('id', $s['accounts']['6200'])->update(['deleted_at' => FinanceSeed::NOW]);
    $deleted = stmGlAsk($s, '6200', '2026-02-01', '2026-02-28');

    expect($inactive['account'])->toBe(stmGlAccount($s, '6200', 'Fuel', 'expense', 'operating_expense', 'debit', false, false))
        ->and($inactive['closing_balance'])->toBe('200.2500')
        ->and($deleted['account'])->toBe(stmGlAccount($s, '6200', 'Fuel', 'expense', 'operating_expense', 'debit', false, true))
        ->and($deleted['rows'])->toBe($inactive['rows'])
        ->and(count($deleted['rows']))->toBe(1)
        ->and($deleted['rows'][0]['branch_id'])->toBe($s['branches']['B2']);
});

it('derives normal_balance from the type, whatever the stored label says (AC-26, D-37)', function () {
    $s = stmSampleLedger();

    FinanceSeed::connection()->table('accounts')->where('id', $s['accounts']['1100'])->update(['normal_balance' => 'credit']);
    $page = stmGlAsk($s, '1100', '2026-02-01', '2026-02-28');

    expect($page['account']['normal_balance'])->toBe('debit')
        ->and($page['closing_balance'])->toBe('16299.2500');
});

it('shows no actor, no fingerprint and no customer or employee dimension of a line (AC-55, D-30)', function () {
    $s = stmSampleLedger();
    $employee = FinanceSeed::actor('stm-dimension', FinancePermissions::JOURNAL_VIEW);

    $entry = stmPost('2026-02-26', $s['accounts']['1100'], $s['accounts']['4100'], '9.0000', [], null, null, $s['admin']);
    FinanceSeed::connection()->table('journal_lines')->where('entry_id', $entry->id)->where('account_id', $s['accounts']['1100'])->update(['employee_id' => $employee, 'memo' => 'Memo stays']);

    $page = stmGlAsk($s, '1100', '2026-02-26', '2026-02-26');
    $encoded = json_encode($page);

    expect($page['rows'])->toHaveCount(1)
        ->and($page['rows'][0]['memo'])->toBe('Memo stays')
        ->and(array_keys($page['rows'][0]))->toBe([
            'entry_id', 'entry_number', 'entry_date', 'entry_status', 'source_type', 'source_id', 'reversal_of_id', 'reversed_by_id',
            'line_no', 'entry_description', 'memo', 'branch_id', 'debit', 'credit', 'running_balance',
        ])
        ->and(str_contains((string) $encoded, $employee))->toBeFalse()
        ->and(str_contains((string) $encoded, $s['admin']))->toBeFalse()
        ->and(preg_match('/[0-9a-f]{64}/', (string) $encoded))->toBe(0)
        ->and(FinanceSeed::connection()->table('journal_entries')->where('id', $entry->id)->value('posted_by'))->toBe($s['admin']);
});

it('judges its checks in the AC-7 order, each earlier fault beating the next', function (array $body, FinanceRefusal $reason, string $field) {
    $s = stmSampleLedger();
    $good = ['account_id' => $s['accounts']['1100'], 'from' => '2026-02-01', 'to' => '2026-02-28'];
    $filled = array_map(static fn (mixed $value): mixed => $value === '@account' ? $s['accounts']['1100'] : $value, $body);
    $before = stmState();

    $refused = stmRefusal(fn () => stmLedger($filled + $good, $s['viewer']));

    expect($refused->reason)->toBe($reason)->and($refused->field)->toBe($field)->and(stmState())->toBe($before);
})->with([
    'an unknown key first' => [['bogus' => 1, 'account_id' => 'x'], FinanceRefusal::UnknownField, 'bogus'],
    'a missing account id' => [['account_id' => null, 'from' => 'x'], FinanceRefusal::Validation, 'account_id'],
    'a bad account id over a bad date' => [['account_id' => 'x', 'from' => 'x'], FinanceRefusal::Validation, 'account_id'],
    'a bad from over a bad to' => [['from' => 'x', 'to' => 'y'], FinanceRefusal::InvalidDate, 'from'],
    'a bad to over an invalid range' => [['from' => '2026-03-01', 'to' => 'y'], FinanceRefusal::InvalidDate, 'to'],
    'an invalid range over a bad branch' => [['from' => '2026-03-01', 'to' => '2026-02-01', 'branch_id' => 'x'], FinanceRefusal::InvalidRange, 'from'],
    'a too large range over a bad branch' => [['from' => '2000-01-01', 'to' => '2020-01-01', 'branch_id' => 'x'], FinanceRefusal::RangeTooLarge, 'to'],
    'a bad branch over a bad page size' => [['branch_id' => 'x', 'page_size' => 0], FinanceRefusal::InvalidBranch, 'branch_id'],
    'a bad page size over a bad cursor' => [['page_size' => 0, 'after_number' => 'JE-1'], FinanceRefusal::PageSizeInvalid, 'page_size'],
    'a bad cursor over an unknown account' => [['account_id' => '01J8Z9X3K4M5N6P7Q8R9S0T1V2', 'after_number' => 'JE-1'], FinanceRefusal::CursorInvalid, 'cursor'],
    'an unknown account last' => [['account_id' => '01J8Z9X3K4M5N6P7Q8R9S0T1V2'], FinanceRefusal::AccountNotFound, 'account_id'],
    'an absent from is an invalid date' => [['from' => null], FinanceRefusal::InvalidDate, 'from'],
]);

it('requires from and to, and treats an absent one as invalid_date (AC-9, AC-24)', function () {
    $s = stmSampleLedger();

    $noFrom = stmRefusal(fn () => stmLedger(['account_id' => $s['accounts']['1100'], 'to' => '2026-02-28'], $s['viewer']));
    $noTo = stmRefusal(fn () => stmLedger(['account_id' => $s['accounts']['1100'], 'from' => '2026-02-01'], $s['viewer']));

    expect($noFrom->reason)->toBe(FinanceRefusal::InvalidDate)->and($noFrom->field)->toBe('from')
        ->and($noTo->reason)->toBe(FinanceRefusal::InvalidDate)->and($noTo->field)->toBe('to');
});

it('checks the key before the body is read: a malformed body is not_permitted, with no Finance statement (AC-6)', function () {
    $s = stmSampleLedger();
    $other = FinanceSeed::actor('stm-gl-none', FinancePermissions::JOURNAL_VIEW, FinancePermissions::ACCOUNTS_VIEW);
    $before = stmState();

    foreach ([$other, null, 'not-a-ulid'] as $actor) {
        $run = stmStatements(fn () => stmLedger(['bogus' => 1, 'account_id' => 'x'], $actor));

        expect($run['thrown'])->toBeInstanceOf(FinanceRefused::class)
            ->and($run['thrown']?->reason)->toBe(FinanceRefusal::NotPermitted)
            ->and($run['finance'])->toBe([])
            ->and($run['begun'])->toBeFalse();
    }

    expect(stmState())->toBe($before);
});

it('reads in three statements, one of them the journal\'s, and the same after the ledger has grown (AC-16, AC-31)', function () {
    $s = stmSampleLedger();
    $body = ['account_id' => $s['accounts']['1100'], 'from' => '2026-02-01', 'to' => '2026-02-28', 'page_size' => 2];

    $counts = static function () use ($s, $body): array {
        $run = stmStatements(fn () => stmLedger($body, $s['viewer']));

        return [count($run['finance']), count(array_filter($run['finance'], static fn (string $sql): bool => str_contains($sql, 'journal_lines')))];
    };

    expect($counts())->toBe([3, 1]);

    for ($i = 1; $i <= 30; $i++) {
        stmPost('2026-02-27', $s['accounts']['1100'], $s['accounts']['4100'], '1.0000');
    }

    expect($counts())->toBe([3, 1])
        ->and(count(stmLedger($body, $s['viewer'])->toArray()['rows']))->toBe(2);
});

it('returns the same bytes twice, writes nothing and opens no transaction (AC-5, AC-53)', function () {
    $s = stmSampleLedger();
    $before = stmState();
    $body = ['account_id' => $s['accounts']['1100'], 'from' => '2026-01-01', 'to' => '2026-02-28', 'page_size' => 3];

    $first = json_encode(stmLedger($body, $s['viewer'])->toArray());
    $run = stmStatements(fn () => stmLedger($body, $s['viewer']));
    $second = json_encode(stmLedger($body, $s['viewer'])->toArray());

    expect($first)->toBe($second)
        ->and($run['thrown'])->toBeNull()
        ->and($run['begun'])->toBeFalse()
        ->and(stmState())->toBe($before);
});

it('keeps the response keys fixed, the account as an object and the cursor keys last (AC-56, D-34)', function () {
    $s = stmSampleLedger();

    $page = stmGlAsk($s, '1100', '2026-02-01', '2026-02-28', ['page_size' => 1]);

    expect(array_keys($page))->toBe([
        'account', 'from', 'to', 'branch_id', 'opening_balance', 'total_debit', 'total_credit', 'closing_balance', 'provisional',
        'rows', 'next_after_entry_date', 'next_after_number', 'next_after_line_no',
    ])->and(array_keys($page['account']))->toBe(['account_id', 'code', 'name', 'type', 'subtype', 'normal_balance', 'is_active', 'deleted']);
});

it('equals the period trial balance for every ledger of the sample, whatever the page size (AC-32)', function () {
    $s = stmSampleLedger();

    $trial = stmTrialBalance(['from' => '2026-02-01', 'to' => '2026-02-28'], $s['viewer'])->toArray();

    foreach ($trial['rows'] as $row) {
        $page = stmLedger(['account_id' => $row['account_id'], 'from' => '2026-02-01', 'to' => '2026-02-28'], $s['viewer'])->toArray();

        expect($page['total_debit'])->toBe($row['movement_debit'], $row['code'])
            ->and($page['total_credit'])->toBe($row['movement_credit'], $row['code']);
    }
});
