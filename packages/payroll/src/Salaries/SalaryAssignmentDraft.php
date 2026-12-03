<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Salaries;

use Brick\Math\BigDecimal;

/**
 * A salary assignment request that passed every pure check (T-050 plan Ruling 5
 * step 2): ids upper-cased, the basic salary an exact decimal, the reason
 * trimmed (null when blank).
 */
final readonly class SalaryAssignmentDraft
{
    public function __construct(
        public string $assignmentId,
        public string $employeeId,
        public string $effectiveFrom,
        public ?string $structureId,
        public BigDecimal $basicSalary,
        public PayFrequency $payFrequency,
        public ?string $reason,
    ) {}
}
