<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Features\ListLeaveTypes;

/**
 * List live leave types, keyset-paged by `(code, id)` (T-044 AC-19).
 *
 * Every value is `mixed`: the handler validates, so `"50"` is refused rather
 * than turned into 50 by a type declaration.
 */
final class ListLeaveTypes
{
    /**
     * @param  array<array-key, mixed>  $filters  `is_active`, `name`
     */
    public function __construct(
        public readonly array $filters = [],
        public readonly mixed $pageSize = null,
        public readonly mixed $cursor = null,
        public readonly ?string $actorId = null,
    ) {}
}
