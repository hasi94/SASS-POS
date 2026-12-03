<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Statements;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| QA measurement: the four reports on a large ledger (T-049 plan step F4,
| AC-58)
|--------------------------------------------------------------------------
|
| A MEASUREMENT, NOT AN ASSERTION. It is skipped unless `QA_STATEMENT_TIMING_STAGES` is set to a comma list of entry counts
| (for example `10000,50000,100000,250000`); it then builds the ledger in stages, straight into the tables (two lines an entry,
| balanced, 265 accounts on a three-level chart, a fifth of the entries touching one busy cash account), times each report after
| every stage and appends one JSON line per measurement to the file named by `QA_STATEMENT_TIMING_OUT`.
|
| It runs on the SQLite stand-in with no ANALYZE: the figures are the stand-in's, not the production engine's (E-5 stays
| [ENGINE] and NOT VERIFIED). Nothing here asserts a time.
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/qa-statement-fixture.php';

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
 * The milliseconds of each repetition of `$work`, smallest first.
 *
 * @return list<float>
 */
function qaStmTimes(callable $work, int $repetitions = 3): array
{
    $times = [];

    for ($i = 0; $i < $repetitions; $i++) {
        $start = hrtime(true);
        $work();
        $times[] = round((hrtime(true) - $start) / 1_000_000, 1);
    }

    sort($times);

    return $times;
}

it('times the four reports on a ledger built in stages (a measurement; set QA_STATEMENT_TIMING_STAGES to run it)', function () {
    $stages = array_map('intval', array_filter(explode(',', (string) getenv('QA_STATEMENT_TIMING_STAGES'))));
    $out = (string) getenv('QA_STATEMENT_TIMING_OUT');
    $connection = FinanceSeed::connection();

    // The chart: five roots, four sub-headers each, twelve leaves under each sub-header.
    $chart = [];
    $leaves = array_fill(1, 5, []);
    $types = [1 => ['asset', 'cash'], 2 => ['liability', 'payable'], 3 => ['equity', 'capital'], 4 => ['revenue', 'sales'], 5 => ['expense', 'operating_expense']];

    foreach ($types as $t => [$type, $subtype]) {
        $chart[] = [$t.'000', 'Root '.$t, $type, null, null, false];

        for ($s = 1; $s <= 4; $s++) {
            $chart[] = [$t.$s.'00', 'Group '.$t.$s, $type, null, $t.'000', false];

            for ($k = 1; $k <= 12; $k++) {
                $code = $t.$s.sprintf('%02d', $k);
                $chart[] = [$code, 'Leaf '.$code, $type, $subtype, $t.$s.'00', true];
                $leaves[$t][] = $code;
            }
        }
    }

    $w = qaStmWorld($chart);
    $accounts = $w['accounts'];
    mt_srand(49);

    $built = 0;
    $now = FinanceSeed::NOW;

    foreach ($stages as $target) {
        $connection->transaction(function () use (&$built, $target, $connection, $leaves, $accounts, $w, $now): void {
            $entries = [];
            $lines = [];

            for (; $built < $target; $built++) {
                $n = $built + 1;
                $id = 'QA'.str_pad((string) $n, 24, '0', STR_PAD_LEFT);
                $day = mt_rand(0, 364);
                $date = date('Y-m-d', (int) strtotime('2026-01-01 +'.$day.' days'));
                $debitCode = mt_rand(1, 5) === 1 ? '1101' : ($leaves[mt_rand(0, 1) === 0 ? 1 : 5][mt_rand(0, 47)]);
                $creditCode = $leaves[mt_rand(2, 4)][mt_rand(0, 47)];
                $amount = sprintf('%d.%02d00', mt_rand(1, 99999), mt_rand(0, 99));

                $entries[] = [
                    'id' => $id, 'number' => 'QA-'.str_pad((string) $n, 9, '0', STR_PAD_LEFT), 'entry_date' => $date,
                    'period_id' => $w['periods'][(int) substr($date, 5, 2)], 'branch_id' => null, 'source_type' => 'manual', 'source_id' => null,
                    'source_purpose' => null, 'status' => 'posted', 'total_debit' => $amount, 'total_credit' => $amount, 'description' => null,
                    'reversal_of_id' => null, 'reversed_by_id' => null, 'payload_fingerprint' => str_repeat('0', 64), 'posted_at' => $now,
                    'posted_by' => null, 'is_auto' => true, 'created_by' => null, 'created_at' => $now, 'updated_at' => $now,
                ];
                $lines[] = ['id' => 'QB'.str_pad((string) $n, 23, '0', STR_PAD_LEFT).'1', 'entry_id' => $id, 'line_no' => 1, 'account_id' => $accounts[$debitCode], 'debit' => $amount, 'credit' => '0.0000', 'created_at' => $now];
                $lines[] = ['id' => 'QB'.str_pad((string) $n, 23, '0', STR_PAD_LEFT).'2', 'entry_id' => $id, 'line_no' => 2, 'account_id' => $accounts[$creditCode], 'debit' => '0.0000', 'credit' => $amount, 'created_at' => $now];

                if (count($entries) === 40) {
                    $connection->table('journal_entries')->insert($entries);
                    $connection->table('journal_lines')->insert($lines);
                    $entries = [];
                    $lines = [];
                }
            }

            if ($entries !== []) {
                $connection->table('journal_entries')->insert($entries);
                $connection->table('journal_lines')->insert($lines);
            }
        });

        $cash = $accounts['1101'];
        $cursor = ['after_entry_date' => '2026-12-01', 'after_number' => 'QA-'.str_pad((string) intdiv($target, 2), 9, '0', STR_PAD_LEFT), 'after_line_no' => 1];
        $reports = [
            'trial_balance_as_at' => fn () => stmTrialBalance(['as_at' => '2026-12-31'], $w['viewer']),
            'trial_balance_period_month' => fn () => stmTrialBalance(['from' => '2026-06-01', 'to' => '2026-06-30'], $w['viewer']),
            'trial_balance_period_year' => fn () => stmTrialBalance(['from' => '2026-01-01', 'to' => '2026-12-31'], $w['viewer']),
            'profit_and_loss_year' => fn () => stmProfit(['from' => '2026-01-01', 'to' => '2026-12-31'], $w['viewer']),
            'profit_and_loss_year_with_comparison' => fn () => stmProfit(['from' => '2026-07-01', 'to' => '2026-12-31', 'compare_from' => '2026-01-01', 'compare_to' => '2026-06-30'], $w['viewer']),
            'balance_sheet' => fn () => stmSheet(['as_at' => '2026-12-31'], $w['viewer']),
            'general_ledger_busy_account_first_page' => fn () => stmLedger(['account_id' => $cash, 'from' => '2026-01-01', 'to' => '2026-12-31'], $w['viewer']),
            'general_ledger_busy_account_deep_page' => fn () => stmLedger(['account_id' => $cash, 'from' => '2026-01-01', 'to' => '2026-12-31'] + $cursor, $w['viewer']),
            'general_ledger_ordinary_account_year' => fn () => stmLedger(['account_id' => $accounts['4101'], 'from' => '2026-01-01', 'to' => '2026-12-31'], $w['viewer']),
        ];

        $lineCount = (int) $connection->table('journal_lines')->count();
        $busy = (int) $connection->table('journal_lines')->where('account_id', $cash)->count();

        foreach ($reports as $name => $report) {
            $times = qaStmTimes($report);
            $statements = stmStatements($report);
            $result = $report()->toArray();
            $rows = isset($result['rows']) && is_array($result['rows']) ? count($result['rows']) : null;

            $line = json_encode([
                'entries' => $target, 'lines' => $lineCount, 'busy_account_lines' => $busy, 'report' => $name,
                'ms_each_run_ascending' => $times, 'ms_median' => $times[1], 'finance_statements' => count($statements['finance']), 'rows_returned' => $rows,
                'accounts' => 265,
            ]);

            if ($out !== '') {
                file_put_contents($out, $line."\n", FILE_APPEND);
            }
        }
    }

    expect($stages)->not->toBe([]);
})->skip(fn (): bool => (string) getenv('QA_STATEMENT_TIMING_STAGES') === '', 'a measurement, run on demand with QA_STATEMENT_TIMING_STAGES');
