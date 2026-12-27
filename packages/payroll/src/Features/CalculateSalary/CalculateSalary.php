<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Features\CalculateSalary;

/**
 * Calculate an employee's salary on a date from the stored rows (T-048 AC-45, AC-53).
 */
final class CalculateSalary
{
    /**
     * @param  array<array-key, mixed>  $fields  `employee_id`, `date`
     */
    public function __construct(
        public readonly array $fields,
        public readonly ?string $actorId = null,
    ) {}
}
