<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Features\GetPayComponent;

/**
 * Read one pay component (T-048 AC-24). The id is `mixed` so the handler judges its shape.
 */
final class GetPayComponent
{
    public function __construct(
        public readonly mixed $componentId,
        public readonly ?string $actorId = null,
    ) {}
}
