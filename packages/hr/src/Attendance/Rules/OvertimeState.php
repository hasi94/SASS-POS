<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Rules;

use Flexipos\Hr\Attendance\Support\OvertimeStatus;
use InvalidArgumentException;

/**
 * An existing overtime record as {@see OvertimeReaction} sees it: its status
 * and its minutes, nothing else (T-041 AC-65).
 */
final readonly class OvertimeState
{
    public function __construct(
        public OvertimeStatus $status,
        public int $minutes,
    ) {
        if ($minutes < 0) {
            throw new InvalidArgumentException('Overtime minutes must not be negative.');
        }
    }
}
