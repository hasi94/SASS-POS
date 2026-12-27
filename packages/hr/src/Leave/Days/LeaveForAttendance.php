<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Days;

use Flexipos\Hr\Leave\Rows\RequestDayRows;
use Flexipos\Hr\Leave\Rows\RequestRows;
use Flexipos\Hr\Leave\Support\LeaveDays;

/**
 * The one door from attendance into leave (T-045 plan Ruling 1, AC-6, AC-37,
 * AC-48, D-11, D-36).
 *
 * Attendance never names a leave table or a leave rows class: when it works out
 * a day it asks these two questions of this leave-owned class and gets plain
 * values back. Both are **plain reads**, taken inside the caller's transaction
 * **after the employee's row lock**: every writer of an employee's leave rows
 * and of the employee's attendance rows holds that row exclusively, so a plain
 * read sees all of their committed work, and a locking read of a range that may
 * be empty (a gap lock on InnoDB) is never needed (T-044 D-57; `[ENGINE]`, NOT
 * VERIFIED on the stand-in). The class carries no permission check: the calling
 * operation authorizes.
 *
 * - {@see self::factsOf()}: the approved leave of one employee over an
 *   inclusive date range, by date. **Only `approved` requests count**; pending,
 *   rejected and cancelled requests are never returned. A deactivated leave type
 *   and a soft-deleted employee do not hide a fact: history stays readable.
 * - {@see self::employeesWithLeave()}: the employees with an approved request
 *   that overlaps the range, in id order. A superset of those with a counted
 *   date in the range, and harmless (T-045 Q-12): the dates still come from
 *   {@see self::factsOf()}.
 */
final class LeaveForAttendance
{
    public function __construct(
        private readonly RequestDayRows $days,
        private readonly RequestRows $requests,
    ) {}

    /**
     * @return array<string, list<LeaveDayFact>> `Y-m-d` => facts of that date, in request id order; a date with none is absent
     */
    public function factsOf(string $employeeId, string $from, string $to): array
    {
        $facts = [];

        foreach ($this->days->approvedFactsOfEmployeeInRangeUnlocked($employeeId, $from, $to) as $row) {
            $date = substr((string) $row->leave_date, 0, 10);
            $quantity = LeaveDays::fromStored($row->quantity);

            $facts[$date][] = new LeaveDayFact(
                (string) $row->leave_request_id,
                $date,
                $quantity->halves,
                $quantity->toStored(),
                (bool) $row->is_paid,
                $row->half_day_period === null ? null : (string) $row->half_day_period,
            );
        }

        return $facts;
    }

    /**
     * @return list<string> employee ids, in id order
     */
    public function employeesWithLeave(string $from, string $to): array
    {
        return $this->requests->employeesWithApprovedInRangeUnlocked($from, $to);
    }
}
