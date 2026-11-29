<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\ListAttendanceRecords;

/**
 * List an employee's punches over a business-date range, keyset-paged (T-041
 * AC-42).
 */
final class ListAttendanceRecords
{
    /**
     * @param  array<array-key, mixed>  $filters  `from` and `to`, both required, real `Y-m-d` dates
     */
    public function __construct(
        public readonly string $employeeId,
        public readonly array $filters = [],
        public readonly mixed $pageSize = null,
        public readonly mixed $cursor = null,
        public readonly ?string $actorId = null,
    ) {}
}
