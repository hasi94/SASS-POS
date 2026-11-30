<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Features\AdjustLeaveBalance;

/**
 * Adjust an employee's balance of one leave type for one year by a signed
 * number of days, with a note (T-044 AC-23, AC-24).
 */
final class AdjustLeaveBalance
{
    /**
     * @param  array<array-key, mixed>  $fields  `employee_id`, `leave_type_id`, `period_year`, `days`, `note`: validated by the handler
     */
    public function __construct(
        public readonly array $fields,
        public readonly ?string $actorId = null,
    ) {}
}
