<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\EndShiftAssignment;

/**
 * End a shift assignment on a date (T-041 AC-24).
 */
final class EndShiftAssignment
{
    /**
     * @param  mixed  $effectiveTo  the new last date of the assignment; validated by the handler, so `"2026-12-31"` is the only accepted shape
     */
    public function __construct(
        public readonly string $assignmentId,
        public readonly mixed $effectiveTo,
        public readonly ?string $actorId = null,
    ) {}
}
