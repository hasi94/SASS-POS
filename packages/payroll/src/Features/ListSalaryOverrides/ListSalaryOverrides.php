<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Features\ListSalaryOverrides;

/**
 * One employee's override history, by component code then newest first (T-048 AC-43).
 */
final class ListSalaryOverrides
{
    /**
     * @param  array<array-key, mixed>  $filters  `employee_id` (required), `component_id`, `from`, `to`
     * @param  mixed  $cursor  null, or `{after_code, after_effective_from, after_revision}` as the previous page returned it
     */
    public function __construct(
        public readonly array $filters,
        public readonly mixed $pageSize = null,
        public readonly mixed $cursor = null,
        public readonly ?string $actorId = null,
    ) {}
}
