<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Support;

/**
 * The four kinds of punch (T-041 AC-28, AC-31), the one place they are named.
 *
 * `rank()` is the tie order of AC-35: punches at the same instant sort clock
 * in, break start, break end, clock out. `stateAfter()` is where the employee
 * stands once the punch is applied.
 */
enum PunchType: string
{
    case ClockIn = 'clock_in';
    case ClockOut = 'clock_out';
    case BreakStart = 'break_start';
    case BreakEnd = 'break_end';

    /** The place of this type among punches at one instant (AC-35). */
    public function rank(): int
    {
        return match ($this) {
            self::ClockIn => 0,
            self::BreakStart => 1,
            self::BreakEnd => 2,
            self::ClockOut => 3,
        };
    }

    public function stateAfter(): ClockState
    {
        return match ($this) {
            self::ClockIn, self::BreakEnd => ClockState::In,
            self::BreakStart => ClockState::OnBreak,
            self::ClockOut => ClockState::Out,
        };
    }
}
