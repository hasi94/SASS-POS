<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Features\UpdateSalaryStructure;

/**
 * Update a salary structure's `name` and `description` (T-048 AC-19). The id is
 * `mixed` so the handler judges its shape.
 */
final class UpdateSalaryStructure
{
    /**
     * @param  array<array-key, mixed>  $fields
     */
    public function __construct(
        public readonly mixed $structureId,
        public readonly array $fields,
        public readonly ?string $actorId = null,
    ) {}
}
