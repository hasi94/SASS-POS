<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Calculation;

use Flexipos\Payroll\Salaries\PayFrequency;

/**
 * Everything the pure core needs, and nothing it must fetch (T-048 AC-44,
 * Ruling 7): the basic salary, the rounding places and the resolved lines.
 *
 * The identity fields (`employeeId`, `date`, `assignmentId`, `structureId`,
 * `payFrequency`) are echoed into the result so the later payroll tasks hold one
 * shape (AC-52, AC-86); the calculation does not interpret them.
 */
final readonly class CalculationInput
{
    /**
     * @param  list<CalculationLine>  $lines
     */
    public function __construct(
        public string $employeeId,
        public string $date,
        public string $assignmentId,
        public ?string $structureId,
        public PayFrequency $payFrequency,
        public string $basicSalary,
        public int $roundingPlaces,
        public array $lines,
    ) {}
}
