<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Features\ListSalaryAssignments;

/**
 * One employee's assignment history, newest first (T-048 AC-36).
 */
final class ListSalaryAssignments
{
    /**
     * @param  array<array-key, mixed>  $filters  `employee_id` (required), `from`, `to`
     * @param  mixed  $cursor  null, or `{after_effective_from, after_revision}` as the previous page returned it
     */
    public function __construct(
        public readonly array $filters,
        public readonly mixed $pageSize = null,
        public readonly mixed $cursor = null,
        public readonly ?string $actorId = null,
    ) {}
}
