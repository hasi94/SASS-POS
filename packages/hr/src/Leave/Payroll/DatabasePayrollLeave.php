<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Payroll;

use Flexipos\Contracts\Hr\LeaveDay;
use Flexipos\Contracts\Hr\LeaveReadiness;
use Flexipos\Contracts\Hr\LeaveTotals;
use Flexipos\Contracts\Hr\PayrollLeave;
use Flexipos\Contracts\Hr\PayrollLeaveRefusal;
use Flexipos\Contracts\Hr\PayrollLeaveRefused;
use Flexipos\Hr\Attendance\Rules\WallClock;
use Flexipos\Hr\Attendance\Support\EventLocation;
use Flexipos\Hr\Leave\Rows\RequestDayRows;
use Flexipos\Hr\Leave\Rows\RequestRows;
use Flexipos\Hr\Leave\Support\LeaveDays;
use Flexipos\Hr\Leave\Support\LeaveLimits;

/**
 * What payroll reads of leave (T-044 plan step 16, Ruling 11, AC-59 to AC-62,
 * D-27): HR's implementation of {@see PayrollLeave}.
 *
 * **Three reads, no lock, no write, no permission check of its own** (the
 * calling module authorizes). Only **approved** requests contribute their
 * counted dates, so cancelling or revoking one removes its dates at once; a date
 * a request does not count never appears; `is_paid` and the type's code are the
 * type's current values, which cannot have changed since the request because both
 * are immutable while a request references the type. Quantities are four-decimal
 * strings, summed in whole half days and never as floats, and nothing returned
 * carries a reason, a note or any personal data.
 *
 * Readiness counts every **pending** request of the employees whose range
 * intersects the asked range, a soft-deleted employee's included.
 *
 * Every refusal is a {@see PayrollLeaveRefused}: `validation` for a malformed
 * id or date or an empty list, `range_invalid` for a reversed range, a range
 * over 366 days and a list over 500.
 */
final class DatabasePayrollLeave implements PayrollLeave
{
    public function __construct(
        private readonly RequestDayRows $days,
        private readonly RequestRows $requests,
    ) {}

    /**
     * @return list<LeaveDay>
     *
     * @throws PayrollLeaveRefused validation, range_invalid
     */
    public function days(string $employeeId, string $from, string $to): array
    {
        $employee = $this->employee($employeeId);
        [$from, $to] = $this->range($from, $to);

        return array_map(
            static fn (object $row): LeaveDay => new LeaveDay(
                (string) $row->employee_id,
                substr((string) $row->leave_date, 0, 10),
                (string) $row->leave_request_id,
                (string) $row->leave_type_id,
                (string) $row->code,
                (bool) $row->is_paid,
                LeaveDays::fromStored($row->quantity)->toStored(),
                $row->half_day_period === null ? null : (string) $row->half_day_period,
            ),
            $this->days->approvedOfEmployeeInRangeUnlocked($employee, $from, $to),
        );
    }

    /**
     * @throws PayrollLeaveRefused validation, range_invalid
     */
    public function totals(string $employeeId, string $from, string $to): LeaveTotals
    {
        $paid = LeaveDays::zero();
        $unpaid = LeaveDays::zero();
        $dates = [];

        foreach ($this->days($employeeId, $from, $to) as $day) {
            $quantity = LeaveDays::fromStored($day->quantity);

            if ($day->isPaid) {
                $paid = $paid->plus($quantity);
            } else {
                $unpaid = $unpaid->plus($quantity);
            }

            $dates[$day->leaveDate] = true;
        }

        return new LeaveTotals($paid->toStored(), $unpaid->toStored(), count($dates));
    }

    /**
     * @param  list<string>  $employeeIds
     *
     * @throws PayrollLeaveRefused validation, range_invalid
     */
    public function readiness(array $employeeIds, string $from, string $to): LeaveReadiness
    {
        if ($employeeIds === []) {
            throw PayrollLeaveRefused::because(PayrollLeaveRefusal::Validation, 'At least one employee is required.');
        }

        if (count($employeeIds) > LeaveLimits::CONTRACT_EMPLOYEES_MAX) {
            throw PayrollLeaveRefused::because(PayrollLeaveRefusal::RangeInvalid, 'At most '.LeaveLimits::CONTRACT_EMPLOYEES_MAX.' employees may be asked at once.');
        }

        $ids = array_values(array_unique(array_map($this->employee(...), $employeeIds)));
        [$from, $to] = $this->range($from, $to);
        $pending = $this->requests->pendingCountInRangeUnlocked($ids, $from, $to);

        return new LeaveReadiness($pending, $pending === 0);
    }

    /**
     * @throws PayrollLeaveRefused validation
     */
    private function employee(string $employeeId): string
    {
        $id = EventLocation::wellFormed($employeeId);

        if ($id === null) {
            throw PayrollLeaveRefused::because(PayrollLeaveRefusal::Validation, 'An employee id is not a 26-character ULID.');
        }

        return $id;
    }

    /**
     * @return array{0: string, 1: string}
     *
     * @throws PayrollLeaveRefused validation, range_invalid
     */
    private function range(string $from, string $to): array
    {
        if (! WallClock::isRealDate($from) || ! WallClock::isRealDate($to)) {
            throw PayrollLeaveRefused::because(PayrollLeaveRefusal::Validation, 'A date is not a real Y-m-d date.');
        }

        $span = WallClock::daysBetween($from, $to);

        if ($span < 0 || $span + 1 > LeaveLimits::CONTRACT_RANGE_MAX) {
            throw PayrollLeaveRefused::because(PayrollLeaveRefusal::RangeInvalid, 'The range is reversed or longer than '.LeaveLimits::CONTRACT_RANGE_MAX.' days.');
        }

        return [$from, $to];
    }
}
