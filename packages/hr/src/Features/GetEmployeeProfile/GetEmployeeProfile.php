<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\GetEmployeeProfile;

/**
 * Read one employee's profile (T-038 AC-52, AC-53, D-49).
 *
 * `includeSensitive` is `mixed` so a non-boolean can be refused: `"true"`,
 * `1` and an explicit `null` are `validation`, never coerced.
 */
final class GetEmployeeProfile
{
    public function __construct(
        public readonly string $employeeId,
        public readonly mixed $includeSensitive = false,
        public readonly ?string $actorId = null,
    ) {}
}
