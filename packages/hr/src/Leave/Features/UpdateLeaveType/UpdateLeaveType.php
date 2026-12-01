<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Features\UpdateLeaveType;

/**
 * Update a leave type (T-044 AC-16).
 */
final class UpdateLeaveType
{
    /**
     * @param  array<array-key, mixed>  $fields  only the fields to change, merged into the stored type and judged whole
     */
    public function __construct(
        public readonly string $leaveTypeId,
        public readonly array $fields,
        public readonly ?string $actorId = null,
    ) {}
}
