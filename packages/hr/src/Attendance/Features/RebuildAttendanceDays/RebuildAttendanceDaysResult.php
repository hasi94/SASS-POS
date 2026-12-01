<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\RebuildAttendanceDays;

/**
 * What a rebuild did (T-041 AC-61): the employees walked, the day rows written
 * and the locked days skipped, never changed.
 */
final readonly class RebuildAttendanceDaysResult
{
    public function __construct(
        public int $employees,
        public int $daysWritten,
        public int $daysLockedSkipped,
    ) {}
}
