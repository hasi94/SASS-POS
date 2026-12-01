<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Support;

/**
 * Every bound attendance validates against, as a named constant (T-041 plan
 * Ruling 8, AC-12, AC-15, AC-47, AC-61, AC-67, D-31, D-32).
 *
 * **One number, two homes, and a test between them.** Each width constant is
 * also the length a migration declares for the column it validates:
 * `AttendanceWidthsTest` reads the seven attendance migrations and asserts
 * every `string()` call equals its constant here, so a validator and its
 * column cannot drift. The other bounds have no column; they are the
 * application's own, stated once, and a source rule keeps a literal of two or
 * more out of the feature code.
 *
 * Page size and its default and maximum are not here: they are read from
 * `config/hr.php` as every HR list does.
 */
final class AttendanceLimits
{
    /** `shifts.code` (AC-15). */
    public const CODE = 20;

    /** `shifts.name` (AC-15). */
    public const NAME = 150;

    /** Every enumerated `VARCHAR(30)`: punch type, source, time source, statuses, review reason. */
    public const ENUM = 30;

    /** `attendance_records.note` and `overtime_records.note`. */
    public const NOTE = 500;

    /** `attendance_corrections.reason`, at its longest (AC-47). */
    public const REASON_MAX = 500;

    /** The shortest correction `reason`, after trimming (AC-47). */
    public const REASON_MIN = 5;

    /** `attendance_corrections.decision_note` and `overtime_records.decision_note`, at their longest (AC-51, AC-64). */
    public const DECISION_NOTE_MAX = 500;

    /** The shortest decision note, after trimming (AC-51, AC-64). */
    public const DECISION_NOTE_MIN = 3;

    /** `attendance_days.locked_ref`, at its longest (AC-69). */
    public const REFERENCE_MAX = 80;

    /** The shortest lock reference (AC-69). */
    public const REFERENCE_MIN = 1;

    /** The most `break_minutes` a shift may state (AC-15). */
    public const SHIFT_BREAK_MAX = 480;

    /** The most `grace_minutes` a shift may state (AC-15). */
    public const SHIFT_GRACE_MAX = 120;

    /** The most `overtime_after_minutes` a shift may state (AC-15). */
    public const SHIFT_OVERTIME_AFTER_MAX = 1440;

    /** The most `full_day_hours` a shift may state (AC-15). */
    public const SHIFT_HOURS_MAX = 24;

    /** The decimals a shift's hour threshold or a multiplier may carry as input (AC-15, D-41). */
    public const INPUT_DECIMALS = 2;

    /** The longest date range any list, rebuild or contract call accepts, in days (D-32). */
    public const RANGE_DAYS_MAX = 366;

    /** The most employees one contract call or rebuild names (D-32). */
    public const EMPLOYEES_MAX = 500;

    /** The most items one correction carries (AC-47). */
    public const CHANGES_MAX = 10;

    /** How many times a write transaction is attempted: the engine rolls one deadlock victim back, and the retry gets it through. */
    public const TRANSACTION_ATTEMPTS = 2;

    /** The most punch rows, voided ones included, one employee holds for one business date (D-31). */
    public const PUNCHES_PER_DAY_MAX = 50;

    /** The most weekday numbers an assignment can name, and the highest ISO weekday (AC-21). */
    public const WEEKDAY_MAX = 7;

    /** Milliseconds in a second, the unit instants are held in. */
    public const MILLIS_PER_SECOND = 1000;

    /** Seconds in a minute, the unit every interval is floored to (D-34). */
    public const SECONDS_PER_MINUTE = 60;

    /** Milliseconds in a minute, the unit late and early minutes are measured in. */
    public const MILLIS_PER_MINUTE = 60000;

    /** Milliseconds in an hour, the unit a session's staleness is measured in. */
    public const MILLIS_PER_HOUR = 3600000;

    /** Minutes in an hour, the unit a shift's hour threshold is converted with (AC-57). */
    public const MINUTES_PER_HOUR = 60;

    /** Minutes in a day, the longest span a time of day can hold. */
    public const MINUTES_PER_DAY = 1440;

    /** Hundredths in a whole, the unit hours are parsed to so no float is used (D-34). */
    public const HUNDREDTHS = 100;

    private function __construct() {}
}
