<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Features\ReactivateLeaveType;

/**
 * Reactivate a leave type (T-044 AC-17).
 */
final class ReactivateLeaveType
{
    public function __construct(
        public readonly string $leaveTypeId,
        public readonly ?string $actorId = null,
    ) {}
}
