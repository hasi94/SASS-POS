<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Features\ListSalaryStructures;

/**
 * List salary structures (T-048 AC-24): live rows ordered by code then id, paged by
 * the keyset `(after_code, after_id)`. The page size and the position are `mixed`
 * so the handler judges their shape.
 */
final class ListSalaryStructures
{
    /**
     * @param  array<array-key, mixed>  $filters  `is_active`, `q`
     */
    public function __construct(
        public readonly array $filters = [],
        public readonly mixed $pageSize = null,
        public readonly mixed $afterCode = null,
        public readonly mixed $afterId = null,
        public readonly ?string $actorId = null,
    ) {}
}
