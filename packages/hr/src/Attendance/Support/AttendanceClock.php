<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Support;

use Flexipos\Kernel\Schema\Support\RunnerClock;

/**
 * The injected clock as the integer milliseconds the pure core works in (T-041
 * plan Ruling 5, AC-75).
 *
 * Every handler reads the clock **once**, right after its permission check, and
 * uses that one instant for every comparison and every stored time: nothing in
 * attendance reads the process clock, and nothing sleeps.
 */
final class AttendanceClock
{
    /** Microseconds in a millisecond: Carbon carries microseconds, instants here are milliseconds. */
    private const MICROS_PER_MILLI = 1000;

    /**
     * Milliseconds since the epoch (UTC) at the clock's now, fractions dropped.
     */
    public static function millis(RunnerClock $clock): int
    {
        $now = $clock->now();

        return $now->getTimestamp() * AttendanceLimits::MILLIS_PER_SECOND + intdiv($now->micro, self::MICROS_PER_MILLI);
    }

    private function __construct() {}
}
