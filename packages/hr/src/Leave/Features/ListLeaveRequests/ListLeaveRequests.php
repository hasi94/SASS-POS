<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Features\ListLeaveRequests;

/**
 * List leave requests, keyset-paged by `(from_date, id)` (T-044 AC-45).
 *
 * Every value is `mixed`: the handler validates.
 */
final class ListLeaveRequests
{
    /**
     * @param  array<array-key, mixed>  $filters  `employee_id`, `leave_type_id`, `branch_id`, `status`, `from`, `to`
     */
    public function __construct(
        public readonly array $filters = [],
        public readonly mixed $pageSize = null,
        public readonly mixed $cursor = null,
        public readonly ?string $actorId = null,
    ) {}
}
