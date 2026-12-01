<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\ReactivateDepartment;

/**
 * Reactivate a department (T-038 AC-24).
 */
final class ReactivateDepartment
{
    public function __construct(
        public readonly string $departmentId,
        public readonly ?string $actorId = null,
    ) {}
}
