<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\ApproveCorrection;

/**
 * Approve a pending correction (T-041 AC-49, AC-50, AC-52).
 *
 * `$branchId` is the branch the caller states, asked for the permission before
 * any read; a missing or malformed one, or one other than the correction's own,
 * is `not_permitted` (D-44).
 */
final class ApproveCorrection
{
    public function __construct(
        public readonly string $correctionId,
        public readonly ?string $branchId,
        public readonly ?string $actorId = null,
    ) {}
}
