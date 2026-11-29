<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Hr;

/**
 * What payroll reads and locks of attendance, and nothing else (T-041 plan
 * Ruling 9, AC-67 to AC-71, D-23, D-24).
 *
 * **Exactly five questions.** Payroll reads the derived day, never a punch: no
 * value returned here carries a punch, a note, a correction reason or any
 * personal data. Only approved overtime is payable. The contract has **no
 * permission check of its own**: the calling module authorizes (payroll's own
 * finance permission), because a published port never authorizes its own
 * callers.
 *
 * Ranges are `Y-m-d` strings, at most 366 days, and employee lists at most 500
 * (`range_invalid`). Implemented by `packages/hr`; {@see NoPayrollAttendance}
 * is the answer-nothing default for consumers' fixtures, beside the
 * interface, so a consumer need not import HR.
 */
interface PayrollAttendance
{
    /**
     * Each stored day of the employee in the range, in date order. A date with
     * no row is not returned; a day in progress or flagged is returned with
     * its flags and never dropped or defaulted.
     *
     * @return list<AttendanceDay>
     *
     * @throws PayrollAttendanceRefused validation, range_invalid
     */
    public function days(string $employeeId, string $from, string $to): array;

    /**
     * The totals over the same days.
     *
     * @throws PayrollAttendanceRefused validation, range_invalid
     */
    public function totals(string $employeeId, string $from, string $to): AttendanceTotals;

    /**
     * Whether the range can be locked for these employees, and what blocks it.
     *
     * @param  list<string>  $employeeIds
     *
     * @throws PayrollAttendanceRefused validation, range_invalid
     */
    public function readiness(array $employeeIds, string $from, string $to): AttendanceReadiness;

    /**
     * Run the rebuild for the set, then, all or nothing, lock every day of the
     * range under the reference.
     *
     * @param  list<string>  $employeeIds
     *
     * @throws PayrollAttendanceRefused validation, range_invalid, not_ready (carrying the readiness), day_locked
     */
    public function lock(array $employeeIds, string $from, string $to, string $reference, string $actorId): AttendanceLockResult;

    /**
     * Unlock every day carrying the reference; the number of days unlocked.
     *
     * @throws PayrollAttendanceRefused validation, not_found
     */
    public function unlock(string $reference, string $actorId): int;
}
