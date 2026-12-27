<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Cash;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Journal\LedgerReads;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| The balance of a ledger account, read from the journal (T-042 plan step C1;
| AC-33, AC-35 stand-in half, AC-36, AC-38 stand-in half)
|--------------------------------------------------------------------------
|
| A balance is never stored (D-3): it is the exact sum of debit minus the
| exact sum of credit over the lines on the ledger account whose entry is not
| a draft, optionally up to and including a date. The fixture tenant is the
| SQLite stand-in, which stores DECIMAL as a binary number, so the cases that
| need more than about 15 significant digits are `[ENGINE]` (plan Q-2) and are
| written in `CashSchemaEngineTest`, NOT VERIFIED under ENGINE_HOLD. What is
| proved here is the arithmetic that does not depend on it: that the sum is
| made exactly in decimal on the way out, that `0.1 + 0.2` is `0.3000`, and a
| sum of 15 significant digits.
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/cash-fixture.php';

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

function lrReads(): LedgerReads
{
    return app(LedgerReads::class);
}

it('is the debit total minus the credit total over the lines of the account', function () {
    $w = cashWorld();

    CashSeed::entry($w['periods'][3], '2026-03-10', [[$w['cash'], '100.0000', '0.0000'], [$w['sales'], '0.0000', '100.0000']]);
    CashSeed::entry($w['periods'][3], '2026-03-11', [[$w['cash'], '0.0000', '30.5000'], [$w['bank'], '30.5000', '0.0000']]);
    CashSeed::entry($w['periods'][3], '2026-03-12', [[$w['cash'], '5.0000', '0.0000'], [$w['sales'], '0.0000', '5.0000']]);

    expect(lrReads()->balanceUnlocked($w['cash']))->toBe('74.5000')
        ->and(lrReads()->balanceUnlocked($w['bank']))->toBe('30.5000')
        ->and(lrReads()->balanceUnlocked($w['sales']))->toBe('-105.0000');
});

it('is 0.0000 for an account with no lines, and for an id that names no account', function () {
    $w = cashWorld();

    expect(lrReads()->balanceUnlocked($w['till']))->toBe('0.0000')
        ->and(lrReads()->balanceUnlocked(strtoupper((string) Str::ulid())))->toBe('0.0000');
});

it('AC-33: leaves a draft entry out, whatever its lines say', function () {
    $w = cashWorld();

    CashSeed::entry($w['periods'][3], '2026-03-10', [[$w['cash'], '40.0000', '0.0000'], [$w['sales'], '0.0000', '40.0000']]);
    // M5: the draft filter. This row must not move the balance.
    CashSeed::entry($w['periods'][3], '2026-03-11', [[$w['cash'], '999.0000', '0.0000'], [$w['sales'], '0.0000', '999.0000']], 'draft');

    expect(lrReads()->balanceUnlocked($w['cash']))->toBe('40.0000');
});

it('AC-33: counts a reversed entry and its reversal, and they net to zero', function () {
    $w = cashWorld();

    $original = CashSeed::entry($w['periods'][3], '2026-03-10', [[$w['cash'], '70.0000', '0.0000'], [$w['sales'], '0.0000', '70.0000']], 'reversed');
    CashSeed::entry($w['periods'][3], '2026-03-20', [[$w['cash'], '0.0000', '70.0000'], [$w['sales'], '70.0000', '0.0000']], 'posted', ['reversal_of_id' => $original]);

    expect(lrReads()->balanceUnlocked($w['cash']))->toBe('0.0000')
        ->and(lrReads()->balanceUnlocked($w['sales']))->toBe('0.0000');
});

it('AC-36: counts the first and last day of a period on an as_of date, and nothing after it', function () {
    $w = cashWorld();

    CashSeed::entry($w['periods'][3], '2026-03-01', [[$w['cash'], '1.0000', '0.0000'], [$w['sales'], '0.0000', '1.0000']]);
    CashSeed::entry($w['periods'][3], '2026-03-31', [[$w['cash'], '10.0000', '0.0000'], [$w['sales'], '0.0000', '10.0000']]);
    CashSeed::entry($w['periods'][4], '2026-04-01', [[$w['cash'], '100.0000', '0.0000'], [$w['sales'], '0.0000', '100.0000']]);

    expect(lrReads()->balanceUnlocked($w['cash'], '2026-03-01'))->toBe('1.0000')
        ->and(lrReads()->balanceUnlocked($w['cash'], '2026-03-31'))->toBe('11.0000')
        ->and(lrReads()->balanceUnlocked($w['cash'], '2026-04-01'))->toBe('111.0000')
        ->and(lrReads()->balanceUnlocked($w['cash'], '2026-02-28'))->toBe('0.0000')
        // Earlier than every entry, and later than every entry.
        ->and(lrReads()->balanceUnlocked($w['cash'], '1999-12-31'))->toBe('0.0000')
        ->and(lrReads()->balanceUnlocked($w['cash'], '2999-12-31'))->toBe('111.0000')
        // No as_of is every date.
        ->and(lrReads()->balanceUnlocked($w['cash']))->toBe('111.0000');
});

it('AC-35: 0.1 plus 0.2 is 0.3000', function () {
    $w = cashWorld();

    CashSeed::entry($w['periods'][3], '2026-03-10', [[$w['cash'], '0.1000', '0.0000'], [$w['sales'], '0.0000', '0.1000']]);
    CashSeed::entry($w['periods'][3], '2026-03-11', [[$w['cash'], '0.2000', '0.0000'], [$w['sales'], '0.0000', '0.2000']]);

    expect(lrReads()->balanceUnlocked($w['cash']))->toBe('0.3000')
        ->and(lrReads()->balanceUnlocked($w['sales']))->toBe('-0.3000');
});

it('AC-35 stand-in half and Q-2: a sum of 15 significant digits is exact', function () {
    $w = cashWorld();

    // 11 integer digits and 4 decimals, plus one unit in the last place: 15 significant digits.
    CashSeed::entry($w['periods'][3], '2026-03-10', [[$w['cash'], '12345678901.2345', '0.0000'], [$w['sales'], '0.0000', '12345678901.2345']]);
    CashSeed::entry($w['periods'][3], '2026-03-11', [[$w['cash'], '0.0001', '0.0000'], [$w['sales'], '0.0000', '0.0001']]);

    expect(lrReads()->balanceUnlocked($w['cash']))->toBe('12345678901.2346');
});

it('AC-33: returns a negative balance with its sign', function () {
    $w = cashWorld();

    CashSeed::entry($w['periods'][3], '2026-03-10', [[$w['cash'], '10.0000', '0.0000'], [$w['sales'], '0.0000', '10.0000']]);
    CashSeed::entry($w['periods'][3], '2026-03-11', [[$w['cash'], '0.0000', '40.0000'], [$w['bank'], '40.0000', '0.0000']]);

    expect(lrReads()->balanceUnlocked($w['cash']))->toBe('-30.0000');
});

it('reads the balances of a page of accounts in one statement, with a zero for every account that has no line', function () {
    $w = cashWorld();

    CashSeed::entry($w['periods'][3], '2026-03-10', [[$w['cash'], '100.0000', '0.0000'], [$w['sales'], '0.0000', '100.0000']]);
    CashSeed::entry($w['periods'][3], '2026-03-11', [[$w['cash'], '0.0000', '30.0000'], [$w['bank'], '30.0000', '0.0000']]);
    CashSeed::entry($w['periods'][3], '2026-03-12', [[$w['bank'], '9.0000', '0.0000'], [$w['sales'], '0.0000', '9.0000']], 'draft');

    $asked = [$w['cash'], $w['bank'], $w['till'], strtoupper((string) Str::ulid())];

    [$statements, $thrown] = cashStatements(fn () => lrReads()->balancesUnlocked($asked));
    $balances = lrReads()->balancesUnlocked($asked);

    expect($thrown)->toBeNull()
        ->and($statements)->toHaveCount(1)
        ->and($balances)->toBe([
            $asked[0] => '70.0000',
            $asked[1] => '30.0000',
            $asked[2] => '0.0000',
            $asked[3] => '0.0000',
        ])
        // The one-account read and the page read agree on every account.
        ->and(lrReads()->balanceUnlocked($w['cash']))->toBe($balances[$w['cash']])
        ->and(lrReads()->balanceUnlocked($w['bank']))->toBe($balances[$w['bank']]);
});

it('reads no statement at all for an empty page', function () {
    cashWorld();

    [$statements, $thrown] = cashStatements(fn () => lrReads()->balancesUnlocked([]));

    expect($thrown)->toBeNull()
        ->and($statements)->toBe([])
        ->and(lrReads()->balancesUnlocked([]))->toBe([]);
});

it('maps entry ids to their numbers in one statement, and leaves out an id that names no entry', function () {
    $w = cashWorld();

    $one = CashSeed::entry($w['periods'][3], '2026-03-10', [[$w['cash'], '1.0000', '0.0000'], [$w['sales'], '0.0000', '1.0000']], 'posted', ['number' => 'JE-000001']);
    $two = CashSeed::entry($w['periods'][3], '2026-03-11', [[$w['cash'], '1.0000', '0.0000'], [$w['sales'], '0.0000', '1.0000']], 'posted', ['number' => 'JE-000002']);
    $none = strtoupper((string) Str::ulid());

    [$statements] = cashStatements(fn () => lrReads()->numbersUnlocked([$one, $two, $none]));

    expect($statements)->toHaveCount(1)
        ->and(lrReads()->numbersUnlocked([$one, $two, $none]))->toBe([$one => 'JE-000001', $two => 'JE-000002'])
        ->and(lrReads()->numbersUnlocked([]))->toBe([]);
});

it('AC-38 stand-in half: the balance is one aggregate that searches journal_lines by its (account_id, entry_id) index and never scans it', function () {
    $w = cashWorld();

    CashSeed::entry($w['periods'][3], '2026-03-10', [[$w['cash'], '1.0000', '0.0000'], [$w['sales'], '0.0000', '1.0000']]);

    $queries = [];
    FinanceSeed::connection()->listen(function ($query) use (&$queries): void {
        $queries[] = ['sql' => $query->sql, 'bindings' => $query->bindings];
    });

    lrReads()->balanceUnlocked($w['cash'], '2026-03-31');

    // Two statements would mean a read per line or per entry: it is one.
    expect($queries)->toHaveCount(1);

    $plan = array_map(
        static fn (object $row): string => (string) ($row->detail ?? ''),
        FinanceSeed::connection()->select('explain query plan '.$queries[0]['sql'], $queries[0]['bindings']),
    );
    $text = implode("\n", $plan);

    expect($text)->toContain('journal_lines_account_id_entry_id_index')
        ->and(preg_match('/SCAN (?:TABLE )?journal_lines/i', $text))->toBe(0)
        // It is a single aggregate: the statement carries the sums, not the rows.
        ->and(strtolower($queries[0]['sql']))->toContain('sum(');
});
