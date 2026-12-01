<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Hr;

use InvalidArgumentException;

/**
 * One counted date of an approved leave request, the only leave fact payroll
 * may read (T-044 plan Ruling 11, AC-59, D-27).
 *
 * **Exactly eight fields, pinned in both directions** by
 * `LeavePayrollShapeTest`: adding or removing one turns that test red, so a
 * later additive field is a deliberate edit. There is no reason, no note and no
 * personal data here, and there never is.
 *
 * `quantity` is a decimal string with four decimals (`"1.0000"` or `"0.5000"`),
 * the stored scale, so no consumer does float arithmetic on a day. A date is a
 * `Y-m-d` string, so no contract imports a date class. `halfDayPeriod` is
 * `morning` or `afternoon` for a half-day request and null otherwise.
 */
final readonly class LeaveDay
{
    /** The two half-day periods a request can name. */
    public const HALF_DAY_PERIODS = ['morning', 'afternoon'];

    public function __construct(
        public string $employeeId,
        public string $leaveDate,
        public string $leaveRequestId,
        public string $leaveTypeId,
        public string $leaveTypeCode,
        public bool $isPaid,
        public string $quantity,
        public ?string $halfDayPeriod,
    ) {
        foreach (['employeeId' => $employeeId, 'leaveRequestId' => $leaveRequestId, 'leaveTypeId' => $leaveTypeId, 'leaveTypeCode' => $leaveTypeCode] as $name => $value) {
            if ($value === '') {
                throw new InvalidArgumentException("[{$name}] must not be empty.");
            }
        }

        if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $leaveDate) !== 1) {
            throw new InvalidArgumentException('[leaveDate] must be a Y-m-d date.');
        }

        if (preg_match('/\A\d+\.\d{4}\z/', $quantity) !== 1) {
            throw new InvalidArgumentException('[quantity] must be a decimal string with four decimals.');
        }

        if ($halfDayPeriod !== null && ! in_array($halfDayPeriod, self::HALF_DAY_PERIODS, true)) {
            throw new InvalidArgumentException('[halfDayPeriod] must be null, morning or afternoon.');
        }
    }
}
