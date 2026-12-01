<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Days;

use Flexipos\Hr\Attendance\Rows\PunchRows;
use Flexipos\Hr\Attendance\Rules\Punch;
use Flexipos\Hr\Attendance\Rules\PunchSequence;
use Flexipos\Hr\Attendance\Rules\WallClock;
use Flexipos\Hr\Attendance\Support\ClockState;
use Flexipos\Hr\Attendance\Support\PunchType;

/**
 * What a day's stored figures cannot say, because it depends on the clock:
 * whether it needs review and whether it is final (T-041 plan Ruling 9, AC-60,
 * AC-66, AC-68, D-52).
 *
 * **Computed at read time, never stored**: a day row is rewritten only when a
 * punch or a correction touches it, so an open session that was not stale at
 * the last rewrite can be stale now without anything rewriting the row.
 *
 * - `needs_review`: the stored flag, **or** a live open session on that date
 *   that is stale now.
 * - `final`: **false** when a live open session that is not stale sits on that
 *   date (the day is in progress), or when the date is after the UTC date minus
 *   two days (a date that is not yet over in every timezone); true otherwise.
 *   A stale open session does not by itself make a day non-final: it makes it
 *   `needs_review`, which the consumer sees as its own flag.
 *
 * The live open session of an employee is found from the latest effective punch
 * (at most one session is open per employee), one indexed read per employee.
 */
final class DayFinality
{
    /** Days a date must be behind the UTC date before it is over in every timezone (D-49). */
    public const SETTLE_DAYS = 2;

    public function __construct(private readonly PunchRows $punches) {}

    /**
     * The employee's open session, or null when they are clocked out.
     */
    public function openSessionOf(string $employeeId): ?OpenSession
    {
        $latest = array_map($this->punches->punchOf(...), $this->punches->latestEffectiveUnlocked($employeeId));

        if ($latest === [] || PunchSequence::stateOf($latest) === ClockState::Out) {
            return null;
        }

        $start = $this->punches->latestEffectiveClockInUnlocked($employeeId);

        if ($start === null) {
            return null;
        }

        return new OpenSession($employeeId, $this->punches->punchOf($start)->at, substr((string) $start->business_date, 0, 10), (string) $start->branch_id);
    }

    /**
     * Does the day need review as the clock stands?
     */
    public static function needsReview(bool $stored, string $businessDate, ?OpenSession $open, int $nowMs, int $maxSessionHours): bool
    {
        return $stored || ($open !== null && $open->businessDate === $businessDate && self::isStale($open, $nowMs, $maxSessionHours));
    }

    /**
     * Is the day final as the clock stands?
     */
    public static function isFinal(string $businessDate, ?OpenSession $open, int $nowMs, int $maxSessionHours): bool
    {
        if ($open !== null && $open->businessDate === $businessDate && ! self::isStale($open, $nowMs, $maxSessionHours)) {
            return false;
        }

        return WallClock::daysBetween($businessDate, WallClock::dateOf($nowMs)) >= self::SETTLE_DAYS;
    }

    private static function isStale(OpenSession $open, int $nowMs, int $maxSessionHours): bool
    {
        return PunchSequence::isStale(new Punch(PunchType::ClockIn, $open->sinceMs, $open->branchId), $nowMs, $maxSessionHours);
    }
}
