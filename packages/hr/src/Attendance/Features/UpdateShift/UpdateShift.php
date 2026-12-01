<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\UpdateShift;

/**
 * Update a work shift's terms (T-041 AC-17).
 */
final class UpdateShift
{
    /**
     * @param  array<array-key, mixed>  $fields  only the fields to change, merged into the stored shift and judged whole
     */
    public function __construct(
        public readonly string $shiftId,
        public readonly array $fields,
        public readonly ?string $actorId = null,
    ) {}
}
