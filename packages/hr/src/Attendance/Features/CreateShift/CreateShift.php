<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\CreateShift;

/**
 * Create a work shift (T-041 AC-14, AC-15).
 */
final class CreateShift
{
    /**
     * @param  array<array-key, mixed>  $fields  the request body, validated by `ShiftRules::forCreate`
     */
    public function __construct(
        public readonly array $fields,
        public readonly ?string $actorId = null,
    ) {}
}
