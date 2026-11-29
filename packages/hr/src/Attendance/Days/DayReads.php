<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Days;

use Flexipos\Hr\Attendance\Settings\AttendancePolicyReader;

/**
 * The factory of one read's memory of what depends on the clock: who is
 * clocked in and what a stale session is at their branch (T-041 plan Ruling 9,
 * AC-66, AC-68).
 *
 * A day read, a day list and the payroll contract all present a stored day with
 * the two flags the stored row cannot carry ({@see DayFinality}); each opens a
 * {@see DayReadSession} for the one instant it read from the clock, so an
 * employee's open session and a branch's `max_session_hours` are read once per
 * call, never once per day. Nothing is kept between calls and nothing is shared
 * between tenants (T-014 Ruling 15): the session is dropped with the call.
 */
final class DayReads
{
    public function __construct(
        private readonly DayFinality $finality,
        private readonly AttendancePolicyReader $policies,
    ) {}

    public function session(int $nowMs): DayReadSession
    {
        return new DayReadSession($this->finality, $this->policies, $nowMs);
    }
}
