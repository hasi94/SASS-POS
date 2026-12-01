<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Support;

/**
 * Where an employee stands in the punch sequence (T-041 AC-31, AC-41): out
 * (no open session), in (an open session, not on a break) or on a break.
 *
 * The allowed next punches live here, once, so the state machine and the
 * correction check cannot disagree about the alternation.
 */
enum ClockState: string
{
    case Out = 'out';
    case In = 'in';
    case OnBreak = 'on_break';

    /**
     * May this punch type follow a point where the employee is in this state?
     *
     * Out: a clock-in only. In: a break start or a clock-out. On a break: a
     * break end or a clock-out (a clock-out ends the break implicitly, D-10).
     */
    public function allows(PunchType $type): bool
    {
        return match ($this) {
            self::Out => $type === PunchType::ClockIn,
            self::In => $type === PunchType::BreakStart || $type === PunchType::ClockOut,
            self::OnBreak => $type === PunchType::BreakEnd || $type === PunchType::ClockOut,
        };
    }
}
