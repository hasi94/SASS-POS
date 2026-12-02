<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Features\CreateSalaryStructure;

/**
 * Create a salary structure (T-048 AC-18). The body is validated by `SalaryStructureInput::forCreate`.
 */
final class CreateSalaryStructure
{
    /**
     * @param  array<array-key, mixed>  $fields  `structure_id`, `code`, `name`, optional `description`
     */
    public function __construct(
        public readonly array $fields,
        public readonly ?string $actorId = null,
    ) {}
}
