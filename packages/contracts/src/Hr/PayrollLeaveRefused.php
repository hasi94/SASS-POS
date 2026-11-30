<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Hr;

use RuntimeException;

/**
 * {@see PayrollLeave} refused a call (T-044 plan Ruling 11, AC-62).
 *
 * **Not constructible without a cause**, the {@see PayrollAttendanceRefused}
 * shape: the constructor is private and the only way in is the named
 * constructor carrying exactly one {@see PayrollLeaveRefusal}. The message names
 * the cause and never a submitted value.
 */
final class PayrollLeaveRefused extends RuntimeException
{
    private function __construct(
        public readonly PayrollLeaveRefusal $reason,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function because(PayrollLeaveRefusal $reason, string $message): self
    {
        return new self($reason, $message);
    }
}
