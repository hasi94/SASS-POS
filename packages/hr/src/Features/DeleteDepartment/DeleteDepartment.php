<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\DeleteDepartment;

/**
 * Soft-delete a department (T-038 AC-25).
 */
final class DeleteDepartment
{
    public function __construct(
        public readonly string $departmentId,
        public readonly ?string $actorId = null,
    ) {}
}
