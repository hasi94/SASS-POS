<?php

declare(strict_types=1);

namespace Flexipos\Hr\Features\ListDepartments;

/**
 * List live departments, keyset-paged by `(code, id)` (T-038 AC-26).
 *
 * Every value is `mixed`: a caller's page size, cursor and filter values are
 * validated by the handler, never trusted to a type declaration that would
 * turn `"50"` into 50 before it could be refused.
 */
final class ListDepartments
{
    /**
     * @param  array<array-key, mixed>  $filters  `parent_id`, `is_active`, `branch_id`, `name`
     */
    public function __construct(
        public readonly array $filters = [],
        public readonly mixed $pageSize = null,
        public readonly mixed $cursor = null,
        public readonly ?string $actorId = null,
    ) {}
}
