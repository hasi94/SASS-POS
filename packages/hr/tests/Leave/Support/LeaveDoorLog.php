<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Support;

use Illuminate\Database\Events\QueryExecuted;

/**
 * Every statement an operation sends, each marked with the two doors it came
 * through (T-045 plan step 9; AC-28, AC-33, AC-50, AC-51; the instrument of the
 * K3 rewrite of the T-044 query-log rules).
 *
 * Like {@see LeaveQueryLog} (which is not edited: T-044's own tests keep reading
 * it), it records the connection, the SQL and the first `Flexipos\` frame of the
 * caller. It also records, from the whole backtrace, whether the statement was
 * sent **inside** `AttendanceForLeave::refreshDays` (the refresh door) and
 * whether it was sent inside `OvertimeReactor::react` (the existing overtime
 * reaction, which a recalculation runs). The rule it enforces is T-045 AC-51:
 *
 * - a write to `attendance_days` is sent only inside the refresh door;
 * - a write to `overtime_records` is sent only inside the reaction, which is
 *   itself inside the door;
 * - no other attendance table is written by a leave operation;
 * - an attendance operation writes no `leave_*` table.
 */
final class LeaveDoorLog
{
    /** The refresh door: the frame a day write must be inside. */
    public const DOOR = 'Flexipos\\Hr\\Attendance\\Days\\AttendanceForLeave::refreshDays';

    /** The overtime reaction: the frame an overtime record write must be inside. */
    public const REACTION = 'Flexipos\\Hr\\Attendance\\Days\\OvertimeReactor::react';

    /** The attendance tables a leave operation may write, each only through its door. */
    public const THROUGH_DOOR = ['attendance_days', 'overtime_records'];

    public bool $recording = false;

    /** @var list<array{connection: string, sql: string, caller: string, door: bool, reaction: bool}> */
    public array $entries = [];

    public static function attach(): self
    {
        $log = new self;

        app('events')->listen(QueryExecuted::class, static function (QueryExecuted $query) use ($log): void {
            if (! $log->recording) {
                return;
            }

            $caller = '';
            $door = false;
            $reaction = false;

            foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 150) as $frame) {
                $class = $frame['class'] ?? '';

                if ($caller === '' && $class !== self::class && str_starts_with($class, 'Flexipos\\')) {
                    $caller = $class;
                }

                $name = $class.'::'.$frame['function'];
                $door = $door || $name === self::DOOR;
                $reaction = $reaction || $name === self::REACTION;
            }

            $log->entries[] = ['connection' => $query->connectionName, 'sql' => $query->sql, 'caller' => $caller, 'door' => $door, 'reaction' => $reaction];
        });

        return $log;
    }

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
     * The write statements, each as [table, kind, through the door, through the reaction].
     *
     * @return list<array{table: string, kind: string, door: bool, reaction: bool, sql: string}>
     */
    public function writes(): array
    {
        $found = [];

        foreach ($this->entries as $entry) {
            $table = LeaveQueryLog::writeTarget($entry['sql']);

            if ($table === null) {
                continue;
            }

            $found[] = [
                'table' => $table, 'kind' => strtolower((string) strtok(ltrim($entry['sql']), " \t\n")),
                'door' => $entry['door'], 'reaction' => $entry['reaction'], 'sql' => $entry['sql'],
            ];
        }

        return $found;
    }

    /**
     * What a leave operation did against attendance that the rule forbids, one line each.
     *
     * @return list<string>
     */
    public function leaveViolations(): array
    {
        $found = [];

        foreach ($this->writes() as $write) {
            if (! in_array($write['table'], LeaveQueryLog::ATTENDANCE_TABLES, true)) {
                continue;
            }

            if (! in_array($write['table'], self::THROUGH_DOOR, true)) {
                $found[] = "wrote {$write['table']}: {$write['sql']}";
            } elseif (! $write['door']) {
                $found[] = "wrote {$write['table']} outside the refresh door: {$write['sql']}";
            } elseif ($write['table'] === 'overtime_records' && ! $write['reaction']) {
                $found[] = "wrote overtime_records outside the overtime reaction: {$write['sql']}";
            }
        }

        return $found;
    }

    /**
     * What an attendance operation did against leave that the rule forbids: any write to a `leave_*` table.
     *
     * @return list<string>
     */
    public function attendanceViolations(): array
    {
        $found = [];

        foreach ($this->writes() as $write) {
            if (in_array($write['table'], LeaveQueryLog::TABLES, true)) {
                $found[] = "wrote {$write['table']}: {$write['sql']}";
            }
        }

        return $found;
    }

    /**
     * The tables written and how many statements each took, for a printed line.
     *
     * @return array<string, int>
     */
    public function writtenTables(): array
    {
        $tables = [];

        foreach ($this->writes() as $write) {
            $tables[$write['table']] = ($tables[$write['table']] ?? 0) + 1;
        }

        ksort($tables);

        return $tables;
    }
}
