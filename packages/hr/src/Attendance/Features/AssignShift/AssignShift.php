<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\AssignShift;

/**
 * Assign a work shift to an employee on chosen weekdays (T-041 AC-21 to AC-23).
 */
final class AssignShift
{
    /**
     * @param  array<array-key, mixed>  $fields  the request body, validated by `AssignmentRules::forCreate`
     */
    public function __construct(
        public readonly array $fields,
        public readonly ?string $actorId = null,
    ) {}
}
