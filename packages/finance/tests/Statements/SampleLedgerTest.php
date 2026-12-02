<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Statements;

use Brick\Math\BigDecimal;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| The sample ledger fixture proves itself (T-049 plan step D0)
|--------------------------------------------------------------------------
|
| Every worked example of the spec is read against this ledger, so the ledger
| itself is checked first, **directly from the tables** and through no report:
| the ten entries and their numbers, the reversal pair, the two periods, the
| balance of every entry and the hand-checked totals. The totals the spec calls
| "debits and credits" are the trial balance's columns: each account's net
| placed on the side it falls on (21000.0000 as at 2026-01-31, 22000.0000 as at
| 2026-02-28).
*/

uses(TestCase::class);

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

/**
 * The columns of a trial balance as at a date, from the tables: [total of the debit nets, total of the credit nets].
 *
 * @return array{0: string, 1: string}
 */
function stmSampleColumns(string $asAt): array
{
    $nets = [];

    $lines = FinanceSeed::connection()->table('journal_lines as l')
        ->join('journal_entries as e', 'e.id', '=', 'l.entry_id')
        ->where('e.status', '<>', 'draft')
        ->where('e.entry_date', '<=', $asAt)
        ->get(['l.account_id', 'l.debit', 'l.credit']);

    foreach ($lines as $line) {
        $nets[(string) $line->account_id] = ($nets[(string) $line->account_id] ?? BigDecimal::zero())
            ->plus(BigDecimal::of(sprintf('%.4F', (float) $line->debit)))
            ->minus(BigDecimal::of(sprintf('%.4F', (float) $line->credit)));
    }

    $debit = BigDecimal::zero();
    $credit = BigDecimal::zero();

    foreach ($nets as $net) {
        if ($net->isPositive()) {
            $debit = $debit->plus($net);
        } elseif ($net->isNegative()) {
            $credit = $credit->plus($net->negated());
        }
    }

    return [(string) $debit->toScale(4), (string) $credit->toScale(4)];
}

it('posts ten entries numbered JE-000001 to JE-000010 in order', function () {
    $s = stmSampleLedger();

    $stored = FinanceSeed::connection()->table('journal_entries')->orderBy('number')->get(['id', 'number', 'entry_date', 'source_type']);

    expect(array_keys($s['entries']))->toBe(['JE-000001', 'JE-000002', 'JE-000003', 'JE-000004', 'JE-000005', 'JE-000006', 'JE-000007', 'JE-000008', 'JE-000009', 'JE-000010'])
        ->and($stored->count())->toBe(10)
        ->and($stored->pluck('number')->all())->toBe(array_keys($s['entries']))
        ->and($stored->pluck('id')->all())->toBe(array_values($s['entries']))
        ->and($stored->pluck('entry_date')->all())->toBe(['2026-01-02', '2026-01-10', '2026-01-15', '2026-01-15', '2026-01-20', '2026-02-05', '2026-02-10', '2026-02-12', '2026-02-20', '2026-02-25'])
        ->and($stored->first()->source_type)->toBe('opening');
});

it('reverses JE-000005 with JE-000008, which copies its branch dimension', function () {
    $s = stmSampleLedger();
    $connection = FinanceSeed::connection();

    $original = $connection->table('journal_entries')->where('id', $s['entries']['JE-000005'])->first();
    $reversal = $connection->table('journal_entries')->where('id', $s['entries']['JE-000008'])->first();

    expect($original->status)->toBe('reversed')
        ->and($original->reversed_by_id)->toBe($s['entries']['JE-000008'])
        ->and($reversal->reversal_of_id)->toBe($s['entries']['JE-000005'])
        ->and($reversal->source_type)->toBe('reversal')
        ->and($reversal->status)->toBe('posted');

    $rent = $connection->table('journal_lines')->where('entry_id', $s['entries']['JE-000008'])->where('account_id', $s['accounts']['6100'])->first();

    expect($rent->branch_id)->toBe($s['branches']['B1'])
        ->and(BigDecimal::of((string) $rent->credit)->isEqualTo('1500.5'))->toBeTrue()
        ->and($connection->table('journal_lines')->where('entry_id', $s['entries']['JE-000010'])->where('account_id', $s['accounts']['6100'])->value('branch_id'))->toBe($s['branches']['B1'])
        ->and($connection->table('journal_lines')->where('entry_id', $s['entries']['JE-000006'])->where('account_id', $s['accounts']['6200'])->value('branch_id'))->toBe($s['branches']['B2']);
});

it('closes P01 before JE-000006 and leaves P02 open', function () {
    $s = stmSampleLedger();

    expect(FinanceSeed::periodRow($s['periods'][1])['status'])->toBe('closed')
        ->and(FinanceSeed::periodRow($s['periods'][2])['status'])->toBe('open')
        ->and(FinanceSeed::yearRow($s['year'])['status'])->toBe('open');

    foreach (['JE-000001', 'JE-000002', 'JE-000003', 'JE-000004', 'JE-000005'] as $number) {
        $entry = FinanceSeed::connection()->table('journal_entries')->where('id', $s['entries'][$number])->first();

        expect($entry->period_id)->toBe($s['periods'][1]);
    }

    foreach (['JE-000006', 'JE-000007', 'JE-000008', 'JE-000009', 'JE-000010'] as $number) {
        $entry = FinanceSeed::connection()->table('journal_entries')->where('id', $s['entries'][$number])->first();

        expect($entry->period_id)->toBe($s['periods'][2]);
    }
});

it('balances every entry and holds fourteen accounts of the spec table', function () {
    $s = stmSampleLedger();
    $connection = FinanceSeed::connection();

    foreach ($connection->table('journal_entries')->get(['id', 'number', 'total_debit', 'total_credit']) as $entry) {
        $lines = $connection->table('journal_lines')->where('entry_id', $entry->id)->get(['debit', 'credit']);
        $debit = BigDecimal::zero();
        $credit = BigDecimal::zero();

        foreach ($lines as $line) {
            $debit = $debit->plus(BigDecimal::of(sprintf('%.4F', (float) $line->debit)));
            $credit = $credit->plus(BigDecimal::of(sprintf('%.4F', (float) $line->credit)));
        }

        expect($debit->isEqualTo($credit))->toBeTrue($entry->number)
            ->and(count($lines))->toBe(2);
    }

    expect($s['accounts'])->toHaveCount(14)
        ->and($connection->table('accounts')->where('is_postable', false)->orderBy('code')->pluck('code')->all())->toBe(['1000', '2000', '3000', '4000', '6000'])
        ->and($connection->table('accounts')->where('code', '6100')->value('parent_id'))->toBe($s['accounts']['6000'])
        ->and((int) $connection->table('accounts')->where('code', '6100')->value('depth'))->toBe(1)
        ->and($connection->table('accounts')->where('code', '5000')->value('parent_id'))->toBeNull();
});

it('has the spec\'s hand-checked totals read directly from the tables', function () {
    stmSampleLedger();

    expect(stmSampleColumns('2026-01-31'))->toBe(['21000.0000', '21000.0000'])
        ->and(stmSampleColumns('2026-02-28'))->toBe(['22000.0000', '22000.0000'])
        ->and(stmSampleColumns('2026-01-14'))->toBe(['14000.0000', '14000.0000']);
});

it('can add a draft that no table-read total counts, and leaves the state of the ledger as it was', function () {
    $s = stmSampleLedger();
    $before = stmState();

    stmDraft($s, '2026-02-15', '6200', '1100', '999.0000');

    expect(stmState()['entries'])->toBe($before['entries'] + 1)
        ->and(stmSampleColumns('2026-02-28'))->toBe(['22000.0000', '22000.0000']);
});
