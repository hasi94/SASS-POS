<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\UpdateDesignation;

/**
 * Update a designation's name, level or department (T-038 AC-35).
 */
final class UpdateDesignation
{
    /**
     * @param  array<array-key, mixed>  $fields  the request body, validated by `DesignationInput::forUpdate`
     */
    public function __construct(
        public readonly string $designationId,
        public readonly array $fields,
        public readonly ?string $actorId = null,
    ) {}
}
