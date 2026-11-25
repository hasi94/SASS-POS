<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\CreateDepartment;

/**
 * Create a department (T-038 AC-15 to AC-21, AC-30).
 */
final class CreateDepartment
{
    /**
     * @param  array<array-key, mixed>  $fields  the request body, validated by `DepartmentInput::forCreate`
     */
    public function __construct(
        public readonly array $fields,
        public readonly ?string $actorId = null,
    ) {}
}
