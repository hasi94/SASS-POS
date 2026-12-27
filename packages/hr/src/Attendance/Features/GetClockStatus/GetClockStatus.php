<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\GetClockStatus;

/**
 * Ask where an employee stands on the clock (T-041 AC-41).
 *
 * `$branchId` is the branch the caller asks **their own** state at (the key
 * `hr.attendance.clock` is branch-scoped); it plays no part in another
 * employee's state, which `hr.attendance.view` answers company-wide.
 */
final class GetClockStatus
{
    public function __construct(
        public readonly string $employeeId,
        public readonly mixed $branchId = null,
        public readonly ?string $actorId = null,
    ) {}
}
