<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Support;

use Flexipos\Hr\Tests\Support\HrQueryLog;
use Illuminate\Database\Events\QueryExecuted;

/**
 * Every statement a scenario issues, with the class that issued it (T-041 plan
 * step 10; the {@see HrQueryLog} shape, used by the
 * query-log sweeps of AC-2 and AC-5).
 *
 * **Attribution is by the innermost `Flexipos\` frame of the backtrace**, taken
 * inside the query listener, which runs synchronously inside the statement: the
 * listener's own class is skipped, so the answer is the package class that
 * actually asked. Without a live frame the caller is the empty string.
 *
 * It records only while {@see self::$recording} is true, so the seeds a test
 * writes with direct inserts are never taken for an operation's statement. The
 * helpers are static functions over one statement, so a rule can be fed a
 * planted statement as well as the live log.
 */
final class AttendanceQueryLog
{
    /** The seven tables attendance adds. */
    public const TABLES = ['shifts', 'shift_assignments', 'attendance_records', 'attendance_record_voids', 'attendance_corrections', 'attendance_days', 'overtime_records'];

    /** The two tables no operation may ever update or delete from (AC-5). */
    public const APPEND_ONLY = ['attendance_records', 'attendance_record_voids'];

    public bool $recording = false;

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

            $log->entries[] = ['connection' => $query->connectionName, 'sql' => $query->sql, 'caller' => $caller];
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

    public static function touchesAttendanceTable(string $sql): bool
    {
        return preg_match('/\b('.implode('|', self::TABLES).')\b/i', $sql) === 1;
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
     * AC-5: the statements that update or delete a row of an append-only table.
     *
     * @param  list<array{connection: string, sql: string, caller: string}>  $entries
     * @return list<string>
     */
    public static function appendOnlyViolations(array $entries): array
    {
        $found = [];

        foreach ($entries as $entry) {
            $target = self::writeTarget($entry['sql']);

            if ($target !== null && in_array($target, self::APPEND_ONLY, true) && ! str_starts_with(strtolower(ltrim($entry['sql'])), 'insert')) {
                $found[] = $entry['sql'];
            }
        }

        return $found;
    }
}
