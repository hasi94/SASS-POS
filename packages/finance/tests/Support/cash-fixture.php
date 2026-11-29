<?php

use Flexipos\Finance\Tests\Support\FinanceSeed;
use Illuminate\Database\Query\Grammars\MySqlGrammar;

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
