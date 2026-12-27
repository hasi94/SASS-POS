<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\CreateEmployeeProfile;

/**
 * Create the HR profile of an existing employee (T-038 AC-39 to AC-47).
 */
final class CreateEmployeeProfile
{
    /**
     * @param  array<array-key, mixed>  $fields  the request body, validated by `ProfileInput::create`
     */
    public function __construct(
        public readonly string $employeeId,
        public readonly array $fields,
        public readonly ?string $actorId = null,
    ) {}
}
