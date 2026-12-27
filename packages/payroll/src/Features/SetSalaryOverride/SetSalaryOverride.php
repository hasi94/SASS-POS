<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Features\SetSalaryOverride;

/**
 * Set or clear one component's value for one employee from a date (T-048 AC-37). The body is validated by `SalaryOverrideInput::parse`.
 */
final class SetSalaryOverride
{
    /**
     * @param  array<array-key, mixed>  $fields  `override_id`, `employee_id`, `component_id`, `effective_from`, one of `amount`, `percent`, `clear`, `reason`
     */
    public function __construct(
        public readonly array $fields,
        public readonly ?string $actorId = null,
    ) {}
}
