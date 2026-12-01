<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\UpdateEmployeeProfile;

/**
 * Update the HR profile of an employee (T-038 AC-48).
 */
final class UpdateEmployeeProfile
{
    /**
     * @param  array<array-key, mixed>  $fields  the request body, validated by `ProfileInput::update`
     */
    public function __construct(
        public readonly string $employeeId,
        public readonly array $fields,
        public readonly ?string $actorId = null,
    ) {}
}
