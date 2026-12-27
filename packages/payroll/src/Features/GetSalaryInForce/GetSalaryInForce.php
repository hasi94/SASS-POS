<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Features\GetSalaryInForce;

/**
 * The assignment in force for an employee on a date (T-048 AC-60).
 */
final class GetSalaryInForce
{
    /**
     * @param  array<array-key, mixed>  $fields  `employee_id`, `date`
     */
    public function __construct(
        public readonly array $fields,
        public readonly ?string $actorId = null,
    ) {}
}
