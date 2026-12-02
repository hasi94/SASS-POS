<?php

use Brick\Math\BigDecimal;
use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Contracts\Finance\PostedEntry;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Features\GetBalanceSheet\GetBalanceSheet;
use Flexipos\Finance\Features\GetBalanceSheet\GetBalanceSheetHandler;
use Flexipos\Finance\Features\GetBalanceSheet\GetBalanceSheetResult;
use Flexipos\Finance\Features\GetGeneralLedger\GetGeneralLedger;
use Flexipos\Finance\Features\GetGeneralLedger\GetGeneralLedgerHandler;
use Flexipos\Finance\Features\GetGeneralLedger\GetGeneralLedgerResult;
use Flexipos\Finance\Features\GetProfitAndLoss\GetProfitAndLoss;
use Flexipos\Finance\Features\GetProfitAndLoss\GetProfitAndLossHandler;
use Flexipos\Finance\Features\GetProfitAndLoss\GetProfitAndLossResult;
use Flexipos\Finance\Features\GetTrialBalance\GetTrialBalance;
use Flexipos\Finance\Features\GetTrialBalance\GetTrialBalanceHandler;
use Flexipos\Finance\Features\GetTrialBalance\GetTrialBalanceResult;
use Flexipos\Finance\Features\TransitionFiscalPeriod\TransitionFiscalPeriod;
use Flexipos\Finance\Features\TransitionFiscalPeriod\TransitionFiscalPeriodHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\FinanceRefusals;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| File-scope helpers shared by the financial statements' tests (T-049 plan
| Ruling 7, steps C2 to E2)
|--------------------------------------------------------------------------
|
| `require_once`d next to `journal-fixture.php` and `cash-fixture.php`. Every
| function name starts `stm` so it cannot collide with another file's helpers
| (Pest declares them globally). Postings go through the posting service,
| which is the one writer of the journal; only the cases a service refuses to
| write (a draft, an unbalanced line) are written raw.
*/

require_once __DIR__.'/journal-fixture.php';
require_once __DIR__.'/cash-fixture.php';

/**
 * A branch whose id is upper case, so a line's `branch_id` dimension (always folded) satisfies its foreign key.
 */
function stmBranch(): string
{
    $id = AccessSeed::branch();
    $upper = strtoupper($id);

    if ($upper !== $id) {
        FinanceSeed::connection()->table('branches')->where('id', $id)->update(['id' => $upper]);
    }

    return $upper;
}

/**
 * One two-line `manual` entry through the posting service: `$debit` debited and `$credit` credited with `$amount`.
 * A line branch goes in the line's `branch_id` dimension; an entry branch in `$over['branch_id']`.
 *
 * @param  array<string, mixed>  $over  entry-level keys to add or replace
 */
function stmPost(string $date, string $debit, string $credit, string $amount, array $over = [], ?string $debitBranch = null, ?string $creditBranch = null, ?string $actor = null): PostedEntry
{
    $debitLine = ['account_id' => $debit, 'debit' => $amount];
    $creditLine = ['account_id' => $credit, 'credit' => $amount];

    if ($debitBranch !== null) {
        $debitLine['branch_id'] = $debitBranch;
    }

    if ($creditBranch !== null) {
        $creditLine['branch_id'] = $creditBranch;
    }

    return jrnPost(array_merge([
        'source_type' => 'manual',
        'source_id' => null,
        'entry_date' => $date,
        'description' => 'Statement fixture '.$date,
        'lines' => [$debitLine, $creditLine],
    ], $over), $actor);
}

/**
 * The spec's sample ledger, built through the existing handlers and the posting service (T-049 Ruling 7): fourteen accounts,
 * fiscal year FY2026 (twelve open periods), two branches and ten entries numbered `JE-000001` to `JE-000010`. Period P01 is
 * closed right after JE-000005 and before JE-000006, so JE-000008 reverses an entry that lies in a closed period; P02 stays open.
 *
 * @return array{accounts: array<array-key, string>, entries: array<string, string>, branches: array{B1: string, B2: string}, year: string, periods: array<int, string>, admin: string, viewer: string}
 */
function stmSampleLedger(): array
{
    $year = FinanceSeed::fiscalYear('2026-01-01');
    $b1 = stmBranch();
    $b2 = stmBranch();
    $admin = FinanceSeed::admin();
    $viewer = FinanceSeed::actor('stm-viewer', FinancePermissions::REPORTS_VIEW);

    // Code, name, type, subtype, parent code, postable. Children come after their parents so `path` and `depth` are right.
    $chart = [
        ['1000', 'Assets', 'asset', null, null, false],
        ['1100', 'Cash', 'asset', 'cash', '1000', true],
        ['1200', 'Inventory', 'asset', 'inventory', '1000', true],
        ['2000', 'Liabilities', 'liability', null, null, false],
        ['2100', 'Accounts payable', 'liability', 'payable', '2000', true],
        ['3000', 'Equity', 'equity', null, null, false],
        ['3100', 'Capital', 'equity', 'capital', '3000', true],
        ['3200', 'Retained earnings', 'equity', 'retained_earnings', '3000', true],
        ['4000', 'Revenue', 'revenue', null, null, false],
        ['4100', 'Sales', 'revenue', 'sales', '4000', true],
        ['5000', 'Cost of goods sold', 'expense', 'cogs', null, true],
        ['6000', 'Expenses', 'expense', null, null, false],
        ['6100', 'Rent', 'expense', 'operating_expense', '6000', true],
        ['6200', 'Fuel', 'expense', 'operating_expense', '6000', true],
    ];

    $accounts = [];

    foreach ($chart as [$code, $name, $type, $subtype, $parent, $postable]) {
        $overrides = [
            'name' => $name,
            'type' => $type,
            'subtype' => $subtype,
            'normal_balance' => in_array($type, ['asset', 'expense'], true) ? 'debit' : 'credit',
            'parent_id' => $parent === null ? null : $accounts[$parent],
        ];

        $accounts[$code] = $postable ? FinanceSeed::account($code, $overrides) : FinanceSeed::header($code, $overrides);
    }

    $entries = [];
    $post = static function (string $number, PostedEntry $entry) use (&$entries): void {
        $entries[$number] = $entry->id;
    };

    $post('JE-000001', stmPost('2026-01-02', $accounts['1100'], $accounts['3100'], '10000.0000', ['source_type' => 'opening']));
    $post('JE-000002', stmPost('2026-01-10', $accounts['1200'], $accounts['2100'], '4000.0000'));
    $post('JE-000003', stmPost('2026-01-15', $accounts['1100'], $accounts['4100'], '7000.0000'));
    $post('JE-000004', stmPost('2026-01-15', $accounts['5000'], $accounts['1200'], '3000.0000'));
    $post('JE-000005', stmPost('2026-01-20', $accounts['6100'], $accounts['1100'], '1500.5000', [], $b1));

    // P01 is closed here, one step at a time, before the next entry is posted.
    foreach ([['soft_closed', 'open'], ['closed', 'soft_closed']] as [$to, $from]) {
        app(TransitionFiscalPeriodHandler::class)->handle(new TransitionFiscalPeriod($year['periods'][1], ['status' => $to, 'expected_status' => $from], $admin));
    }

    $post('JE-000006', stmPost('2026-02-05', $accounts['6200'], $accounts['1100'], '200.2500', [], $b2));
    $post('JE-000007', stmPost('2026-02-10', $accounts['1100'], $accounts['4100'], '5000.0000'));
    $post('JE-000008', jrnReverse($entries['JE-000005'], '2026-02-12', 'Rent charged in error'));
    $post('JE-000009', stmPost('2026-02-20', $accounts['2100'], $accounts['1100'], '4000.0000'));
    $post('JE-000010', stmPost('2026-02-25', $accounts['6100'], $accounts['1100'], '1500.5000', [], $b1));

    return [
        'accounts' => $accounts,
        'entries' => $entries,
        'branches' => ['B1' => $b1, 'B2' => $b2],
        'year' => $year['id'],
        'periods' => $year['periods'],
        'admin' => $admin,
        'viewer' => $viewer,
    ];
}

/**
 * A `draft` entry with two lines, written raw (nothing in the product creates one): `$amount` debited to the account with
 * `$debitCode` and credited to the one with `$creditCode`. The AC-1 fixture: it must change no figure.
 *
 * @param  array{accounts: array<array-key, string>, periods: array<int, string>}  $s
 */
function stmDraft(array $s, string $date, string $debitCode, string $creditCode, string $amount): string
{
    return CashSeed::entry(
        $s['periods'][(int) substr($date, 5, 2)],
        $date,
        [[$s['accounts'][$debitCode], $amount, '0.0000'], [$s['accounts'][$creditCode], '0.0000', $amount]],
        'draft',
    );
}

/**
 * What a refusal must leave untouched: the journal's counts and next number, and the chart, calendar and audit row counts.
 *
 * @return array<string, int>
 */
function stmState(): array
{
    $connection = FinanceSeed::connection();

    return jrnState() + [
        'accounts' => $connection->table('accounts')->count(),
        'fiscal_years' => $connection->table('fiscal_years')->count(),
        'fiscal_periods' => $connection->table('fiscal_periods')->count(),
        'audit_logs' => $connection->table('audit_logs')->count(),
    ];
}

/**
 * The refusal a call ends in. It fails the test when nothing is thrown.
 */
function stmRefusal(callable $call): FinanceRefused
{
    return FinanceRefusals::capture($call);
}

/**
 * The statements `$work` sends, split into the Finance ones (those naming the chart, the calendar or the journal) and the
 * rest (the permission look-up), with what it threw and whether a transaction began.
 *
 * @return array{finance: list<string>, other: list<string>, thrown: ?FinanceRefused, begun: bool}
 */
function stmStatements(callable $work): array
{
    $recorder = new class
    {
        public bool $active = true;

        public bool $begun = false;

        /** @var list<string> */
        public array $finance = [];

        /** @var list<string> */
        public array $other = [];
    };

    $connection = FinanceSeed::connection();

    $connection->listen(function ($query) use ($recorder): void {
        if (! $recorder->active) {
            return;
        }

        if (preg_match('/\b(?:accounts|fiscal_years|fiscal_periods|journal_entries|journal_lines)\b/i', $query->sql) === 1) {
            $recorder->finance[] = $query->sql;
        } else {
            $recorder->other[] = $query->sql;
        }
    });

    $connection->getEventDispatcher()?->listen(TransactionBeginning::class, function () use ($recorder): void {
        if ($recorder->active) {
            $recorder->begun = true;
        }
    });

    $thrown = null;

    try {
        $work();
    } catch (FinanceRefused $caught) {
        $thrown = $caught;
    } finally {
        $recorder->active = false;
    }

    return ['finance' => $recorder->finance, 'other' => $recorder->other, 'thrown' => $thrown, 'begun' => $recorder->begun];
}

/**
 * @param  array<array-key, mixed>  $body
 */
function stmTrialBalance(array $body, ?string $actor): GetTrialBalanceResult
{
    return app(GetTrialBalanceHandler::class)->handle(new GetTrialBalance($body, $actor));
}

/**
 * @param  array<array-key, mixed>  $body
 */
function stmLedger(array $body, ?string $actor): GetGeneralLedgerResult
{
    return app(GetGeneralLedgerHandler::class)->handle(new GetGeneralLedger($body, $actor));
}

/**
 * @param  array<array-key, mixed>  $body
 */
function stmProfit(array $body, ?string $actor): GetProfitAndLossResult
{
    return app(GetProfitAndLossHandler::class)->handle(new GetProfitAndLoss($body, $actor));
}

/**
 * The year-end closing entry (AC-37, AC-46), posted through the posting service with source type `year_close`: every revenue
 * account debited and every expense account credited by its natural figure for 2026-01-01 to `$date`, and the retained earnings
 * account (3200) taking the difference. The amounts are read from the profit and loss before the entry exists, then posted as strings.
 *
 * @param  array{accounts: array<array-key, string>, admin: string, viewer: string}  $s
 */
function stmYearClose(array $s, string $date): PostedEntry
{
    $report = stmProfit(['from' => '2026-01-01', 'to' => $date], $s['viewer'])->toArray();
    $lines = [];
    $result = BigDecimal::zero();

    foreach (['revenue', 'cost_of_sales', 'operating_expenses'] as $section) {
        foreach ($report[$section] as $row) {
            $amount = BigDecimal::of($row['current']);

            if (! $row['is_postable'] || $amount->isZero()) {
                continue;
            }

            if ($section === 'revenue') {
                $lines[] = ['account_id' => $row['account_id'], 'debit' => (string) $amount];
                $result = $result->plus($amount);
            } else {
                $lines[] = ['account_id' => $row['account_id'], 'credit' => (string) $amount];
                $result = $result->minus($amount);
            }
        }
    }

    $lines[] = $result->isNegative()
        ? ['account_id' => $s['accounts']['3200'], 'debit' => (string) $result->negated()]
        : ['account_id' => $s['accounts']['3200'], 'credit' => (string) $result];

    return jrnPost([
        'source_type' => 'year_close',
        'source_id' => strtoupper((string) Str::ulid()),
        'entry_date' => $date,
        'description' => 'Year-end closing entry',
        'lines' => $lines,
    ], $s['admin']);
}

/**
 * @param  array<array-key, mixed>  $body
 */
function stmSheet(array $body, ?string $actor): GetBalanceSheetResult
{
    return app(GetBalanceSheetHandler::class)->handle(new GetBalanceSheet($body, $actor));
}

/**
 * One raw, unbalanced `posted` entry with a single line (AC-43): nothing the posting service would write, so the ledger no
 * longer balances. Foreign keys are honoured; the stand-in has no CHECK.
 *
 * @param  array{accounts: array<array-key, string>, periods: array<int, string>}  $s
 */
function stmCorruptLine(array $s, string $date, string $code, string $debit, string $credit): string
{
    return CashSeed::entry($s['periods'][(int) substr($date, 5, 2)], $date, [[$s['accounts'][$code], $debit, $credit]]);
}
