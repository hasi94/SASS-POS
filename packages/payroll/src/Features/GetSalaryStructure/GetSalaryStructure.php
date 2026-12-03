<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Features\GetSalaryStructure;

/**
 * Read one salary structure with its lines (T-048 AC-24). The id is `mixed` so the handler judges its shape.
 */
final class GetSalaryStructure
{
    public function __construct(
        public readonly mixed $structureId,
        public readonly ?string $actorId = null,
    ) {}
}
