<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\ApproveOvertime;

/**
 * Approve a pending overtime record (T-041 AC-64).
 *
 * `$branchId` is the branch the caller states, asked for the permission before
 * any read; a missing or malformed one, or one other than the record's own, is
 * `not_permitted` (D-44).
 */
final class ApproveOvertime
{
    public function __construct(
        public readonly string $overtimeId,
        public readonly ?string $branchId,
        public readonly ?string $actorId = null,
    ) {}
}
