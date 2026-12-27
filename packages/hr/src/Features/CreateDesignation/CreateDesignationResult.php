<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\CreateDesignation;

/**
 * The id of the designation a {@see CreateDesignationHandler} created.
 */
final readonly class CreateDesignationResult
{
    public function __construct(public string $designationId) {}
}
