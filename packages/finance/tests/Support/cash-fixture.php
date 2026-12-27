<?php

use Flexipos\Contracts\Finance\AccountRefused;
use Flexipos\Contracts\Finance\PostingRefused;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use PHPUnit\Framework\Assert;

/*
|--------------------------------------------------------------------------
| File-scope helpers shared by the cash and bank tests (T-042 plan step A2)
|--------------------------------------------------------------------------
|
| `require_once`d next to `finance-fixture.php`. Every function name starts
| `cash` so it cannot collide with another file's helpers (Pest declares them
| globally).
*/

require_once __DIR__.'/finance-fixture.php';

/**
 * A year of open periods, the ledger accounts a financial account may map to,
 * an equity account for an opening offset, and an actor who is a live employee.
 *
 * @return array{periods: array<int, string>, year: string, cash: string, bank: string, till: string, equity: string, sales: string, actor: string}
 */
function cashWorld(string $yearStart = '2026-01-01'): array
{
    $year = FinanceSeed::fiscalYear($yearStart);

    return [
        'year' => $year['id'],
        'periods' => $year['periods'],
        'cash' => FinanceSeed::account('1010', ['subtype' => 'cash']),
        'till' => FinanceSeed::account('1011', ['subtype' => 'cash']),
        'bank' => FinanceSeed::account('1020', ['subtype' => 'bank']),
        'equity' => FinanceSeed::account('3000', ['type' => 'equity', 'normal_balance' => 'credit', 'subtype' => 'capital']),
        'sales' => FinanceSeed::account('4000', ['type' => 'revenue', 'normal_balance' => 'credit', 'subtype' => 'sales']),
        'actor' => FinanceSeed::admin(),
    ];
}

/**
 * The statements `$work` sends to the fixture connection, in order, and what
 * it threw. Every cash test that counts or orders statements reads them
 * through this one helper.
 *
 * @return array{0: list<string>, 1: ?Throwable}
 */
function cashStatements(callable $work): array
{
    $recorder = new class
    {
        public bool $active = true;

        /** @var list<string> */
        public array $log = [];
    };

    FinanceSeed::connection()->listen(function ($query) use ($recorder): void {
        if ($recorder->active) {
            $recorder->log[] = $query->sql;
        }
    });

    $thrown = null;

    try {
        $work();
    } catch (Throwable $caught) {
        $thrown = $caught;
    } finally {
        $recorder->active = false;
    }

    return [$recorder->log, $thrown];
}

/**
 * Statements that name a table, by a case-insensitive word match.
 *
 * @param  list<string>  $statements
 * @return list<string>
 */
function cashStatementsOn(array $statements, string $table): array
{
    return array_values(array_filter(
        $statements,
        static fn (string $sql): bool => preg_match('/\b'.preg_quote($table, '/').'\b/i', $sql) === 1,
    ));
}

/**
 * The statements `$work` would send an engine, compiled by MySQL's grammar and
 * only recorded: the stand-in's own grammar compiles every lock clause to
 * nothing, so this is the one way a test can see `for update` and `lock in
 * share mode`. Nothing executes (`pretend`), so every read answers no row.
 *
 * @return list<string>
 */
function cashCompiled(callable $work): array
{
    $connection = FinanceSeed::connection();
    $standIn = $connection->getQueryGrammar();
    $connection->setQueryGrammar(new MySqlGrammar($connection));

    try {
        $log = $connection->pretend($work);
    } finally {
        $connection->setQueryGrammar($standIn);
    }

    return array_map(static fn (array $entry): string => (string) $entry['query'], $log);
}

/**
 * What a refusal must leave untouched: the cash, journal and audit counts and
 * the next journal number.
 *
 * @return array{accounts: int, legs: int, entries: int, lines: int, audit: int, next: int}
 */
function cashState(): array
{
    $connection = FinanceSeed::connection();

    return [
        'accounts' => $connection->table('financial_accounts')->count(),
        'legs' => $connection->table('bank_transactions')->count(),
        'entries' => $connection->table('journal_entries')->count(),
        'lines' => $connection->table('journal_lines')->count(),
        'audit' => $connection->table('audit_logs')->count(),
        'next' => (int) $connection->table('number_sequences')->where('document_type', 'journal_entry')->value('next_number'),
    ];
}

/**
 * The refusal a call ends in, whichever of the three refusal types it is. It
 * fails the test when nothing is thrown.
 */
function cashRefusal(callable $call): FinanceRefused|AccountRefused|PostingRefused
{
    try {
        $call();
    } catch (FinanceRefused|AccountRefused|PostingRefused $refused) {
        return $refused;
    }

    Assert::fail('The call was expected to be refused and succeeded.');
}

/**
 * The statements `$work` sends, split at the first transaction it opens:
 * `[before the BEGIN, after the BEGIN, what it threw]`. The stand-in logs no
 * statement for the BEGIN itself, so the event is the only marker. The fourth
 * element holds the bindings of each statement after the BEGIN, in the same
 * order, so a test can see which ids a lock was taken on.
 *
 * @return array{0: list<string>, 1: list<string>, 2: ?Throwable, 3: list<list<mixed>>}
 */
function cashStatementsAroundTransaction(callable $work): array
{
    $recorder = new class
    {
        public bool $active = true;

        public bool $begun = false;

        /** @var list<string> */
        public array $before = [];

        /** @var list<string> */
        public array $after = [];

        /** @var list<list<mixed>> */
        public array $bindings = [];
    };

    $connection = FinanceSeed::connection();

    $connection->listen(function ($query) use ($recorder): void {
        if ($recorder->active) {
            if ($recorder->begun) {
                $recorder->after[] = $query->sql;
                $recorder->bindings[] = $query->bindings;
            } else {
                $recorder->before[] = $query->sql;
            }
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
    } catch (Throwable $caught) {
        $thrown = $caught;
    } finally {
        $recorder->active = false;
    }

    return [$recorder->before, $recorder->after, $thrown, $recorder->bindings];
}
