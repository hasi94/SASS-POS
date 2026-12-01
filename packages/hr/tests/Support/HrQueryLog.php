<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Support;

use Illuminate\Database\Events\QueryExecuted;

/**
 * Every statement the scenario issues, with the class that issued it
 * (T-038 AC-2, AC-59 sink 5, AC-91, AC-99, AC-101, D-44).
 *
 * **Attribution is by the innermost `Flexipos\` frame of the backtrace**,
 * taken inside the query listener, which runs synchronously inside the
 * statement: the listener's own class is skipped, so the answer is the
 * package class that actually asked. Without a live frame the caller is the
 * empty string.
 *
 * It records only while {@see self::$recording} is true. The scenario's
 * world is seeded with direct inserts before the window opens, so a seed is
 * never taken for an operation's statement.
 *
 * The rules are static functions over a list of entries, so each one can be
 * fed a planted statement as well as the live log: a rule that has never
 * been shown a violation is not known to see one.
 */
final class HrQueryLog
{
    /** The four tables this task adds. */
    public const HR_TABLES = ['departments', 'designations', 'employee_profiles', 'employee_documents'];

    /** The tables HR operations are allowed to write: its own four and the audit trail. */
    public const WRITABLE_TABLES = ['departments', 'designations', 'employee_profiles', 'employee_documents', 'audit_logs'];

    /** The master and auth tables that hold a token, a key or a session. */
    public const TOKEN_TABLES = ['refresh_tokens', 'signing_keys', 'sessions', 'personal_access_tokens', 'password_reset_tokens', 'login_history', 'security_events'];

    public bool $recording = false;

    /**
     * A caller to claim instead of the backtrace's (a control that has to
     * stand in for a module this package may not name).
     */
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

            if ($log->forcedCaller !== null) {
                $caller = $log->forcedCaller;
            } else {
                foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 80) as $frame) {
                    $class = $frame['class'] ?? '';

                    if ($class !== self::class && str_starts_with($class, 'Flexipos\\')) {
                        $caller = $class;

                        break;
                    }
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

    /**
     * @return list<array{connection: string, sql: string, caller: string}>
     */
    public function since(int $mark): array
    {
        return array_slice($this->entries, $mark);
    }

    public static function touchesHrTable(string $sql): bool
    {
        return preg_match('/\b('.implode('|', self::HR_TABLES).')\b/i', $sql) === 1;
    }

    public static function touchesEmployees(string $sql): bool
    {
        return preg_match('/\b(?:from|join|into|update)\s+["`\[]?employees\b/i', $sql) === 1;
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
     * AC-2: a statement on a new table carrying a tenant predicate or
     * column.
     *
     * @param  list<array{connection: string, sql: string, caller: string}>  $entries
     * @return list<string>
     */
    public static function tenantPredicates(array $entries): array
    {
        $found = [];

        foreach ($entries as $entry) {
            if (self::touchesHrTable($entry['sql']) && preg_match('/\btenant_id\b/i', $entry['sql']) === 1) {
                $found[] = $entry['sql'];
            }
        }

        return $found;
    }

    /**
     * AC-101: a statement on `employees` that access's own implementations
     * did not issue, or one on an HR table that HR did not issue.
     *
     * @param  list<array{connection: string, sql: string, caller: string}>  $entries
     * @return list<string>
     */
    public static function crossModuleTouches(array $entries): array
    {
        $found = [];

        foreach ($entries as $entry) {
            if (self::touchesEmployees($entry['sql']) && ! str_starts_with($entry['caller'], 'Flexipos\\Access\\')) {
                $found[] = "employees read by [{$entry['caller']}]: {$entry['sql']}";
            }

            if (self::touchesHrTable($entry['sql']) && ! str_starts_with($entry['caller'], 'Flexipos\\Hr\\')) {
                $found[] = "an HR table touched by [{$entry['caller']}]: {$entry['sql']}";
            }
        }

        return $found;
    }

    /**
     * AC-99: a write on the master connection.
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

    /**
     * AC-59 sink 5: a statement on a token, key or session table.
     *
     * @param  list<array{connection: string, sql: string, caller: string}>  $entries
     * @return list<string>
     */
    public static function tokenTouches(array $entries): array
    {
        $found = [];

        foreach ($entries as $entry) {
            if (preg_match('/\b('.implode('|', self::TOKEN_TABLES).')\b/i', $entry['sql']) === 1) {
                $found[] = $entry['sql'];
            }
        }

        return $found;
    }

    /**
     * AC-91: a write outside HR's own tables and the audit trail, on any
     * connection (so any write to `access_log`, `employees`, a role or a
     * permission is reported).
     *
     * @param  list<array{connection: string, sql: string, caller: string}>  $entries
     * @return list<string>
     */
    public static function writesOutsideHr(array $entries): array
    {
        $found = [];

        foreach ($entries as $entry) {
            if (! self::isWrite($entry['sql'])) {
                continue;
            }

            $target = self::writeTarget($entry['sql']);

            if ($target === null || ! in_array($target, self::WRITABLE_TABLES, true)) {
                $found[] = $entry['sql'];
            }
        }

        return $found;
    }
}
