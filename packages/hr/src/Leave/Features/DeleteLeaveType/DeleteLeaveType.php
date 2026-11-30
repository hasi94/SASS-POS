<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Features\DeleteLeaveType;

/**
 * Soft-delete a leave type (T-044 AC-18).
 */
final class DeleteLeaveType
{
    public function __construct(
        public readonly string $leaveTypeId,
        public readonly ?string $actorId = null,
    ) {}
}
