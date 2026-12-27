<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Features\ListPayComponents;

/**
 * List pay components (T-048 AC-24): live rows ordered by code then id, paged by
 * the keyset `(after_code, after_id)`. The page size and the position are `mixed`
 * so the handler judges their shape.
 */
final class ListPayComponents
{
    /**
     * @param  array<array-key, mixed>  $filters  `is_active`, `kind`, `calculation`, `q`
     */
    public function __construct(
        public readonly array $filters = [],
        public readonly mixed $pageSize = null,
        public readonly mixed $afterCode = null,
        public readonly mixed $afterId = null,
        public readonly ?string $actorId = null,
    ) {}
}
