<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Hr;

/**
 * What payroll reads of leave, and nothing else (T-044 plan Ruling 11, AC-59
 * to AC-62, D-27).
 *
 * **Exactly three questions, all reads.** Payroll reads the counted dates of
 * **approved** requests, never a reason or a note: no value returned here
 * carries free text or any personal data. There is no lock and no unlock: the
 * dates payroll consumed are protected by attendance's own day lock (D-26), and
 * a leave lock is a later task's. The contract has **no permission check of its
 * own**: the calling module authorizes (payroll's own finance permission),
 * because a published port never authorizes its own callers.
 *
 * Ranges are `Y-m-d` strings, at most 366 days both ends counted, and employee
 * lists at most 500 (`range_invalid`). Quantities are decimal strings with four
 * decimals (`"1.0000"`, `"0.5000"`), the stored scale. Implemented by
 * `packages/hr`; {@see NoPayrollLeave} is the answer-nothing default for
 * consumers' fixtures, beside the interface, so a consumer need not import HR.
 */
interface PayrollLeave
{
    /**
     * Each counted date of the employee's approved requests inside the range,
     * in date order and then request order. A cancelled, rejected or pending
     * request contributes nothing; a date a request does not count (a rest day
     * under a working-day type) is never returned.
     *
     * @return list<LeaveDay>
     *
     * @throws PayrollLeaveRefused validation, range_invalid
     */
    public function days(string $employeeId, string $from, string $to): array;

    /**
     * The totals over the same days: paid and unpaid quantities and how many
     * distinct dates carry leave.
     *
     * @throws PayrollLeaveRefused validation, range_invalid
     */
    public function totals(string $employeeId, string $from, string $to): LeaveTotals;

    /**
     * How many **pending** requests of these employees intersect the range, and
     * whether none does: payroll waits for a decision before it consumes a
     * period.
     *
     * @param  list<string>  $employeeIds
     *
     * @throws PayrollLeaveRefused validation, range_invalid
     */
    public function readiness(array $employeeIds, string $from, string $to): LeaveReadiness;
}
