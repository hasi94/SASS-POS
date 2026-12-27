<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\RejectOvertime;

/**
 * Reject a pending overtime record with a decision note (T-041 AC-64).
 *
 * `$branchId` is the branch the caller states (D-44); `$decisionNote` is
 * validated by the handler, 3 to 500 characters after trimming.
 */
final class RejectOvertime
{
    public function __construct(
        public readonly string $overtimeId,
        public readonly ?string $branchId,
        public readonly mixed $decisionNote,
        public readonly ?string $actorId = null,
    ) {}
}
