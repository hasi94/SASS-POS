<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\CreateDesignation;

/**
 * Create a designation (T-038 AC-31 to AC-34).
 */
final class CreateDesignation
{
    /**
     * @param  array<array-key, mixed>  $fields  the request body, validated by `DesignationInput::forCreate`
     */
    public function __construct(
        public readonly array $fields,
        public readonly ?string $actorId = null,
    ) {}
}
