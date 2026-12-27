<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\GetShift;

/**
 * Read one work shift (T-041 AC-20).
 */
final class GetShift
{
    public function __construct(
        public readonly string $shiftId,
        public readonly ?string $actorId = null,
    ) {}
}
