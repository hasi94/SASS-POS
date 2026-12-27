<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Structures;

/**
 * A validated structure update body (T-048 AC-19): `name` when supplied, and
 * `description` when `descriptionSupplied` (null then means "clear it").
 */
final readonly class SalaryStructureChanges
{
    public function __construct(
        public ?string $name,
        public bool $descriptionSupplied,
        public ?string $description,
    ) {}
}
