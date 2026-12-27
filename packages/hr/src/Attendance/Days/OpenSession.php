<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Days;

/**
 * An employee's open session as a read finds it (T-041 AC-41, AC-53, AC-60,
 * AC-68): its clock-in instant in epoch milliseconds, the business date every
 * punch of the session carries, and the branch it began at.
 */
final readonly class OpenSession
{
    public function __construct(
        public string $employeeId,
        public int $sinceMs,
        public string $businessDate,
        public string $branchId,
    ) {}
}
