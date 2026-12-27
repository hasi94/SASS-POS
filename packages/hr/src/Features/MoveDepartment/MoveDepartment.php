<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\MoveDepartment;

/**
 * Move a department, with its whole subtree, under another parent or to the
 * top level (T-038 AC-18, AC-19, AC-23). A null `newParentId` is the top
 * level.
 */
final class MoveDepartment
{
    public function __construct(
        public readonly string $departmentId,
        public readonly ?string $newParentId,
        public readonly ?string $actorId = null,
    ) {}
}
