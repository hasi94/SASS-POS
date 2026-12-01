<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\GetDepartmentTree;

/**
 * Read every live department, nested by parent in code order (T-038 AC-27).
 */
final class GetDepartmentTree
{
    public function __construct(public readonly ?string $actorId = null) {}
}
