<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Support;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;

/**
 * The order of what a salary write does on the tenant connection: each
 * statement as a short tag, with `BEGIN` and `COMMIT` in their places, and a
 * locked read marked by {@see LockMarkingGrammar}.
 *
 * `boot()` of the fixture must have run. The grammar is swapped on the fixture
 * connection for the one call and put back.
 */
final class SalaryStatementLog
{
    private static bool $recording = false;

    /**
     * @return list<array{tag: string, bindings: array<int, mixed>}>
     */
    public static function of(callable $work): array
    {
        $connection = PayrollSeed::connection();
        $original = $connection->getQueryGrammar();
        self::$recording = true;
        $log = [];

        $connection->setQueryGrammar(new LockMarkingGrammar($connection));

        $events = app('events');
        $name = $connection->getName();

        $events->listen(QueryExecuted::class, static function (QueryExecuted $executed) use (&$log, $name): void {
            if (self::$recording && $executed->connectionName === $name) {
                $log[] = ['tag' => self::tag($executed->sql), 'bindings' => $executed->bindings];
            }
        });
        $events->listen(TransactionBeginning::class, static function (TransactionBeginning $event) use (&$log, $name): void {
            if (self::$recording && $event->connectionName === $name) {
                $log[] = ['tag' => 'BEGIN', 'bindings' => []];
            }
        });
        $events->listen(TransactionCommitted::class, static function (TransactionCommitted $event) use (&$log, $name): void {
            if (self::$recording && $event->connectionName === $name) {
                $log[] = ['tag' => 'COMMIT', 'bindings' => []];
            }
        });

        try {
            $work();
        } finally {
            self::$recording = false;
            $connection->setQueryGrammar($original);
        }

        return $log;
    }

    /**
     * `employees:update`, `salary_structures:shared`, `insert audit_logs`, or the table of a plain read.
     */
    private static function tag(string $sql): string
    {
        if (preg_match('/^\s*(insert into|update|delete from)\s+"(\w+)"/i', $sql, $written) === 1) {
            return strtolower(strtok($written[1], ' ')).' '.$written[2];
        }

        $table = preg_match('/\bfrom\s+"(\w+)"/i', $sql, $read) === 1 ? $read[1] : '?';

        return $table.match (true) {
            str_contains($sql, LockMarkingGrammar::FOR_UPDATE) => ':update',
            str_contains($sql, LockMarkingGrammar::SHARED) => ':shared',
            default => '',
        };
    }
}
