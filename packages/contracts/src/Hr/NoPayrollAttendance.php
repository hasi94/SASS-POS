<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Hr;

/**
 * The attendance that knows nothing (T-041 plan Ruling 9, AC-71, D-24; the
 * {@see NoOrgChart} precedent).
 *
 * Every question answers "nothing": an empty list, zero totals with the five
 * status keys and both leave sums `"0.0000"`, `ready` true, a lock of zero days and an unlock of zero. It
 * sits beside the interface so a consumer's fixture need not import HR.
 */
final class NoPayrollAttendance implements PayrollAttendance
{
    public function days(string $employeeId, string $from, string $to): array
    {
        return [];
    }

    public function totals(string $employeeId, string $from, string $to): AttendanceTotals
    {
        return AttendanceTotals::none();
    }

    public function readiness(array $employeeIds, string $from, string $to): AttendanceReadiness
    {
        return AttendanceReadiness::allClear();
    }

    public function lock(array $employeeIds, string $from, string $to, string $reference, string $actorId): AttendanceLockResult
    {
        return new AttendanceLockResult(0, 0);
    }

    public function unlock(string $reference, string $actorId): int
    {
        return 0;
    }
}
