<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Days;

/**
 * What a rebuild did (T-041 AC-61): how many employees it walked, how many day
 * rows it wrote, and how many it skipped because they are locked.
 */
final readonly class RebuildCounts
{
    public function __construct(
        public int $employees,
        public int $daysWritten,
        public int $daysLockedSkipped,
    ) {}
}
