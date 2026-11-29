<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\ReactivateShift;

/**
 * Reactivate a work shift (T-041 AC-18).
 */
final class ReactivateShift
{
    public function __construct(
        public readonly string $shiftId,
        public readonly ?string $actorId = null,
    ) {}
}
