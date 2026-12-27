<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Hr;

use InvalidArgumentException;

/**
 * The totals of one employee's attendance days over a range (T-041 plan
 * Ruling 9, AC-67).
 *
 * `daysByStatus` always carries all five statuses as keys (`on_leave` included,
 * T-045 AC-40), zero when none, so a consumer never tests for a missing key. Overtime is summed per rate
 * multiplier (the string as stored) and only from **approved** records: a
 * pending or rejected one is not payable. `unsettledDays` counts the days that
 * need review or are not final. `leavePaidQuantity` and `leaveUnpaidQuantity` are
 * the sums of the days' two leave quantities, four-decimal strings that default
 * to `"0.0000"` (D-12, D-31).
 *
 * The constructor accepts anything array-shaped and **checks** it: a contract
 * value crosses a package boundary, and a native hint alone is not enforced at
 * run time (the `DirectReports` shape).
 */
final readonly class AttendanceTotals
{
    /** @var array<string, int> */
    public array $daysByStatus;

    /** @var array<string, int> */
    public array $approvedOvertimeMinutesByMultiplier;

    /**
     * @param  array<mixed>  $daysByStatus  all five statuses as keys, integer counts
     * @param  array<mixed>  $approvedOvertimeMinutesByMultiplier  multiplier string => minutes
     */
    public function __construct(
        array $daysByStatus,
        public int $workedMinutes,
        public int $breakMinutes,
        public int $lateMinutes,
        public int $earlyLeaveMinutes,
        array $approvedOvertimeMinutesByMultiplier,
        public int $unsettledDays,
        public string $leavePaidQuantity = '0.0000',
        public string $leaveUnpaidQuantity = '0.0000',
    ) {
        $keys = array_map('strval', array_keys($daysByStatus));
        $expected = AttendanceDay::STATUSES;
        sort($keys);
        sort($expected);

        if ($keys !== $expected) {
            throw new InvalidArgumentException('[daysByStatus] must carry exactly the five day statuses as keys.');
        }

        $days = [];

        foreach ($daysByStatus as $status => $count) {
            if (! is_int($count) || $count < 0) {
                throw new InvalidArgumentException('[daysByStatus] must hold non-negative integers.');
            }

            $days[(string) $status] = $count;
        }

        $overtime = [];

        foreach ($approvedOvertimeMinutesByMultiplier as $multiplier => $minutes) {
            if (preg_match('/\A\d+(?:\.\d+)?\z/', (string) $multiplier) !== 1 || ! is_int($minutes) || $minutes < 0) {
                throw new InvalidArgumentException('[approvedOvertimeMinutesByMultiplier] must map a decimal string to non-negative minutes.');
            }

            $overtime[(string) $multiplier] = $minutes;
        }

        foreach ([$workedMinutes, $breakMinutes, $lateMinutes, $earlyLeaveMinutes, $unsettledDays] as $figure) {
            if ($figure < 0) {
                throw new InvalidArgumentException('A total must not be negative.');
            }
        }

        foreach (['leavePaidQuantity' => $leavePaidQuantity, 'leaveUnpaidQuantity' => $leaveUnpaidQuantity] as $name => $quantity) {
            if (preg_match(AttendanceDay::QUANTITY_PATTERN, $quantity) !== 1) {
                throw new InvalidArgumentException("[{$name}] must be a decimal string with exactly four decimals.");
            }
        }

        $this->daysByStatus = $days;
        $this->approvedOvertimeMinutesByMultiplier = $overtime;
    }

    /** The totals of nothing: zero days of each status, zero minutes, zero leave. */
    public static function none(): self
    {
        return new self(array_fill_keys(AttendanceDay::STATUSES, 0), 0, 0, 0, 0, [], 0, '0.0000', '0.0000');
    }
}
