<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\CreateDepartment;

/**
 * The id of the department a {@see CreateDepartmentHandler} created.
 */
final readonly class CreateDepartmentResult
{
    public function __construct(public string $departmentId) {}
}
