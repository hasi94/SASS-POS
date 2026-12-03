<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Statements;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Accounts\AccountRows;
use Flexipos\Finance\Journal\Amounts;
use Flexipos\Finance\Journal\StatementReads;
use Flexipos\Finance\Periods\PeriodRows;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| The statements' reads (T-049 plan steps C1 to C3; R2.1 to R2.4)
|--------------------------------------------------------------------------
|
| The chart and calendar reads (C1), the journal's grouped sums (C2) and the
| general ledger's one statement (C3), each on small hand-posted ledgers on the
| SQLite stand-in. What the stand-in cannot show (a lock clause, the engine's
| plan, one read view, a wide sum) is `[ENGINE]` or is shown through MySQL's
| grammar compiled under `pretend`, which executes nothing.
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/cash-fixture.php';
require_once __DIR__.'/../Support/statement-fixture.php';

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

function stmRdAccounts(): AccountRows
{
    return app(AccountRows::class);
}

function stmRdPeriods(): PeriodRows
{
    return app(PeriodRows::class);
}

function stmRdIdOf(?object $row): ?string
{
    return $row === null ? null : (string) $row->id;
}

// ---- C1: the chart and the calendar ---------------------------------------

it('reads every account, live, inactive and soft-deleted, by code, in one statement (R2.4)', function () {
    FinanceSeed::account('3000', ['type' => 'equity', 'normal_balance' => 'credit']);
    FinanceSeed::account('1000');
    FinanceSeed::account('2000', ['type' => 'liability', 'normal_balance' => 'credit', 'is_active' => false]);
    FinanceSeed::account('4000', ['type' => 'revenue', 'normal_balance' => 'credit', 'deleted_at' => FinanceSeed::NOW]);
    FinanceSeed::account('1500');

    [$statements, $thrown] = cashStatements(fn () => stmRdAccounts()->everyAccountUnlocked());
    $rows = stmRdAccounts()->everyAccountUnlocked();

    expect($thrown)->toBeNull()
        ->and($statements)->toHaveCount(1)
        ->and(array_map(static fn (object $row): string => (string) $row->code, $rows))->toBe(['1000', '1500', '2000', '3000', '4000'])
        ->and((bool) $rows[2]->is_active)->toBeFalse()
        ->and($rows[4]->deleted_at !== null)->toBeTrue();
});

it('reads no account from an empty chart (R2.4)', function () {
    expect(stmRdAccounts()->everyAccountUnlocked())->toBe([]);
});

it('finds the one period that contains a day, and none for a day in a gap (R2.4)', function () {
    $year = FinanceSeed::fiscalYear('2026-01-01');

    $rows = stmRdPeriods()->periodsTouchingUnlocked([['2026-02-15', '2026-02-15']]);

    expect(array_map(static fn (object $row): string => (string) $row->id, $rows))->toBe([$year['periods'][2]])
        ->and(stmRdPeriods()->periodsTouchingUnlocked([['2026-02-28', '2026-02-28']]))->toHaveCount(1)
        ->and((string) stmRdPeriods()->periodsTouchingUnlocked([['2026-03-01', '2026-03-01']])[0]->id)->toBe($year['periods'][3])
        ->and(stmRdPeriods()->periodsTouchingUnlocked([['2027-01-15', '2027-01-15']]))->toBe([])
        ->and(stmRdPeriods()->periodsTouchingUnlocked([['2025-12-31', '2025-12-31']]))->toBe([]);
});

it('finds every period a range touches, across two years, ordered by start date (R2.4)', function () {
    $first = FinanceSeed::fiscalYear('2026-01-01');
    $second = FinanceSeed::fiscalYear('2027-01-01');

    $rows = stmRdPeriods()->periodsTouchingUnlocked([['2026-11-20', '2027-02-03']]);

    expect(array_map(static fn (object $row): string => (string) $row->id, $rows))->toBe([
        $first['periods'][11], $first['periods'][12], $second['periods'][1], $second['periods'][2],
    ]);
});

it('finds the periods of two disjoint ranges in one statement, each once (R2.4)', function () {
    $year = FinanceSeed::fiscalYear('2026-01-01');

    [$statements] = cashStatements(fn () => stmRdPeriods()->periodsTouchingUnlocked([['2026-01-01', '2026-01-31'], ['2026-03-10', '2026-03-12']]));
    $rows = stmRdPeriods()->periodsTouchingUnlocked([['2026-03-10', '2026-03-12'], ['2026-01-01', '2026-01-31'], ['2026-01-05', '2026-03-11']]);

    expect($statements)->toHaveCount(1)
        ->and(array_map(static fn (object $row): string => (string) $row->id, $rows))->toBe([$year['periods'][1], $year['periods'][2], $year['periods'][3]]);
});

it('reads the fiscal year that contains a date, whatever its status, and none past the last year (R2.4)', function () {
    $closed = FinanceSeed::fiscalYear('2025-01-01', null, ['status' => 'closed']);
    $open = FinanceSeed::fiscalYear('2026-01-01');

    [$statements] = cashStatements(fn () => stmRdPeriods()->yearCoveringUnlocked('2026-02-28'));

    expect($statements)->toHaveCount(1)
        ->and(stmRdIdOf(stmRdPeriods()->yearCoveringUnlocked('2026-02-28')))->toBe($open['id'])
        ->and(stmRdIdOf(stmRdPeriods()->yearCoveringUnlocked('2025-06-30')))->toBe($closed['id'])
        ->and(stmRdIdOf(stmRdPeriods()->yearCoveringUnlocked('2025-01-01')))->toBe($closed['id'])
        ->and(stmRdIdOf(stmRdPeriods()->yearCoveringUnlocked('2026-12-31')))->toBe($open['id'])
        ->and(stmRdPeriods()->yearCoveringUnlocked('2027-01-01'))->toBeNull()
        ->and(stmRdPeriods()->yearCoveringUnlocked('2024-12-31'))->toBeNull();
});

it('compiles the chart and calendar reads with no lock clause for the engine (AC-53)', function () {
    $compiled = cashCompiled(function (): void {
        stmRdAccounts()->everyAccountUnlocked();
        stmRdPeriods()->periodsTouchingUnlocked([['2026-01-01', '2026-01-31'], ['2026-03-01', '2026-03-31']]);
        stmRdPeriods()->yearCoveringUnlocked('2026-02-28');
    });

    expect($compiled)->toHaveCount(3);

    foreach ($compiled as $sql) {
        expect($sql)->not->toContain('for update')
            ->and($sql)->not->toContain('lock in share mode');
    }
});

// ---- C2: the journal's grouped sums (R2.1, R2.2) --------------------------

function stmRdReads(): StatementReads
{
    return app(StatementReads::class);
}

/**
 * A year of open periods, the three postable accounts of the journal fixture and one expense account.
 *
 * @return array{periods: array<int, string>, year: string, cash: string, sales: string, other: string, actor: string, expense: string}
 */
function stmRdWorld(): array
{
    $world = jrnWorld();
    $world['expense'] = FinanceSeed::account('6000', ['type' => 'expense', 'normal_balance' => 'debit', 'subtype' => 'operating_expense']);

    return $world;
}

/**
 * The `explain query plan` details of the one statement `$work` sends, run on the stand-in.
 *
 * @return list<string>
 */
function stmRdPlan(callable $work): array
{
    $connection = FinanceSeed::connection();
    $log = $connection->pretend($work);

    expect($log)->toHaveCount(1);

    // The statement is explained with its values written in: the driver does not bind parameters of an explain.
    $bindings = $log[0]['bindings'];
    $sql = (string) preg_replace_callback(
        '/\?/',
        static fn (): string => $connection->getPdo()->quote((string) array_shift($bindings)),
        $log[0]['query'],
    );

    return array_map(
        static fn (object $row): string => (string) $row->detail,
        $connection->select('explain query plan '.$sql),
    );
}

it('never counts a draft entry in the position sums (AC-1, R2.1)', function () {
    $w = stmRdWorld();

    stmPost('2026-03-10', $w['cash'], $w['sales'], '100.0000');
    // M6: the draft filter. This row must not move a sum.
    CashSeed::entry($w['periods'][3], '2026-03-11', [[$w['cash'], '999.0000', '0.0000'], [$w['sales'], '0.0000', '999.0000']], 'draft');

    $sums = stmRdReads()->positionSumsUnlocked(null, '2026-03-31', null);

    expect($sums[$w['cash']])->toBe(['opening_debit' => '0.0000', 'opening_credit' => '0.0000', 'movement_debit' => '100.0000', 'movement_credit' => '0.0000'])
        ->and($sums[$w['sales']])->toBe(['opening_debit' => '0.0000', 'opening_credit' => '0.0000', 'movement_debit' => '0.0000', 'movement_credit' => '100.0000']);
});

it('counts a reversed original and its reversal, each on its own date (AC-1, AC-2)', function () {
    $w = stmRdWorld();

    $original = stmPost('2026-03-10', $w['cash'], $w['sales'], '70.0000');
    jrnReverse($original->id, '2026-03-20', 'Customer returned the goods');

    $before = stmRdReads()->positionSumsUnlocked(null, '2026-03-15', null);
    $after = stmRdReads()->positionSumsUnlocked(null, '2026-03-31', null);

    expect($before[$w['sales']]['movement_credit'])->toBe('70.0000')
        ->and($before[$w['sales']]['movement_debit'])->toBe('0.0000')
        ->and($after[$w['sales']]['movement_credit'])->toBe('70.0000')
        ->and($after[$w['sales']]['movement_debit'])->toBe('70.0000')
        ->and($after[$w['cash']]['movement_debit'])->toBe('70.0000')
        ->and($after[$w['cash']]['movement_credit'])->toBe('70.0000');
});

it('counts a future-dated entry only when the date asked for reaches it (AC-2)', function () {
    $w = stmRdWorld();

    stmPost('2026-03-10', $w['cash'], $w['sales'], '10.0000');
    stmPost('2026-04-10', $w['cash'], $w['sales'], '20.0000');

    expect(stmRdReads()->positionSumsUnlocked(null, '2026-04-09', null)[$w['cash']]['movement_debit'])->toBe('10.0000')
        ->and(stmRdReads()->positionSumsUnlocked(null, '2026-04-10', null)[$w['cash']]['movement_debit'])->toBe('30.0000')
        ->and(stmRdReads()->positionSumsUnlocked(null, '2026-03-09', null))->toBe([]);
});

it('splits opening from movement at the split date: before it is opening, on or after it is movement (R2.1)', function () {
    $w = stmRdWorld();

    stmPost('2026-03-09', $w['cash'], $w['sales'], '1.0000');
    stmPost('2026-03-10', $w['cash'], $w['sales'], '2.0000');
    stmPost('2026-03-31', $w['cash'], $w['sales'], '4.0000');
    stmPost('2026-04-01', $w['cash'], $w['sales'], '8.0000');

    $sums = stmRdReads()->positionSumsUnlocked('2026-03-10', '2026-03-31', null);

    expect($sums[$w['cash']])->toBe(['opening_debit' => '1.0000', 'opening_credit' => '0.0000', 'movement_debit' => '6.0000', 'movement_credit' => '0.0000'])
        ->and($sums[$w['sales']])->toBe(['opening_debit' => '0.0000', 'opening_credit' => '1.0000', 'movement_debit' => '0.0000', 'movement_credit' => '6.0000']);
});

it('puts everything in the movement columns with no split, the opening columns being 0.0000 (R2.1)', function () {
    $w = stmRdWorld();

    stmPost('2026-03-09', $w['cash'], $w['sales'], '1.0000');
    stmPost('2026-03-31', $w['cash'], $w['sales'], '4.0000');

    $row = stmRdReads()->positionSumsUnlocked(null, '2026-03-31', null)[$w['cash']];

    expect($row)->toBe(['opening_debit' => '0.0000', 'opening_credit' => '0.0000', 'movement_debit' => '5.0000', 'movement_credit' => '0.0000']);
});

it('returns an account only when a line is counted, and keys every sum by the account id (R2.1)', function () {
    $w = stmRdWorld();

    stmPost('2026-03-09', $w['cash'], $w['sales'], '1.0000');

    expect(array_keys(stmRdReads()->positionSumsUnlocked(null, '2026-03-31', null)))->toEqualCanonicalizing([$w['cash'], $w['sales']])
        ->and(stmRdReads()->positionSumsUnlocked(null, '2026-03-08', null))->toBe([]);
});

/**
 * Three entries for the branch cases: a line branch only, an entry branch only, and a line branch overriding an entry branch.
 *
 * @return array{w: array<string, mixed>, b1: string, b2: string}
 */
function stmRdBranchLedger(): array
{
    $w = stmRdWorld();
    $b1 = stmBranch();
    $b2 = stmBranch();

    // (a) The debit line carries B1, the credit line has no branch and its entry has none: the credit counts for no branch.
    stmPost('2026-03-10', $w['cash'], $w['sales'], '10.0000', [], $b1);
    // (b) The entry carries B2 and neither line has a branch: both lines are B2.
    stmPost('2026-03-11', $w['cash'], $w['sales'], '20.0000', ['branch_id' => $b2]);
    // (c) The entry carries B2 and the debit line B1: the line's own branch wins, the credit line falls back to B2.
    stmPost('2026-03-12', $w['cash'], $w['sales'], '40.0000', ['branch_id' => $b2], $b1);

    return ['w' => $w, 'b1' => $b1, 'b2' => $b2];
}

it('counts a line by its own branch, else its entry\'s, and a line with neither in no branch (AC-10, D-8)', function () {
    ['w' => $w, 'b1' => $b1, 'b2' => $b2] = stmRdBranchLedger();

    $one = stmRdReads()->positionSumsUnlocked(null, '2026-03-31', $b1);
    $two = stmRdReads()->positionSumsUnlocked(null, '2026-03-31', $b2);
    $all = stmRdReads()->positionSumsUnlocked(null, '2026-03-31', null);

    // B1: the debit lines of (a) and (c). The credit line of (a) is in no branch.
    expect(array_keys($one))->toBe([$w['cash']])
        ->and($one[$w['cash']]['movement_debit'])->toBe('50.0000')
        ->and($one[$w['cash']]['movement_credit'])->toBe('0.0000')
        // B2: both lines of (b) and the credit line of (c); the debit of (c) is B1.
        ->and($two[$w['cash']]['movement_debit'])->toBe('20.0000')
        ->and($two[$w['sales']]['movement_credit'])->toBe('60.0000')
        ->and($two[$w['sales']]['movement_debit'])->toBe('0.0000')
        // No filter counts every line once.
        ->and($all[$w['cash']]['movement_debit'])->toBe('70.0000')
        ->and($all[$w['sales']]['movement_credit'])->toBe('70.0000');
});

it('returns nothing for a well-formed branch id that names no line (D-9)', function () {
    stmRdBranchLedger();

    expect(stmRdReads()->positionSumsUnlocked(null, '2026-03-31', strtoupper((string) Str::ulid())))->toBe([]);
});

it('sends one grouped statement for the position sums, and compiles it for the engine with a plain sum and no lock (AC-16, AC-53)', function () {
    $w = stmRdWorld();
    stmPost('2026-03-09', $w['cash'], $w['sales'], '1.0000');

    [$statements] = cashStatements(fn () => stmRdReads()->positionSumsUnlocked('2026-03-01', '2026-03-31', null));
    $compiled = cashCompiled(fn () => stmRdReads()->positionSumsUnlocked('2026-03-01', '2026-03-31', 'B'.str_repeat('0', 25)));
    $plain = cashCompiled(fn () => stmRdReads()->positionSumsUnlocked(null, '2026-03-31', null));

    expect($statements)->toHaveCount(1)
        ->and(strtolower($statements[0]))->toContain('group by')
        ->and($compiled)->toHaveCount(1)
        ->and($plain)->toHaveCount(1);

    foreach ([$compiled[0], $plain[0]] as $sql) {
        expect(strtolower($sql))->toContain('sum(')
            ->and(strtolower($sql))->toContain('group by')
            ->and(strtolower($sql))->not->toContain('cast(')
            ->and(strtolower($sql))->not->toContain('for update')
            ->and(strtolower($sql))->not->toContain('lock in share mode');
    }
});

it('reads a date-bounded position through an index of the journal, never a bare scan of the lines (E-1 stand-in half)', function () {
    $w = stmRdWorld();
    stmPost('2026-03-09', $w['cash'], $w['sales'], '1.0000');

    $plan = implode("\n", stmRdPlan(fn () => stmRdReads()->positionSumsUnlocked('2026-03-01', '2026-03-31', null)));

    expect($plan)->toMatch('/USING (COVERING )?INDEX/')
        ->and(preg_match('/\bSCAN (l|journal_lines)\b(?! USING)/', $plan))->toBe(0);
});

it('formats every sum to four places for amounts that are not exact binary fractions (Ruling 3, stand-in honesty)', function () {
    $w = stmRdWorld();

    // This proves every sum comes back formatted to exactly four places, and that these particular sums are exact.
    // It does not detect float addition: the amounts are small enough that a double sum rounds to the same four
    // places. M9: read a sum with a plain string cast instead of Amounts::fromStored, and the formatting lines below go red.
    foreach (['0.1000', '0.2000', '0.0003'] as $amount) {
        stmPost('2026-03-10', $w['cash'], $w['sales'], $amount);
    }

    for ($i = 0; $i < 10; $i++) {
        stmPost('2026-03-11', $w['cash'], $w['sales'], '0.0001');
    }

    stmPost('2026-03-12', $w['cash'], $w['sales'], '1234567.8901');

    $row = stmRdReads()->positionSumsUnlocked(null, '2026-03-31', null)[$w['cash']];

    expect($row['movement_debit'])->toBe('1234568.1914')
        ->and($row['opening_debit'])->toBe('0.0000')
        ->and($row['movement_credit'])->toBe('0.0000')
        ->and(stmRdReads()->positionSumsUnlocked(null, '2026-03-10', null)[$w['cash']]['movement_debit'])->toBe('0.3003')
        ->and(stmRdReads()->positionSumsUnlocked(null, '2026-03-11', null)[$w['cash']]['movement_debit'])->toBe('0.3013')
        ->and(stmRdReads()->positionSumsUnlocked(null, '2026-03-31', null)[$w['sales']]['movement_credit'])->toBe('1234568.1914');
});

// ---- C2: profit sums (R2.2) -----------------------------------------------

it('leaves a year_close entry and the entry that reverses it out of the profit sums, and counts a period_close (AC-37, D-13)', function () {
    $w = stmRdWorld();

    stmPost('2026-03-10', $w['cash'], $w['sales'], '500.0000');
    $close = stmPost('2026-03-31', $w['sales'], $w['other'], '500.0000', ['source_type' => 'year_close', 'source_id' => strtoupper((string) Str::ulid())]);
    // M8: exclude year_close but not its reversal, and the sales figures below go red.
    jrnReverse($close->id, '2026-04-02', 'Reopen the year');
    stmPost('2026-03-31', $w['expense'], $w['cash'], '30.0000', ['source_type' => 'period_close', 'source_id' => strtoupper((string) Str::ulid())]);

    $sums = stmRdReads()->profitSumsUnlocked([['2026-03-01', '2026-04-30']], null);

    expect($sums[$w['sales']])->toBe([['debit' => '0.0000', 'credit' => '500.0000']])
        ->and(array_key_exists($w['other'], $sums))->toBeFalse()
        ->and($sums[$w['expense']])->toBe([['debit' => '30.0000', 'credit' => '0.0000']])
        ->and($sums[$w['cash']])->toBe([['debit' => '500.0000', 'credit' => '30.0000']]);
});

it('never counts a draft in the profit sums (AC-1)', function () {
    $w = stmRdWorld();

    CashSeed::entry($w['periods'][3], '2026-03-11', [[$w['expense'], '999.0000', '0.0000'], [$w['cash'], '0.0000', '999.0000']], 'draft');
    stmPost('2026-03-12', $w['expense'], $w['cash'], '5.0000');

    expect(stmRdReads()->profitSumsUnlocked([['2026-03-01', '2026-03-31']], null)[$w['expense']])->toBe([['debit' => '5.0000', 'credit' => '0.0000']]);
});

it('counts each of two overlapping ranges in its own column, once, and leaves a line outside both out (D-26)', function () {
    $w = stmRdWorld();

    stmPost('2026-02-10', $w['expense'], $w['cash'], '1.0000');
    stmPost('2026-03-10', $w['expense'], $w['cash'], '2.0000');
    stmPost('2026-03-20', $w['expense'], $w['cash'], '4.0000');
    stmPost('2026-04-10', $w['expense'], $w['cash'], '8.0000');
    stmPost('2026-06-10', $w['expense'], $w['cash'], '16.0000');

    $sums = stmRdReads()->profitSumsUnlocked([['2026-03-01', '2026-03-31'], ['2026-03-15', '2026-04-30']], null);

    expect($sums[$w['expense']])->toBe([
        ['debit' => '6.0000', 'credit' => '0.0000'],
        ['debit' => '12.0000', 'credit' => '0.0000'],
    ]);
});

it('keeps an account whose lines are all in one range with zero in the other column', function () {
    $w = stmRdWorld();

    stmPost('2026-02-10', $w['expense'], $w['cash'], '3.0000');

    expect(stmRdReads()->profitSumsUnlocked([['2026-03-01', '2026-03-31'], ['2026-02-01', '2026-02-28']], null)[$w['expense']])->toBe([
        ['debit' => '0.0000', 'credit' => '0.0000'],
        ['debit' => '3.0000', 'credit' => '0.0000'],
    ]);
});

it('counts a profit line by its own branch, else its entry\'s (AC-10)', function () {
    ['w' => $w, 'b1' => $b1, 'b2' => $b2] = stmRdBranchLedger();

    $one = stmRdReads()->profitSumsUnlocked([['2026-03-01', '2026-03-31']], $b1);
    $two = stmRdReads()->profitSumsUnlocked([['2026-03-01', '2026-03-31']], $b2);

    expect($one[$w['cash']])->toBe([['debit' => '50.0000', 'credit' => '0.0000']])
        ->and(array_key_exists($w['sales'], $one))->toBeFalse()
        ->and($two[$w['sales']])->toBe([['debit' => '0.0000', 'credit' => '60.0000']])
        ->and(stmRdReads()->profitSumsUnlocked([['2026-03-01', '2026-03-31']], strtoupper((string) Str::ulid())))->toBe([]);
});

it('sends one grouped statement for the profit sums, with the source type bound and no lock (AC-16, AC-53)', function () {
    $w = stmRdWorld();
    stmPost('2026-03-09', $w['expense'], $w['cash'], '1.0000');

    [$statements] = cashStatements(fn () => stmRdReads()->profitSumsUnlocked([['2026-03-01', '2026-03-31'], ['2026-02-01', '2026-02-28']], null));
    $compiled = cashCompiled(fn () => stmRdReads()->profitSumsUnlocked([['2026-03-01', '2026-03-31'], ['2026-02-01', '2026-02-28']], 'B'.str_repeat('0', 25)));
    $log = FinanceSeed::connection()->pretend(fn () => stmRdReads()->profitSumsUnlocked([['2026-03-01', '2026-03-31']], null));

    expect($statements)->toHaveCount(1)
        ->and(strtolower($statements[0]))->toContain('group by')
        ->and($compiled)->toHaveCount(1)
        ->and(strtolower($compiled[0]))->toContain('sum(')
        ->and(strtolower($compiled[0]))->not->toContain('cast(')
        ->and(strtolower($compiled[0]))->not->toContain('for update')
        ->and(strtolower($compiled[0]))->not->toContain('lock in share mode')
        // The closing source type is a bound value, never a literal in the text.
        ->and($statements[0])->not->toContain('year_close')
        ->and(array_values(array_filter($log[0]['bindings'], static fn (mixed $binding): bool => $binding === 'year_close')))->toBe(['year_close', 'year_close']);
});

it('reads the profit sums through an index of the journal, never a bare scan of the lines (E-1 stand-in half)', function () {
    $w = stmRdWorld();
    stmPost('2026-03-09', $w['expense'], $w['cash'], '1.0000');

    $plan = implode("\n", stmRdPlan(fn () => stmRdReads()->profitSumsUnlocked([['2026-03-01', '2026-03-31']], null)));

    expect($plan)->toMatch('/USING (COVERING )?INDEX/')
        ->and(preg_match('/\bSCAN (l|journal_lines)\b(?! USING)/', $plan))->toBe(0);
});

// ---- C3: the general ledger's one statement (R2.3) ------------------------

/**
 * Cash lines around the range 2026-03-01 to 2026-03-31: one before it, two entries on one date, one entry with two cash
 * lines, a credit, and one after the range. Numbers JE-000001 to JE-000006 in this order.
 *
 * @return array<string, mixed>
 */
function stmRdLedgerWorld(): array
{
    $w = stmRdWorld();

    stmPost('2026-02-05', $w['cash'], $w['sales'], '100.0000');
    stmPost('2026-03-05', $w['cash'], $w['sales'], '10.0000');
    stmPost('2026-03-05', $w['cash'], $w['sales'], '20.0000');
    jrnPost([
        'source_type' => 'manual',
        'source_id' => null,
        'entry_date' => '2026-03-10',
        'description' => 'Two cash lines',
        'lines' => [
            ['account_id' => $w['cash'], 'debit' => '5.0000', 'memo' => 'first'],
            ['account_id' => $w['cash'], 'debit' => '7.0000', 'memo' => 'second'],
            ['account_id' => $w['sales'], 'credit' => '12.0000'],
        ],
    ]);
    stmPost('2026-03-20', $w['sales'], $w['cash'], '4.0000');
    stmPost('2026-04-05', $w['cash'], $w['sales'], '1000.0000');

    return $w;
}

/**
 * @param  array<string, mixed>  $w
 * @param  array{date: string, number: string, line_no: int}|null  $cursor
 * @return array{sums: array<string, string>, rows: list<object>}
 */
function stmRdLedger(array $w, ?array $cursor = null, int $limit = 50, ?string $branch = null, string $from = '2026-03-01', string $to = '2026-03-31'): array
{
    return stmRdReads()->ledgerPageUnlocked((string) $w['cash'], $from, $to, $branch, $cursor, $limit);
}

/**
 * @param  array{rows: list<object>}  $page
 * @return list<string>
 */
function stmRdRowKeys(array $page): array
{
    return array_map(static fn (object $row): string => $row->entry_number.'/'.$row->line_no, $page['rows']);
}

it('returns the range\'s lines oldest first by date, number and line, with the six sums (AC-28, R2.3)', function () {
    $w = stmRdLedgerWorld();
    $page = stmRdLedger($w);

    expect(stmRdRowKeys($page))->toBe(['JE-000002/1', 'JE-000003/1', 'JE-000004/1', 'JE-000004/2', 'JE-000005/2'])
        ->and($page['sums'])->toBe([
            'opening_debit' => '100.0000', 'opening_credit' => '0.0000',
            'range_debit' => '42.0000', 'range_credit' => '4.0000',
            'before_debit' => '0.0000', 'before_credit' => '0.0000',
        ])
        ->and(array_map(static fn (object $row): string => (string) Amounts::fromStored($row->debit), $page['rows']))->toBe(['10.0000', '20.0000', '5.0000', '7.0000', '0.0000'])
        ->and(array_map(static fn (object $row): string => (string) Amounts::fromStored($row->credit), $page['rows']))->toBe(['0.0000', '0.0000', '0.0000', '0.0000', '4.0000']);
});

it('yields two rows for an entry that carries two lines on the account (AC-27)', function () {
    $page = stmRdLedger(stmRdLedgerWorld());
    $same = array_values(array_filter($page['rows'], static fn (object $row): bool => $row->entry_number === 'JE-000004'));

    expect($same)->toHaveCount(2)
        ->and([(string) $same[0]->memo, (string) $same[1]->memo])->toBe(['first', 'second'])
        ->and((string) $same[0]->entry_id)->toBe((string) $same[1]->entry_id)
        ->and((string) $same[0]->entry_status)->toBe('posted')
        ->and((string) $same[0]->entry_description)->toBe('Two cash lines');
});

it('selects exactly the columns AC-27 shows and nothing of the poster, the fingerprint or the other dimensions (AC-55, D-30)', function () {
    $w = stmRdLedgerWorld();
    $columns = array_keys((array) stmRdLedger($w)['rows'][0]);
    sort($columns);

    expect($columns)->toBe([
        'branch_id', 'credit', 'debit', 'entry_date', 'entry_description', 'entry_id', 'entry_number', 'entry_status',
        'line_no', 'memo', 'reversal_of_id', 'reversed_by_id', 'source_id', 'source_type',
    ]);

    $sql = cashCompiled(fn () => stmRdLedger($w, null, 3))[0];

    foreach (['posted_by', 'payload_fingerprint', 'posted_at', 'customer_id', 'supplier_id', 'employee_id', 'product_id', 'location_id', 'department_id', 'created_by'] as $forbidden) {
        expect($sql)->not->toContain($forbidden);
    }
});

it('pages by the cursor at each of its three tie levels and never repeats a line (AC-29)', function () {
    $w = stmRdLedgerWorld();

    // Same date, a different number: after JE-000002 the next is JE-000003.
    $byNumber = stmRdLedger($w, ['date' => '2026-03-05', 'number' => 'JE-000002', 'line_no' => 1]);
    // Same number, a different line: after line 1 of JE-000004 the next is its line 2. M10: `>=` in the last level repeats line 1.
    $byLine = stmRdLedger($w, ['date' => '2026-03-10', 'number' => 'JE-000004', 'line_no' => 1]);
    // A later date.
    $byDate = stmRdLedger($w, ['date' => '2026-03-10', 'number' => 'JE-000004', 'line_no' => 2]);

    expect(stmRdRowKeys($byNumber))->toBe(['JE-000003/1', 'JE-000004/1', 'JE-000004/2', 'JE-000005/2'])
        ->and(stmRdRowKeys($byLine))->toBe(['JE-000004/2', 'JE-000005/2'])
        ->and(stmRdRowKeys($byDate))->toBe(['JE-000005/2']);
});

it('sums the range\'s lines at or before the cursor as the balance the page continues from (AC-28, AC-29)', function () {
    $w = stmRdLedgerWorld();

    $afterTwo = stmRdLedger($w, ['date' => '2026-03-05', 'number' => 'JE-000003', 'line_no' => 1]);
    $insideEntry = stmRdLedger($w, ['date' => '2026-03-10', 'number' => 'JE-000004', 'line_no' => 1]);

    expect($afterTwo['sums']['before_debit'])->toBe('30.0000')
        ->and($afterTwo['sums']['before_credit'])->toBe('0.0000')
        ->and($insideEntry['sums']['before_debit'])->toBe('35.0000')
        ->and($insideEntry['sums']['before_credit'])->toBe('0.0000')
        // The opening and range sums do not move with the cursor.
        ->and($insideEntry['sums']['opening_debit'])->toBe('100.0000')
        ->and($insideEntry['sums']['range_debit'])->toBe('42.0000')
        ->and($insideEntry['sums']['range_credit'])->toBe('4.0000');
});

it('treats a cursor before the range as the whole range and one at or after its last row as an empty page (AC-29)', function () {
    $w = stmRdLedgerWorld();

    $before = stmRdLedger($w, ['date' => '2026-02-05', 'number' => 'JE-000001', 'line_no' => 1]);
    $atLast = stmRdLedger($w, ['date' => '2026-03-20', 'number' => 'JE-000005', 'line_no' => 2]);
    $after = stmRdLedger($w, ['date' => '2026-05-01', 'number' => 'JE-000099', 'line_no' => 1]);

    expect(stmRdRowKeys($before))->toBe(['JE-000002/1', 'JE-000003/1', 'JE-000004/1', 'JE-000004/2', 'JE-000005/2'])
        ->and($before['sums']['before_debit'])->toBe('0.0000')
        ->and($before['sums']['before_credit'])->toBe('0.0000')
        ->and($atLast['rows'])->toBe([])
        ->and($atLast['sums']['before_debit'])->toBe('42.0000')
        ->and($atLast['sums']['before_credit'])->toBe('4.0000')
        ->and($after['rows'])->toBe([])
        ->and($after['sums']['before_debit'])->toBe('42.0000')
        ->and($after['sums']['range_debit'])->toBe('42.0000');
});

it('bounds a page by its limit and the concatenation of the pages is the whole range (AC-29)', function () {
    $w = stmRdLedgerWorld();

    $seen = [];
    $cursor = null;

    for ($guard = 0; $guard < 10; $guard++) {
        // The caller asks for one more than it shows: here a page of two.
        $page = stmRdLedger($w, $cursor, 3);
        $shown = array_slice($page['rows'], 0, 2);
        $seen = [...$seen, ...stmRdRowKeys(['rows' => $shown])];

        if (count($page['rows']) <= 2) {
            break;
        }

        $last = $shown[1];
        $cursor = ['date' => (string) $last->entry_date, 'number' => (string) $last->entry_number, 'line_no' => (int) $last->line_no];
    }

    expect($seen)->toBe(stmRdRowKeys(stmRdLedger($w)))
        ->and(count(stmRdLedger($w, null, 2)['rows']))->toBe(2);
});

it('answers an empty range with the sums and no row, never an error (AC-30)', function () {
    $w = stmRdLedgerWorld();

    $empty = stmRdLedger($w, null, 50, null, '2026-06-01', '2026-06-30');
    $none = stmRdReads()->ledgerPageUnlocked($w['other'], '2026-03-01', '2026-03-31', null, null, 50);

    expect($empty['rows'])->toBe([])
        ->and($empty['sums']['opening_debit'])->toBe('1142.0000')
        ->and($empty['sums']['range_debit'])->toBe('0.0000')
        ->and($empty['sums']['range_credit'])->toBe('0.0000')
        ->and($none['rows'])->toBe([])
        ->and($none['sums'])->toBe([
            'opening_debit' => '0.0000', 'opening_credit' => '0.0000', 'range_debit' => '0.0000',
            'range_credit' => '0.0000', 'before_debit' => '0.0000', 'before_credit' => '0.0000',
        ]);
});

it('never counts a draft, and counts a reversed original and its reversal (AC-1)', function () {
    $w = stmRdWorld();

    $original = stmPost('2026-03-05', $w['cash'], $w['sales'], '70.0000');
    jrnReverse($original->id, '2026-03-20', 'Customer returned the goods');
    CashSeed::entry($w['periods'][3], '2026-03-11', [[$w['cash'], '999.0000', '0.0000'], [$w['sales'], '0.0000', '999.0000']], 'draft');

    $page = stmRdLedger($w);

    expect(stmRdRowKeys($page))->toBe(['JE-000001/1', 'JE-000002/1'])
        ->and((string) $page['rows'][0]->entry_status)->toBe('reversed')
        ->and((string) $page['rows'][1]->reversal_of_id)->toBe($original->id)
        ->and($page['sums']['range_debit'])->toBe('70.0000')
        ->and($page['sums']['range_credit'])->toBe('70.0000');
});

it('reads a line\'s effective branch and filters the page and the sums by it (AC-10, AC-27)', function () {
    $w = stmRdWorld();
    $b1 = stmBranch();
    $b2 = stmBranch();

    stmPost('2026-03-05', $w['cash'], $w['sales'], '10.0000', [], $b1);
    stmPost('2026-03-06', $w['cash'], $w['sales'], '20.0000', ['branch_id' => $b2]);
    stmPost('2026-03-07', $w['cash'], $w['sales'], '40.0000', ['branch_id' => $b2], $b1);
    stmPost('2026-03-08', $w['cash'], $w['sales'], '80.0000');

    $all = stmRdLedger($w);
    $one = stmRdLedger($w, null, 50, $b1);
    $two = stmRdLedger($w, null, 50, $b2);

    expect(array_map(static fn (object $row): ?string => $row->branch_id, $all['rows']))->toBe([$b1, $b2, $b1, null])
        ->and(stmRdRowKeys($one))->toBe(['JE-000001/1', 'JE-000003/1'])
        ->and($one['sums']['range_debit'])->toBe('50.0000')
        ->and(stmRdRowKeys($two))->toBe(['JE-000002/1'])
        ->and($two['sums']['range_debit'])->toBe('20.0000')
        ->and(stmRdLedger($w, null, 50, strtoupper((string) Str::ulid()))['rows'])->toBe([]);
});

it('keeps the ledger sums exact for amounts that are not exact binary fractions', function () {
    $w = stmRdWorld();

    foreach (['0.1000', '0.2000', '0.0003'] as $amount) {
        stmPost('2026-03-10', $w['cash'], $w['sales'], $amount);
    }

    stmPost('2026-03-12', $w['cash'], $w['sales'], '1234567.8901');

    $page = stmRdLedger($w);

    expect($page['sums']['range_debit'])->toBe('1234568.1904')
        ->and($page['sums']['before_debit'])->toBe('0.0000')
        ->and(array_map(static fn (object $row): string => Amounts::fromStored($row->debit), $page['rows']))->toBe(['0.1000', '0.2000', '0.0003', '1234567.8901']);
});

it('sends exactly one statement for a page and its balances, bounded by the limit, with no lock (AC-16, AC-31, AC-53)', function () {
    $w = stmRdLedgerWorld();
    $cursor = ['date' => '2026-03-05', 'number' => 'JE-000003', 'line_no' => 1];

    [$statements, $thrown] = cashStatements(fn () => stmRdLedger($w, $cursor, 3));
    [$plain] = cashStatements(fn () => stmRdLedger($w, null, 3));
    $engine = cashCompiled(fn () => stmRdLedger($w, $cursor, 3, 'B'.str_repeat('0', 25)));
    $standIn = FinanceSeed::connection()->pretend(fn () => stmRdLedger($w, null, 3))[0]['query'];

    expect($thrown)->toBeNull()
        ->and($statements)->toHaveCount(1)
        ->and($plain)->toHaveCount(1)
        ->and($engine)->toHaveCount(1);

    foreach ([strtolower($engine[0]), strtolower($standIn)] as $sql) {
        // The aggregate and the page are two derived tables of one statement, the page bounded by its limit.
        expect(str_contains($sql, ' as `s`') || str_contains($sql, ' as "s"'))->toBeTrue();
        expect($sql)->toContain('limit 3')
            ->and($sql)->toContain('1 = 1')
            ->and($sql)->toContain('sum(')
            ->and($sql)->not->toContain('for update')
            ->and($sql)->not->toContain('lock in share mode')
            ->and($sql)->not->toContain('cast(');
    }
});

it('reads the account\'s lines through the (account_id, entry_id) index, the page bounded by its limit (E-2 stand-in half)', function () {
    $w = stmRdLedgerWorld();

    $plan = implode("\n", stmRdPlan(fn () => stmRdLedger($w, ['date' => '2026-03-05', 'number' => 'JE-000003', 'line_no' => 1], 3)));

    expect($plan)->toContain('journal_lines_account_id_entry_id_index');
});
