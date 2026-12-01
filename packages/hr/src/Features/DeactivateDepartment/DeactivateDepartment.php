<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\DeactivateDepartment;

/**
 * Deactivate a department (T-038 AC-24).
 */
final class DeactivateDepartment
{
    public function __construct(
        public readonly string $departmentId,
        public readonly ?string $actorId = null,
    ) {}
}
