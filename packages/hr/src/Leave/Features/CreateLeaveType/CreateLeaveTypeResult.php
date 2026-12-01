<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Features\CreateLeaveType;

/**
 * The id of the leave type a {@see CreateLeaveTypeHandler} created.
 */
final readonly class CreateLeaveTypeResult
{
    public function __construct(public string $leaveTypeId) {}
}
