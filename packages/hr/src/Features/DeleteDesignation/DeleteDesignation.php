<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\DeleteDesignation;

/**
 * Soft-delete a designation (T-038 AC-37).
 */
final class DeleteDesignation
{
    public function __construct(
        public readonly string $designationId,
        public readonly ?string $actorId = null,
    ) {}
}
