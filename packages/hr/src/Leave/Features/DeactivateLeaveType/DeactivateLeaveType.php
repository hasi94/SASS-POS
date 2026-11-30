<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Features\DeactivateLeaveType;

/**
 * Deactivate a leave type (T-044 AC-17).
 */
final class DeactivateLeaveType
{
    public function __construct(
        public readonly string $leaveTypeId,
        public readonly ?string $actorId = null,
    ) {}
}
