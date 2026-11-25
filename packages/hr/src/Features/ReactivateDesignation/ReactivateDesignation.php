<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\ReactivateDesignation;

/**
 * Reactivate a designation (T-038 AC-36).
 */
final class ReactivateDesignation
{
    public function __construct(
        public readonly string $designationId,
        public readonly ?string $actorId = null,
    ) {}
}
