<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\GetDesignation;

/**
 * Read one designation (T-038 AC-38).
 */
final class GetDesignation
{
    public function __construct(
        public readonly string $designationId,
        public readonly ?string $actorId = null,
    ) {}
}
