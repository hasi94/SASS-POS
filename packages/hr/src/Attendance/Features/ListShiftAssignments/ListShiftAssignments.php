<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\ListShiftAssignments;

/**
 * List one employee's shift assignments, keyset-paged by `(effective_from, id)`
 * (T-041 AC-26).
 */
final class ListShiftAssignments
{
    /**
     * @param  array<array-key, mixed>  $filters  a date window: `from` and `to`
     */
    public function __construct(
        public readonly string $employeeId,
        public readonly array $filters = [],
        public readonly mixed $pageSize = null,
        public readonly mixed $cursor = null,
        public readonly ?string $actorId = null,
    ) {}
}
