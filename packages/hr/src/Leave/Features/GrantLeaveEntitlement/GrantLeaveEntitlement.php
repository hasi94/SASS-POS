<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Features\GrantLeaveEntitlement;

/**
 * Grant an employee a year's entitlement of one leave type (T-044 AC-21, AC-22).
 */
final class GrantLeaveEntitlement
{
    /**
     * @param  array<array-key, mixed>  $fields  `employee_id`, `leave_type_id`, `period_year`, optional `days`: validated by the handler
     */
    public function __construct(
        public readonly array $fields,
        public readonly ?string $actorId = null,
    ) {}
}
