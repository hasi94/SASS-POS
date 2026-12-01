<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\ListEmployeeProfiles;

/**
 * List employee profiles in the directory shape (T-038 AC-50, AC-51).
 *
 * Every value is `mixed`: the page size, the cursor and the filter values
 * are validated by the handler, never trusted to a type declaration.
 */
final class ListEmployeeProfiles
{
    /**
     * @param  array<array-key, mixed>  $filters  `branch_id`, `department_id`, `designation_id`, `reports_to_employee_id`, `employment_type`, `status`, `name`
     */
    public function __construct(
        public readonly array $filters = [],
        public readonly mixed $pageSize = null,
        public readonly mixed $cursor = null,
        public readonly ?string $actorId = null,
    ) {}
}
