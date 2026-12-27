<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Features\DeactivateSalaryStructure;

/**
 * Deactivate a salary structure (T-048 AC-20). The id is `mixed` so the handler judges its shape.
 */
final class DeactivateSalaryStructure
{
    public function __construct(
        public readonly mixed $structureId,
        public readonly ?string $actorId = null,
    ) {}
}
