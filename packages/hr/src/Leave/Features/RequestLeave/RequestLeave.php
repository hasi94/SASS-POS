<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Features\RequestLeave;

/**
 * Request leave for one employee, one type and one date range (T-044 AC-27 to
 * AC-43).
 */
final class RequestLeave
{
    /**
     * @param  array<array-key, mixed>  $fields  `id` (optional), `employee_id`, `leave_type_id`, `branch_id`, `from_date`, `to_date`, `is_half_day` (optional), `half_day_period`, `reason` (optional): validated by the handler
     */
    public function __construct(
        public readonly array $fields,
        public readonly ?string $actorId = null,
    ) {}
}
