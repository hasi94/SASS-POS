<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Features\GetLeaveType;

/**
 * Read one leave type (T-044 AC-19).
 */
final class GetLeaveType
{
    public function __construct(
        public readonly string $leaveTypeId,
        public readonly ?string $actorId = null,
    ) {}
}
