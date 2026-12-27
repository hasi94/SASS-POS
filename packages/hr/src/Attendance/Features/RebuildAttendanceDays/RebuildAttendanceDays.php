<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\RebuildAttendanceDays;

/**
 * Recompute the day rows of a date range from the punches (T-041 AC-61).
 */
final class RebuildAttendanceDays
{
    /**
     * @param  array<array-key, mixed>  $fields  `from` and `to` (both required), and optionally `employee_id` or `employee_ids`
     */
    public function __construct(
        public readonly array $fields,
        public readonly ?string $actorId = null,
    ) {}
}
