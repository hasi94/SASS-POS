<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Hr;

use InvalidArgumentException;

/**
 * One derived attendance day, the only attendance fact payroll may read
 * (T-041 plan Ruling 9, AC-67, D-23, D-24).
 *
 * **Exactly sixteen fields, pinned in both directions** by
 * `AttendancePayrollShapeTest`: adding or removing one turns that test red, so
 * a later additive field is a deliberate edit. There is no punch, no note, no
 * correction reason and no personal data here, and there never is.
 *
 * Dates are `Y-m-d` strings and instants `YYYY-MM-DDTHH:MM:SS.mmmZ` strings, so
 * no contract imports a date class. `approvedOvertimeMinutes` is the approved
 * overtime record's minutes and 0 for every other state: only approved
 * overtime is payable (D-24). `overtimeRateMultiplier` is the approved
 * record's multiplier as stored, null unless approved. `needsReview` and
 * `final` are computed at read time (a day in progress is not final).
 */
final readonly class AttendanceDay
{
    /** The four day statuses this task builds. */
    public const STATUSES = ['present', 'late', 'half_day', 'absent'];

    public function __construct(
        public string $employeeId,
        public string $businessDate,
        public string $status,
        public ?string $shiftId,
        public ?string $firstIn,
        public ?string $lastOut,
        public int $workedMinutes,
        public int $breakMinutes,
        public int $lateMinutes,
        public int $earlyLeaveMinutes,
        public int $overtimeMinutes,
        public int $approvedOvertimeMinutes,
        public ?string $overtimeRateMultiplier,
        public bool $needsReview,
        public bool $isLocked,
        public bool $final,
    ) {
        if ($employeeId === '') {
            throw new InvalidArgumentException('[employeeId] must not be empty.');
        }

        if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $businessDate) !== 1) {
            throw new InvalidArgumentException('[businessDate] must be a Y-m-d date.');
        }

        if (! in_array($status, self::STATUSES, true)) {
            throw new InvalidArgumentException('[status] is outside the day statuses.');
        }

        if ($shiftId === '') {
            throw new InvalidArgumentException('[shiftId] must be null or non-empty.');
        }

        foreach (['firstIn' => $firstIn, 'lastOut' => $lastOut] as $name => $instant) {
            if ($instant !== null && preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z\z/', $instant) !== 1) {
                throw new InvalidArgumentException("[{$name}] must be a UTC instant with milliseconds.");
            }
        }

        foreach ([
            'workedMinutes' => $workedMinutes, 'breakMinutes' => $breakMinutes, 'lateMinutes' => $lateMinutes,
            'earlyLeaveMinutes' => $earlyLeaveMinutes, 'overtimeMinutes' => $overtimeMinutes,
            'approvedOvertimeMinutes' => $approvedOvertimeMinutes,
        ] as $name => $minutes) {
            if ($minutes < 0) {
                throw new InvalidArgumentException("[{$name}] must not be negative.");
            }
        }

        if ($overtimeRateMultiplier !== null && preg_match('/\A\d+(?:\.\d+)?\z/', $overtimeRateMultiplier) !== 1) {
            throw new InvalidArgumentException('[overtimeRateMultiplier] must be a decimal string or null.');
        }
    }
}
