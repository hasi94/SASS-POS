<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\DeleteShift;

/**
 * Soft-delete a work shift (T-041 AC-19).
 */
final class DeleteShift
{
    public function __construct(
        public readonly string $shiftId,
        public readonly ?string $actorId = null,
    ) {}
}
