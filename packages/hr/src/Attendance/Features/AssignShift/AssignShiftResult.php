<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\AssignShift;

/**
 * The id of the assignment an {@see AssignShiftHandler} created.
 */
final readonly class AssignShiftResult
{
    public function __construct(public string $assignmentId) {}
}
