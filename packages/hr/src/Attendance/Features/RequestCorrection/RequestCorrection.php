<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\RequestCorrection;

/**
 * Ask for a correction to one employee's punches on one business date (T-041
 * AC-47).
 */
final class RequestCorrection
{
    /**
     * @param  array<array-key, mixed>  $fields  `employee_id`, `branch_id`, `business_date`, `reason`, `changes`
     */
    public function __construct(
        public readonly array $fields,
        public readonly ?string $actorId = null,
    ) {}
}
