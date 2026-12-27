<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Hr;

/**
 * The leave that knows nothing (T-044 plan Ruling 11, AC-62, D-27; the
 * {@see NoPayrollAttendance} precedent).
 *
 * Every question answers "nothing": an empty list, zero totals, no pending
 * request and `ready` true. It sits beside the interface so a consumer's
 * fixture need not import HR.
 */
final class NoPayrollLeave implements PayrollLeave
{
    public function days(string $employeeId, string $from, string $to): array
    {
        return [];
    }

    public function totals(string $employeeId, string $from, string $to): LeaveTotals
    {
        return LeaveTotals::none();
    }

    public function readiness(array $employeeIds, string $from, string $to): LeaveReadiness
    {
        return LeaveReadiness::allClear();
    }
}
