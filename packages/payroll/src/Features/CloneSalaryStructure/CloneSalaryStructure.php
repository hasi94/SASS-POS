<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Features\CloneSalaryStructure;

/**
 * Clone a salary structure with its lines (T-048 AC-23). The body is validated by `SalaryStructureInput::forClone`.
 */
final class CloneSalaryStructure
{
    /**
     * @param  array<array-key, mixed>  $fields  `structure_id`, `source_structure_id`, `code`, `name`, optional `description`
     */
    public function __construct(
        public readonly array $fields,
        public readonly ?string $actorId = null,
    ) {}
}
