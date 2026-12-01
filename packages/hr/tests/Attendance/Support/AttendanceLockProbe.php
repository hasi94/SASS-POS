<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Support;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;

/**
 * Every statement an operation sends, with the locking reads visible
 * ({@see LockMarkingGrammar}) and the transaction boundaries marked, so a test
 * can pin Ruling 4: that a write transaction opens by locking the employee's row
 * exclusively, and in which order the rows are locked (T-041 plan Ruling 4).
 *
 * What it shows is the statement the engine would be sent. That the engine then
 * blocks is `[ENGINE]`, NOT VERIFIED while the engine hold stands.
 */
final class AttendanceLockProbe
{
    public const BEGIN = '-- begin';

    public const END = '-- end';

    /**
     * @param  callable(): mixed  $operation
     * @return list<string> the SQL of each statement in the order it ran, with {@see self::BEGIN} and {@see self::END} where a transaction opened and closed
     */
    public static function during(callable $operation): array
    {
        $connection = AttendanceSeed::connection();
        $standIn = $connection->getQueryGrammar();
        $log = [];

        $connection->setQueryGrammar(new LockMarkingGrammar($connection));
        $connection->listen(static function (QueryExecuted $query) use (&$log): void {
            // The bindings follow the SQL after a marker, so a test can read which row a locking read named.
            $log[] = $query->sql.' -- '.json_encode($query->bindings);
        });

        $events = app('events');
        $events->listen(TransactionBeginning::class, static function () use (&$log): void {
            $log[] = self::BEGIN;
        });
        $events->listen([TransactionCommitted::class, TransactionRolledBack::class], static function () use (&$log): void {
            $log[] = self::END;
        });

        try {
            $operation();
        } finally {
            $connection->setQueryGrammar($standIn);
        }

        return $log;
    }

    /**
     * What ran inside the first transaction, nested ones included, without the markers.
     *
     * @param  list<string>  $log
     * @return list<string>
     */
    public static function inTransaction(array $log): array
    {
        $begin = array_search(self::BEGIN, $log, true);

        if ($begin === false) {
            return [];
        }

        $inside = [];
        $depth = 1;

        foreach (array_slice($log, $begin + 1) as $entry) {
            if ($entry === self::BEGIN) {
                $depth++;

                continue;
            }

            if ($entry === self::END) {
                $depth--;

                if ($depth === 0) {
                    break;
                }

                continue;
            }

            $inside[] = $entry;
        }

        return $inside;
    }

    /**
     * What ran inside the **last** top-level transaction, nested ones included,
     * without the markers: for an operation whose earlier transactions are a
     * separate phase (a payroll lock rebuilds first, one transaction per employee).
     *
     * @param  list<string>  $log
     * @return list<string>
     */
    public static function inLastTransaction(array $log): array
    {
        $begins = [];
        $depth = 0;

        foreach ($log as $position => $entry) {
            if ($entry === self::BEGIN) {
                if ($depth === 0) {
                    $begins[] = $position;
                }

                $depth++;
            } elseif ($entry === self::END) {
                $depth--;
            }
        }

        if ($begins === []) {
            return [];
        }

        return self::inTransaction(array_slice($log, $begins[count($begins) - 1]));
    }

    /**
     * The position of the first statement naming a table, or null.
     *
     * @param  list<string>  $statements
     */
    public static function firstOn(array $statements, string $table): ?int
    {
        foreach ($statements as $position => $sql) {
            if (str_contains($sql, '"'.$table.'"')) {
                return $position;
            }
        }

        return null;
    }
}
