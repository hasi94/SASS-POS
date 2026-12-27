<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Support;

/**
 * Every bound leave validates against, as a named constant (T-044 plan
 * Ruling 12 and step 4, AC-8, AC-12, AC-15, AC-22, AC-30, AC-32, AC-33, D-8,
 * D-14).
 *
 * **One number, two homes, and a test between them.** Each width constant is
 * also the length a migration declares for the column it validates:
 * `LeaveWidthsTest` reads the five leave migrations and asserts every
 * `string()` call equals its constant here, so a validator and its column
 * cannot drift. The other bounds have no column; they are the application's
 * own, stated once, and a source rule keeps a literal of two or more out of the
 * feature code.
 *
 * Page size and its default and maximum are not here: they are read from
 * `config/hr.php` as every HR list does.
 */
final class LeaveLimits
{
    /** The longest span one request may cover, in calendar days, whatever the type says (AC-32, D-14). */
    public const REQUEST_SPAN_MAX = 366;

    /** The most days one quantity input may carry, in absolute value: a grant, an adjustment, a type's `annual_entitlement` (AC-15, AC-21, AC-23). */
    public const ENTRY_DAYS_MAX = 366;

    /** The most days back a request may start: the top of `hr.leave.max_backdate_days` (AC-12). */
    public const BACKDATE_DAYS_MAX = 366;

    /** The most a type's `max_consecutive_days` may state (AC-15). */
    public const MAX_CONSECUTIVE_MAX = 366;

    /** Half days in a day: every quantity is held as a whole number of halves (D-8). */
    public const HALVES_PER_DAY = 2;

    /** The decimals a stored or contract quantity carries (D-8, D-27). */
    public const STORED_SCALE = 4;

    /** The earliest `period_year` a grant or an adjustment may name (AC-22). */
    public const YEAR_MIN = 2000;

    /** The latest year a read filter may name (AC-25, AC-26): a bound on a filter value, not on a write. */
    public const YEAR_MAX = 9999;

    /** How many years past the current UTC year a grant or an adjustment may name (AC-22). */
    public const YEARS_AHEAD = 1;

    /** The shortest note, after trimming (AC-23, AC-49, AC-50, AC-52). */
    public const NOTE_MIN = 3;

    /** `leave_requests.decision_note`, `.cancel_note` and `leave_ledger_entries.note`, at their longest. */
    public const NOTE_MAX = 500;

    /** `leave_requests.reason`, at its longest (AC-30). */
    public const REASON_MAX = 500;

    /** `leave_types.code` (AC-15). */
    public const CODE = 20;

    /** `leave_types.name` (AC-15). */
    public const NAME = 150;

    /** Every enumerated `VARCHAR(30)`: `counts_as`, the half-day period, the request status, the ledger kind. */
    public const ENUM = 30;

    /** The most employees one payroll contract call names (D-27). */
    public const CONTRACT_EMPLOYEES_MAX = 500;

    /** The longest date range any list or contract call accepts, in days (D-27). */
    public const CONTRACT_RANGE_MAX = 366;

    /** How many times a write transaction is attempted: the engine rolls one deadlock victim back, and the retry gets it through. */
    public const TRANSACTION_ATTEMPTS = 2;

    private function __construct() {}
}
