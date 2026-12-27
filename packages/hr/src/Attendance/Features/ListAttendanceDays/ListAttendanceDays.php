<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\ListAttendanceDays;

/**
 * List the stored day rows, keyset-paged by `(business_date, employee_id)`
 * (T-041 AC-66).
 */
final class ListAttendanceDays
{
    /**
     * @param  array<array-key, mixed>  $filters  `employee_id`, `status`, `needs_review`, `from`, `to`
     */
    public function __construct(
        public readonly array $filters = [],
        public readonly mixed $pageSize = null,
        public readonly mixed $cursor = null,
        public readonly ?string $actorId = null,
    ) {}
}
