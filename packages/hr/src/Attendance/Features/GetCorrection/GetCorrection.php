<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\GetCorrection;

/**
 * Read one correction (T-041 AC-54).
 */
final class GetCorrection
{
    public function __construct(
        public readonly string $correctionId,
        public readonly ?string $actorId = null,
    ) {}
}
