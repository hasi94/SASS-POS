<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\DeleteShiftAssignment;

/**
 * Delete a mistaken shift assignment (T-041 AC-25).
 */
final class DeleteShiftAssignment
{
    public function __construct(
        public readonly string $assignmentId,
        public readonly ?string $actorId = null,
    ) {}
}
