<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Features\CreateLeaveType;

/**
 * Create a leave type (T-044 AC-14, AC-15).
 */
final class CreateLeaveType
{
    /**
     * @param  array<array-key, mixed>  $fields  the request body, validated by `TypeRules::forCreate`
     */
    public function __construct(
        public readonly array $fields,
        public readonly ?string $actorId = null,
    ) {}
}
