<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\CancelCorrection;

/**
 * Withdraw one's own pending correction (T-041 AC-51).
 *
 * `$branchId` is the branch the caller states, asked for the permission before
 * any read; a missing or malformed one is `not_permitted` (D-44).
 */
final class CancelCorrection
{
    public function __construct(
        public readonly string $correctionId,
        public readonly ?string $branchId,
        public readonly ?string $actorId = null,
    ) {}
}
