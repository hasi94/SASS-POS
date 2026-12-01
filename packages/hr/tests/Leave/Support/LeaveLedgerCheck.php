<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Support;

use Illuminate\Database\Connection;
use LogicException;

/**
 * The independent recompute of every balance from its ledger (T-044 plan step
 * 8, AC-20).
 *
 * **Nothing here is production code.** It does not use `LedgerRows`, `BalanceRows`,
 * `BalanceFigures`, `LeaveDays` or `LeaveLedger`: it runs its own
 * `select ... from leave_ledger_entries`, does its own half-day arithmetic in
 * integers, and compares the answer with every stored `leave_balances` row. A
 * check that called the code it checks would agree with it by construction.
 *
 * It reports **every triple it examined** (so a test can assert the list is
 * non-empty: an empty sweep proves nothing) and **every mismatch**:
 *
 * - a balance row whose five figures differ from the ledger's;
 * - a balance row whose own `available` is not `entitled + adjusted - taken -
 *   pending`;
 * - a triple that has ledger entries and no balance row;
 * - a balance row for a triple with no ledger entries and a figure other than 0.
 */
final class LeaveLedgerCheck
{
    /** The figures, in the order a mismatch prints them. */
    private const FIGURES = ['entitled', 'adjusted', 'taken', 'pending', 'available'];

    /**
     * The mismatches over the fixture tenant's own connection: what a slice's
     * test asserts empty after it has run.
     *
     * @return list<string>
     */
    public static function mismatches(): array
    {
        return self::run(LeaveSeed::connection())['mismatches'];
    }

    /**
     * @return array{triples: list<string>, mismatches: list<string>}
     */
    public static function run(Connection $connection): array
    {
        /** @var array<string, array{entitled: int, adjusted: int, taken: int, pending: int, available: int}> $derived */
        $derived = [];

        foreach ($connection->select('select employee_id, leave_type_id, period_year, kind, days from leave_ledger_entries') as $entry) {
            $entry = (array) $entry;
            $key = $entry['employee_id'].'|'.$entry['leave_type_id'].'|'.$entry['period_year'];
            $halves = self::halves($entry['days']);

            $derived[$key] ??= ['entitled' => 0, 'adjusted' => 0, 'taken' => 0, 'pending' => 0, 'available' => 0];
            $derived[$key]['available'] += $halves;

            match ((string) $entry['kind']) {
                'entitlement' => $derived[$key]['entitled'] += $halves,
                'adjustment' => $derived[$key]['adjusted'] += $halves,
                'take', 'restore' => $derived[$key]['taken'] -= $halves,
                'hold', 'release' => $derived[$key]['pending'] -= $halves,
                default => throw new LogicException('The ledger holds a kind the check does not know.'),
            };
        }

        $stored = [];

        foreach ($connection->select('select employee_id, leave_type_id, period_year, entitled, adjusted, taken, pending, available from leave_balances') as $row) {
            $row = (array) $row;
            $stored[$row['employee_id'].'|'.$row['leave_type_id'].'|'.$row['period_year']] = $row;
        }

        $triples = array_values(array_unique([...array_keys($derived), ...array_keys($stored)]));
        sort($triples);

        $mismatches = [];

        foreach ($triples as $key) {
            $expected = $derived[$key] ?? ['entitled' => 0, 'adjusted' => 0, 'taken' => 0, 'pending' => 0, 'available' => 0];

            if (! isset($stored[$key])) {
                $mismatches[] = $key.': the ledger has entries and there is no balance row';

                continue;
            }

            $actual = [];

            foreach (self::FIGURES as $figure) {
                $actual[$figure] = self::halves($stored[$key][$figure]);

                if ($actual[$figure] !== $expected[$figure]) {
                    $mismatches[] = $key.': '.$figure.' is '.$actual[$figure].' halves, the ledger says '.$expected[$figure];
                }
            }

            if ($actual['available'] !== $actual['entitled'] + $actual['adjusted'] - $actual['taken'] - $actual['pending']) {
                $mismatches[] = $key.': available is not entitled + adjusted - taken - pending';
            }
        }

        return ['triples' => $triples, 'mismatches' => $mismatches];
    }

    /** A stored `DECIMAL(18,4)` as whole half days, by the check's own arithmetic. */
    private static function halves(mixed $stored): int
    {
        return (int) round(((float) (is_scalar($stored) ? $stored : 0)) * 2);
    }
}
