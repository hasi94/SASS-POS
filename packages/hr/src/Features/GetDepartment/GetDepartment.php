<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\GetDepartment;

/**
 * Read one department with its child and live-profile counts (T-038 AC-26).
 */
final class GetDepartment
{
    public function __construct(
        public readonly string $departmentId,
        public readonly ?string $actorId = null,
    ) {}
}
