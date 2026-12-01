<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Support;

use Flexipos\Hr\Tests\Support\HrQueryLog;
use Illuminate\Database\Events\QueryExecuted;

/**
 * Every statement a scenario issues, with the class that issued it (T-044 plan
 * step 9; the `AttendanceQueryLog`
 * shape, used by the query-log sweeps of AC-2, AC-5 and AC-56 at step 17).
 *
 * **Attribution is by the innermost `Flexipos\` frame of the backtrace**, taken
 * inside the query listener, which runs synchronously inside the statement: the
 * listener's own class is skipped, so the answer is the package class that
 * actually asked. Without a live frame the caller is the empty string.
 *
 * It records only while {@see self::$recording} is true, so the seeds a test
 * writes with direct inserts are never taken for an operation's statement. The
 * helpers are static functions over one statement, so a rule can be fed a
 * planted statement as well as the live log. See also {@see HrQueryLog}.
 */
final class LeaveQueryLog
{
    /** The five tables leave adds. */
    public const TABLES = ['leave_types', 'leave_requests', 'leave_request_days', 'leave_ledger_entries', 'leave_balances'];

    /** The seven attendance tables, which leave only reads and never writes (AC-56). */
    public const ATTENDANCE_TABLES = ['shifts', 'shift_assignments', 'attendance_records', 'attendance_record_voids', 'attendance_corrections', 'attendance_days', 'overtime_records'];

    /** The two tables no operation may ever update or delete from (AC-5). */
    public const APPEND_ONLY = ['leave_ledger_entries', 'leave_request_days'];

    public bool $recording = false;

    /** When set, every statement is attributed to this class: the way a rule about a caller this package may not name is shown a violation. */
    public ?string $forcedCaller = null;

    /**
     * @var list<array{connection: string, sql: string, caller: string}>
     */
    public array $entries = [];

    public static function attach(): self
    {
        $log = new self;

        app('events')->listen(QueryExecuted::class, static function (QueryExecuted $query) use ($log): void {
            if (! $log->recording) {
                return;
            }

            $caller = '';

            foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 80) as $frame) {
                $class = $frame['class'] ?? '';

                if ($class !== self::class && str_starts_with($class, 'Flexipos\\')) {
                    $caller = $class;

                    break;
                }
            }

            $log->entries[] = ['connection' => $query->connectionName, 'sql' => $query->sql, 'caller' => $log->forcedCaller ?? $caller];
        });

        return $log;
    }

    /**
     * Record what `$work` runs, and nothing before or after it.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public function during(callable $work): mixed
    {
        $was = $this->recording;
        $this->recording = true;

        try {
            return $work();
        } finally {
            $this->recording = $was;
        }
    }

    public static function touchesLeaveTable(string $sql): bool
    {
        return preg_match('/\b('.implode('|', self::TABLES).')\b/i', $sql) === 1;
    }

    public static function touchesAttendanceTable(string $sql): bool
    {
        return preg_match('/\b('.implode('|', self::ATTENDANCE_TABLES).')\b/i', $sql) === 1;
    }

    public static function touchesEmployees(string $sql): bool
    {
        return preg_match('/\bemployees\b/i', $sql) === 1;
    }

    /**
     * AC-2: the statements that name a tenant column on a leave table.
     *
     * @param  list<array{connection: string, sql: string, caller: string}>  $entries
     * @return list<string>
     */
    public static function tenantPredicates(array $entries): array
    {
        $found = [];

        foreach ($entries as $entry) {
            if (self::touchesLeaveTable($entry['sql']) && preg_match('/\btenant_id\b/i', $entry['sql']) === 1) {
                $found[] = $entry['sql'];
            }
        }

        return $found;
    }

    /**
     * AC-2: a statement on a leave table from a frame outside HR, and a
     * statement on `employees` from an HR frame (identity is read through
     * access's contract only). Each is reported with its caller.
     *
     * @param  list<array{connection: string, sql: string, caller: string}>  $entries
     * @return list<string>
     */
    public static function crossModuleTouches(array $entries): array
    {
        $found = [];

        foreach ($entries as $entry) {
            $fromHr = str_starts_with($entry['caller'], 'Flexipos\\Hr\\');

            if (self::touchesLeaveTable($entry['sql']) && ! $fromHr) {
                $found[] = "{$entry['caller']} touched a leave table: {$entry['sql']}";
            }

            if (self::touchesEmployees($entry['sql']) && $fromHr) {
                $found[] = "{$entry['caller']} read employees itself: {$entry['sql']}";
            }
        }

        return $found;
    }

    /**
     * AC-2: a write on the master connection.
     *
     * @param  list<array{connection: string, sql: string, caller: string}>  $entries
     * @return list<string>
     */
    public static function masterWrites(array $entries): array
    {
        $found = [];

        foreach ($entries as $entry) {
            if ($entry['connection'] === 'master' && self::isWrite($entry['sql'])) {
                $found[] = $entry['sql'];
            }
        }

        return $found;
    }

    public static function isWrite(string $sql): bool
    {
        return preg_match('/\A\s*(insert|update|delete|replace|create|alter|drop|truncate)\b/i', $sql) === 1;
    }

    /**
     * The table a write statement names, or null for anything else.
     */
    public static function writeTarget(string $sql): ?string
    {
        if (preg_match('/\A\s*(?:insert\s+(?:or\s+\w+\s+)?into|update|delete\s+from|replace\s+into)\s+["`\[]?(\w+)/i', $sql, $match) === 1) {
            return strtolower($match[1]);
        }

        return null;
    }

    /**
     * AC-5: the statements that update or delete a row of an append-only table,
     * and any that deletes a balance row.
     *
     * @param  list<array{connection: string, sql: string, caller: string}>  $entries
     * @return list<string>
     */
    public static function appendOnlyViolations(array $entries): array
    {
        $found = [];

        foreach ($entries as $entry) {
            $target = self::writeTarget($entry['sql']);

            if ($target === null) {
                continue;
            }

            $isInsert = str_starts_with(strtolower(ltrim($entry['sql'])), 'insert');

            if (in_array($target, self::APPEND_ONLY, true) && ! $isInsert) {
                $found[] = $entry['sql'];
            }

            if ($target === 'leave_balances' && str_starts_with(strtolower(ltrim($entry['sql'])), 'delete')) {
                $found[] = $entry['sql'];
            }
        }

        return $found;
    }

    /**
     * AC-56: the statements that write an attendance table. Leave never does.
     *
     * @param  list<array{connection: string, sql: string, caller: string}>  $entries
     * @return list<string>
     */
    public static function attendanceWrites(array $entries): array
    {
        $found = [];

        foreach ($entries as $entry) {
            $target = self::writeTarget($entry['sql']);

            if ($target !== null && in_array($target, self::ATTENDANCE_TABLES, true)) {
                $found[] = $entry['sql'];
            }
        }

        return $found;
    }
}
