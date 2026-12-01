<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Settings;

use Flexipos\Hr\Attendance\Support\BreakPolicy;

/**
 * The eight attendance settings as typed values, as effective at one place
 * (T-041 plan Ruling 6, AC-13).
 *
 * Built only by {@see AttendancePolicyReader}, which has already checked every
 * value against its declaration, so a holder never re-validates. Pure data: it
 * reads nothing and caches nothing; a policy read at one branch is a policy for
 * that branch and no other.
 */
final readonly class AttendancePolicy
{
    public function __construct(
        public int $futureSkewSeconds,
        public int $maxOfflineAgeHours,
        public int $maxSessionHours,
        public BreakPolicy $breakPolicy,
        public int $defaultFullDayMinutes,
        public int $defaultHalfDayMinutes,
        public int $defaultOvertimeAfterMinutes,
        public int|float $rateMultiplierNormal,
    ) {}

    /**
     * The overtime multiplier as it is stored on a record: four decimals, as a
     * string, so no float reaches a column (the `DECIMAL(9,4)` of D-41).
     */
    public function rateMultiplierText(): string
    {
        return number_format((float) $this->rateMultiplierNormal, 4, '.', '');
    }
}
