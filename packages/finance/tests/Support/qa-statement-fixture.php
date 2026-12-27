<?php

use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Tests\Support\FinanceSeed;

/*
|--------------------------------------------------------------------------
| QA helpers for the financial statements' own probes (T-049 QA)
|--------------------------------------------------------------------------
|
| `require_once`d by the `QaStatement*Test` files next to the developer's
| `statement-fixture.php`, which it builds on. Every function starts `qaStm`
| so it cannot collide with another file's helpers (Pest declares them
| globally). Nothing here writes except through the existing seeds and the
| posting service.
*/

require_once __DIR__.'/statement-fixture.php';

/**
 * A small custom world: fiscal year FY2026 (twelve open periods), the given chart, an admin and a holder of only the reports key.
 *
 * Each chart row is `[code, name, type, subtype, parent code, postable]`; parents come before their children. `$statuses` maps a
 * period's sequence to its status (the others are open).
 *
 * @param  list<array{0: string, 1: string, 2: string, 3: ?string, 4: ?string, 5: bool}>  $chart
 * @param  array<int, string>  $statuses
 * @return array{accounts: array<array-key, string>, year: string, periods: array<int, string>, admin: string, viewer: string}
 */
function qaStmWorld(array $chart, string $yearStart = '2026-01-01', array $statuses = []): array
{
    $year = FinanceSeed::fiscalYear($yearStart, null, [], $statuses);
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

    return [
        'accounts' => $accounts,
        'year' => $year['id'],
        'periods' => $year['periods'],
        'admin' => FinanceSeed::admin(),
        'viewer' => FinanceSeed::actor('qa-viewer', FinancePermissions::REPORTS_VIEW),
    ];
}

/**
 * A trial balance's rows as code => [debit, credit] (as at) or code => the six period figures in order.
 *
 * @param  array<string, mixed>  $report  a trial balance's `toArray()`
 * @return array<array-key, list<string>>
 */
function qaStmTbMap(array $report): array
{
    $map = [];

    /** @var list<array<string, mixed>> $rows */
    $rows = $report['rows'];

    foreach ($rows as $row) {
        $keys = array_key_exists('debit', $row)
            ? ['debit', 'credit']
            : ['opening_debit', 'opening_credit', 'movement_debit', 'movement_credit', 'closing_debit', 'closing_credit'];

        $map[(string) $row['code']] = array_map(static fn (string $key): string => (string) $row[$key], $keys);
    }

    return $map;
}

/**
 * The rows of a profit and loss section or a balance sheet section as code => one figure.
 *
 * @param  list<array<string, mixed>>  $rows
 * @return array<array-key, string>
 */
function qaStmFigures(array $rows, string $key = 'current'): array
{
    $map = [];

    foreach ($rows as $row) {
        $map[(string) $row['code']] = (string) $row[$key];
    }

    return $map;
}

/**
 * The account codes of a map, as strings (PHP turns a numeric string key into an integer, so `array_keys` alone would not match a list of strings).
 *
 * @param  array<array-key, mixed>  $map
 * @return list<string>
 */
function qaStmCodes(array $map): array
{
    return array_map(static fn (int|string $code): string => (string) $code, array_keys($map));
}

/**
 * @return list<array{0: string, 1: string, 2: string, 3: ?string, 4: ?string, 5: bool}>
 */
function qaStmSmallChart(): array
{
    return [
        ['1100', 'Cash', 'asset', 'cash', null, true],
        ['3100', 'Capital', 'equity', 'capital', null, true],
        ['4100', 'Sales', 'revenue', 'sales', null, true],
        ['6100', 'Rent', 'expense', 'operating_expense', null, true],
    ];
}

/**
 * @param  array<string, mixed>  $page
 * @return list<array{0: string, 1: int, 2: string}>
 */
function qaStmPageRows(array $page): array
{
    /** @var list<array<string, mixed>> $rows */
    $rows = $page['rows'];

    return array_map(static fn (array $row): array => [(string) $row['entry_number'], (int) $row['line_no'], (string) $row['running_balance']], $rows);
}
