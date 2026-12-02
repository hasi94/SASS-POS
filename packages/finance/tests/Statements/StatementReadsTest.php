<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Statements;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Accounts\AccountRows;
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
        ->and($rows[4]->deleted_at)->not->toBeNull();
});

it('reads no account from an empty chart (R2.4)', function () {
    expect(stmRdAccounts()->everyAccountUnlocked())->toBe([]);
});

it('finds the one period that contains a day, and none for a day in a gap (R2.4)', function () {
    $year = FinanceSeed::fiscalYear('2026-01-01');

    $rows = stmRdPeriods()->periodsTouchingUnlocked([['2026-02-15', '2026-02-15']]);

    expect(array_map(static fn (object $row): string => (string) $row->id, $rows))->toBe([$year['periods'][2]])
        ->and(stmRdPeriods()->periodsTouchingUnlocked([['2026-02-28', '2026-02-28']]))->toHaveCount(1)
        ->and(stmRdPeriods()->periodsTouchingUnlocked([['2026-03-01', '2026-03-01']])[0]->id)->toBe($year['periods'][3])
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
        ->and(stmRdPeriods()->yearCoveringUnlocked('2026-02-28')?->id)->toBe($open['id'])
        ->and(stmRdPeriods()->yearCoveringUnlocked('2025-06-30')?->id)->toBe($closed['id'])
        ->and(stmRdPeriods()->yearCoveringUnlocked('2025-01-01')?->id)->toBe($closed['id'])
        ->and(stmRdPeriods()->yearCoveringUnlocked('2026-12-31')?->id)->toBe($open['id'])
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

it('keeps the sums exact for amounts that are not exact binary fractions (Ruling 3, stand-in honesty)', function () {
    $w = stmRdWorld();

    // M9: read a sum with a plain string cast instead of Amounts::fromStored, and every line below goes red.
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
