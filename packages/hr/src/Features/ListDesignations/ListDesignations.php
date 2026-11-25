<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\ListDesignations;

/**
 * List live designations, keyset-paged by `(code, id)` (T-038 AC-38).
 *
 * Every value is `mixed`: the handler validates, so `"50"` is refused rather
 * than turned into 50 by a type declaration.
 */
final class ListDesignations
{
    /**
     * @param  array<array-key, mixed>  $filters  `department_id`, `is_active`, `level`, `name`
     */
    public function __construct(
        public readonly array $filters = [],
        public readonly mixed $pageSize = null,
        public readonly mixed $cursor = null,
        public readonly ?string $actorId = null,
    ) {}
}
