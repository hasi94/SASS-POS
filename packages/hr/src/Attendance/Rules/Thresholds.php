<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Rules;

use Flexipos\Hr\Attendance\Settings\AttendancePolicy;
use Flexipos\Hr\Attendance\Support\AttendanceLimits;
use InvalidArgumentException;

/**
 * The three minute thresholds a day is judged against (T-041 AC-57, AC-59,
 * D-18, D-19, D-37).
 *
 * With a shift in force they come from the shift row: half and full from its
 * hour fields, overtime from `overtime_after_minutes` (null means the shift
 * accrues no overtime). With no shift they come from the three `default_*`
 * settings. **Hours become minutes in integers**: the string is parsed to
 * hundredths and `intdiv(h * 60 + 50, 100)` rounds half up, so a threshold is
 * never a float.
 */
final readonly class Thresholds
{
    public function __construct(
        public int $halfDayMinutes,
        public int $fullDayMinutes,
        public ?int $overtimeAfterMinutes,
    ) {}

    public static function forShift(ShiftTerms $shift): self
    {
        return new self(
            self::hoursToMinutes($shift->halfDayHours),
            self::hoursToMinutes($shift->fullDayHours),
            $shift->overtimeAfterMinutes,
        );
    }

    public static function forDefaults(AttendancePolicy $policy): self
    {
        return new self($policy->defaultHalfDayMinutes, $policy->defaultFullDayMinutes, $policy->defaultOvertimeAfterMinutes);
    }

    /**
     * Overtime minutes for a day: whatever is worked past the threshold, and
     * nothing at all when the threshold is null.
     */
    public function overtimeOf(int $workedMinutes): int
    {
        return $this->overtimeAfterMinutes === null ? 0 : max(0, $workedMinutes - $this->overtimeAfterMinutes);
    }

    /**
     * A decimal hours string as whole minutes, rounded half up, with no float.
     *
     * The stored precision is wider than the input (`DECIMAL(9,4)` against two
     * decimals, D-41), so a value with more than two decimals is read at its
     * first two: `4.0199` is `4.01`.
     *
     * @throws InvalidArgumentException the string is not a non-negative decimal
     */
    public static function hoursToMinutes(string $hours): int
    {
        if (preg_match('/\A(\d+)(?:\.(\d+))?\z/', $hours, $parts) !== 1) {
            throw new InvalidArgumentException('Hours must be a non-negative decimal string.');
        }

        $hundredths = (int) $parts[1] * AttendanceLimits::HUNDREDTHS
            + (int) substr(str_pad($parts[2] ?? '', 2, '0'), 0, 2);

        // The 50 is half of the 100 divisor: round half up.
        return intdiv($hundredths * AttendanceLimits::MINUTES_PER_HOUR + intdiv(AttendanceLimits::HUNDREDTHS, 2), AttendanceLimits::HUNDREDTHS);
    }
}
