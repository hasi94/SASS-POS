<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\UpdateDepartment;

/**
 * Update a department's name, head or branch (T-038 AC-22).
 */
final class UpdateDepartment
{
    /**
     * @param  array<array-key, mixed>  $fields  the request body, validated by `DepartmentInput::forUpdate`
     */
    public function __construct(
        public readonly string $departmentId,
        public readonly array $fields,
        public readonly ?string $actorId = null,
    ) {}
}
