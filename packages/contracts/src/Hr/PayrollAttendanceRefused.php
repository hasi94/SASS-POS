<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Hr;

use RuntimeException;

/**
 * {@see PayrollAttendance} refused a call (T-041 plan Ruling 9, AC-67 to
 * AC-70).
 *
 * **Not constructible without a cause**, the `DocumentNumbersRefused` shape:
 * the constructor is private and every way in is a named constructor carrying
 * exactly one {@see PayrollAttendanceRefusal}. The message names the cause and
 * never a submitted value. A `not_ready` refusal carries the readiness that
 * explains it, so the caller can show what is outstanding.
 */
final class PayrollAttendanceRefused extends RuntimeException
{
    private function __construct(
        public readonly PayrollAttendanceRefusal $reason,
        public readonly ?AttendanceReadiness $readiness,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function because(PayrollAttendanceRefusal $reason, string $message): self
    {
        return new self($reason, null, $message);
    }

    public static function notReady(AttendanceReadiness $readiness): self
    {
        return new self(
            PayrollAttendanceRefusal::NotReady,
            $readiness,
            'The range is not ready to lock: a day needs review or is unfinished, or a correction or an overtime record is pending, or the range is not over.',
        );
    }
}
