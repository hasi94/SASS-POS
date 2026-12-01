<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\ListShifts;

/**
 * List live shifts, keyset-paged by `(code, id)` (T-041 AC-20).
 *
 * Every value is `mixed`: the handler validates, so `"50"` is refused rather
 * than turned into 50 by a type declaration.
 */
final class ListShifts
{
    /**
     * @param  array<array-key, mixed>  $filters  `is_active`, `branch_id`, `name`
     */
    public function __construct(
        public readonly array $filters = [],
        public readonly mixed $pageSize = null,
        public readonly mixed $cursor = null,
        public readonly ?string $actorId = null,
    ) {}
}
