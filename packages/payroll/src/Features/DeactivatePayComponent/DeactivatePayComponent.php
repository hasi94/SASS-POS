<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Features\DeactivatePayComponent;

/**
 * Deactivate a pay component (T-048 AC-16, AC-17). The id is `mixed` so the handler judges its shape.
 */
final class DeactivatePayComponent
{
    public function __construct(
        public readonly mixed $componentId,
        public readonly ?string $actorId = null,
    ) {}
}
