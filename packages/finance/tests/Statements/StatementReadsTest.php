<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Statements;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Accounts\AccountRows;
use Flexipos\Finance\Periods\PeriodRows;
use Flexipos\Finance\Tests\Support\FinanceSeed;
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
