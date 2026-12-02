<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Features;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Features\GetAccount\GetAccount;
use Flexipos\Finance\Features\GetAccount\GetAccountHandler;
use Flexipos\Finance\Features\GetJournalEntry\GetJournalEntry;
use Flexipos\Finance\Features\GetJournalEntry\GetJournalEntryHandler;
use Flexipos\Finance\Features\ListAccounts\ListAccounts;
use Flexipos\Finance\Features\ListAccounts\ListAccountsHandler;
use Flexipos\Finance\Features\ListExpenses\ListExpenses;
use Flexipos\Finance\Features\ListExpenses\ListExpensesHandler;
use Flexipos\Finance\Features\ListFinancialAccounts\ListFinancialAccounts;
use Flexipos\Finance\Features\ListFinancialAccounts\ListFinancialAccountsHandler;
use Flexipos\Finance\Features\ListFiscalPeriods\ListFiscalPeriods;
use Flexipos\Finance\Features\ListFiscalPeriods\ListFiscalPeriodsHandler;
use Flexipos\Finance\Features\ListJournalEntries\ListJournalEntries;
use Flexipos\Finance\Features\ListJournalEntries\ListJournalEntriesHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Support\Authorize;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| The authorization matrix over the four statements, key separation and two
| tenants (T-049 plan step E2; AC-6, AC-53, AC-60)
|--------------------------------------------------------------------------
|
| Each statement needs exactly one key, `finance.reports.view`. For each
| statement and each kind of caller without it:
|
|   - the call is refused `not_permitted`, naming that key and nothing finer,
|     **whatever the body** (a body that is malformed in every way);
|   - **no statement on the chart, the calendar or the journal ran** and **no
|     transaction began** (an `Authorize` placed after the body is read is red),
|     both proven by listeners on the tenant connection;
|   - nothing was written;
|   - the holder of exactly the key is NOT refused `not_permitted` (the control:
|     the cases above would pass against a handler that refuses everyone).
|
| Key separation is proved over every Finance key, read dynamically from
| `FinancePermissions::KEYS`, so a key added later is judged without an edit.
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
 * Every statement with a valid call and a body malformed for it in every way (an unknown key, a bad date, a branch).
 *
 * @return array<string, array{0: callable(?string, array<string, mixed>): mixed, 1: callable(?string): mixed}>
 */
function smxStatements(): array
{
    $junk = ['bogus' => 1, 'as_at' => 'x', 'from' => 'x', 'to' => 'x', 'account_id' => 'x', 'branch_id' => 'x', 'include_zero' => 'x', 'page_size' => 0];

    return [
        'GetTrialBalance' => [
            fn (?string $actor, array $s) => stmTrialBalance(['as_at' => '2026-02-28'], $actor),
            fn (?string $actor) => stmTrialBalance($junk, $actor),
        ],
        'GetGeneralLedger' => [
            fn (?string $actor, array $s) => stmLedger(['account_id' => $s['accounts']['1100'], 'from' => '2026-02-01', 'to' => '2026-02-28'], $actor),
            fn (?string $actor) => stmLedger($junk, $actor),
        ],
        'GetProfitAndLoss' => [
            fn (?string $actor, array $s) => stmProfit(['from' => '2026-02-01', 'to' => '2026-02-28'], $actor),
            fn (?string $actor) => stmProfit($junk, $actor),
        ],
        'GetBalanceSheet' => [
            fn (?string $actor, array $s) => stmSheet(['as_at' => '2026-02-28'], $actor),
            fn (?string $actor) => stmSheet($junk, $actor),
        ],
    ];
}

/**
 * The callers that lack the key.
 *
 * @return array<string, ?string>
 */
function smxCallers(): array
{
    $key = FinancePermissions::REPORTS_VIEW;
    $ghost = FinanceSeed::actor('ghost', $key);
    FinanceSeed::connection()->table('employees')->where('id', $ghost)->update(['deleted_at' => FinanceSeed::NOW]);

    return [
        'no key' => FinanceSeed::nobody(),
        'every other key' => FinanceSeed::actor('others', ...array_values(array_diff(FinancePermissions::KEYS, [$key]))),
        'null actor' => null,
        'a non-id actor' => 'not-an-id',
        'deleted holder' => $ghost,
    ];
}

it('refuses a caller without the key before any chart, calendar or journal statement runs or a transaction begins, whatever the body, for every statement (AC-6, AC-53)', function (string $name, string $callerKind, bool $malformed) {
    [$valid, $junk] = smxStatements()[$name];

    $s = stmSampleLedger();
    $actor = smxCallers()[$callerKind];
    $before = stmState();

    $run = $malformed
        ? stmStatements(fn () => $junk($actor))
        : stmStatements(fn () => $valid($actor, $s));

    expect($run['thrown'])->toBeInstanceOf(FinanceRefused::class)
        ->and($run['thrown']?->reason)->toBe(FinanceRefusal::NotPermitted)
        ->and($run['thrown']?->context)->toBe(['permission' => FinancePermissions::REPORTS_VIEW])
        ->and($run['finance'])->toBe([])
        ->and($run['begun'])->toBeFalse()
        ->and(stmState())->toBe($before);
})->with(function () {
    foreach (array_keys(smxStatements()) as $name) {
        foreach (['no key', 'every other key', 'null actor', 'a non-id actor', 'deleted holder'] as $kind) {
            foreach ([false, true] as $malformed) {
                yield "{$name} / {$kind} / ".($malformed ? 'a malformed body' : 'a valid body') => [$name, $kind, $malformed];
            }
        }
    }
});

it('lets the holder of exactly the key past authorization on every statement (the control)', function (string $name) {
    [$valid] = smxStatements()[$name];

    $s = stmSampleLedger();
    $run = stmStatements(fn () => $valid($s['viewer'], $s));

    expect($run['thrown'])->toBeNull()
        ->and($run['finance'])->not->toBe([])
        ->and($run['begun'])->toBeFalse();
})->with(array_keys(smxStatements()));

it('keeps the keys apart: no other Finance key opens a statement (AC-6)', function () {
    $s = stmSampleLedger();
    $actors = [];

    foreach (FinancePermissions::KEYS as $key) {
        if ($key !== FinancePermissions::REPORTS_VIEW) {
            $actors[$key] = FinanceSeed::actor('x-'.md5($key), $key);
        }
    }

    foreach (smxStatements() as $name => [$valid]) {
        foreach ($actors as $key => $actor) {
            $run = stmStatements(fn () => $valid($actor, $s));

            expect($run['thrown']?->reason)->toBe(FinanceRefusal::NotPermitted, "{$key} must not open {$name}");
        }
    }
});

it('gives a reports-only holder none of the journal, chart, calendar, cash or expense reads, and the reverse (AC-6)', function () {
    $s = stmSampleLedger();
    $holder = $s['viewer'];

    $refused = static function (callable $call): ?FinanceRefusal {
        try {
            $call();
        } catch (FinanceRefused $refused) {
            return $refused->reason;
        }

        return null;
    };

    $entry = $s['entries']['JE-000001'];

    expect($refused(fn () => app(ListJournalEntriesHandler::class)->handle(new ListJournalEntries([], null, null, null, null, $holder))))->toBe(FinanceRefusal::NotPermitted)
        ->and($refused(fn () => app(GetJournalEntryHandler::class)->handle(new GetJournalEntry($entry, null, null, null, $holder))))->toBe(FinanceRefusal::NotPermitted)
        ->and($refused(fn () => app(ListAccountsHandler::class)->handle(new ListAccounts([], null, null, null, $holder))))->toBe(FinanceRefusal::NotPermitted)
        ->and($refused(fn () => app(GetAccountHandler::class)->handle(new GetAccount($s['accounts']['1100'], $holder))))->toBe(FinanceRefusal::NotPermitted)
        ->and($refused(fn () => app(ListFiscalPeriodsHandler::class)->handle(new ListFiscalPeriods($s['year'], $holder))))->toBe(FinanceRefusal::NotPermitted)
        ->and($refused(fn () => app(ListFinancialAccountsHandler::class)->handle(new ListFinancialAccounts([], null, null, null, $holder))))->toBe(FinanceRefusal::NotPermitted)
        ->and($refused(fn () => app(ListExpensesHandler::class)->handle(new ListExpenses([], null, null, null, $holder))))->toBe(FinanceRefusal::NotPermitted);

    // The reverse: the journal, chart, calendar, cash and expense keys together open no statement.
    $rest = FinanceSeed::actor('rest-all', ...array_values(array_diff(FinancePermissions::KEYS, [FinancePermissions::REPORTS_VIEW])));

    foreach (smxStatements() as $name => [$valid]) {
        expect(stmStatements(fn () => $valid($rest, $s))['thrown']?->reason)->toBe(FinanceRefusal::NotPermitted, "the other Finance keys must not open {$name}");
    }
});

it('says the reports key allows exactly itself, and every other key exactly itself (AC-6)', function () {
    stmSampleLedger();
    $authorize = app(Authorize::class);

    foreach (FinancePermissions::KEYS as $key) {
        $actor = FinanceSeed::actor('only-'.md5($key), $key);

        foreach (FinancePermissions::KEYS as $other) {
            if ($key !== FinancePermissions::REPORTS_VIEW && $other !== FinancePermissions::REPORTS_VIEW) {
                continue;
            }

            expect($authorize->allows($actor, $other))->toBe($other === $key, "{$key} alone, asked for {$other}");
        }
    }
});

it('keeps two tenants apart: each tenant\'s four reports carry only its own rows, accounts and fiscal year, and no statement names a database (AC-60)', function () {
    $a = stmSampleLedger();

    $report = static function (array $s): array {
        return [
            stmTrialBalance(['as_at' => '2026-02-28'], $s['viewer'])->toArray(),
            stmLedger(['account_id' => $s['accounts']['1100'], 'from' => '2026-02-01', 'to' => '2026-02-28'], $s['viewer'])->toArray(),
            stmProfit(['from' => '2026-01-01', 'to' => '2026-02-28'], $s['viewer'])->toArray(),
            stmSheet(['as_at' => '2026-02-28'], $s['viewer'])->toArray(),
        ];
    };

    $reportsA = $report($a);
    $stateA = stmState();

    AccessTenantFixture::switchTo('tenant-b');
    FinanceSeed::clearSeed();

    // A different ledger: a year that starts in another month, two accounts and one entry.
    $year = FinanceSeed::fiscalYear('2025-07-01');
    $cash = FinanceSeed::account('1100', ['name' => 'B cash', 'type' => 'asset', 'subtype' => 'cash']);
    $sales = FinanceSeed::account('4100', ['name' => 'B sales', 'type' => 'revenue', 'subtype' => 'sales', 'normal_balance' => 'credit']);
    stmPost('2026-02-10', $cash, $sales, '75.0000');

    $b = [
        'viewer' => FinanceSeed::actor('stm-b-viewer', FinancePermissions::REPORTS_VIEW),
        'accounts' => ['1100' => $cash, '4100' => $sales],
    ];

    $run = stmStatements(fn () => $report($b));
    $reportsB = $report($b);

    expect($run['thrown'])->toBeNull()
        ->and(array_map(static fn (array $row): string => $row['code'], $reportsB[0]['rows']))->toBe(['1100', '4100'])
        ->and($reportsB[0]['total_debit'])->toBe('75.0000')
        ->and($reportsB[1]['closing_balance'])->toBe('75.0000')
        ->and(count($reportsB[1]['rows']))->toBe(1)
        ->and($reportsB[2]['net_profit'])->toBe(['current' => '75.0000'])
        ->and($reportsB[3]['fiscal_year_id'])->toBe($year['id'])
        ->and($reportsB[3]['fiscal_year_id'])->not->toBe($reportsA[3]['fiscal_year_id'])
        ->and($reportsB[3]['total_assets'])->toBe('75.0000');

    // No account, entry or year of the first tenant appears anywhere in the second tenant's answers.
    $encoded = (string) json_encode($reportsB);

    foreach ([...array_values($a['accounts']), ...array_values($a['entries']), $a['year'], $a['branches']['B1']] as $id) {
        expect(str_contains($encoded, $id))->toBeFalse();
    }

    // No statement of any report names a database or a schema: the connection is the boundary.
    foreach (array_merge($run['finance'], $run['other']) as $sql) {
        expect(preg_match('/\b(?:from|join)\s+[`"]?\w+[`"]?\.[`"]?\w+/i', $sql))->toBe(0)
            ->and(strtolower($sql))->not->toContain('information_schema');
    }

    AccessTenantFixture::switchTo('tenant-a');

    expect(stmState())->toBe($stateA)
        ->and($report($a))->toBe($reportsA);
});
