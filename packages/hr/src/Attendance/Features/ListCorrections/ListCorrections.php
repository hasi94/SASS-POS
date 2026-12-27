<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\ListCorrections;

/**
 * List corrections, keyset-paged by `(requested_at, id)` (T-041 AC-54).
 */
final class ListCorrections
{
    /**
     * @param  array<array-key, mixed>  $filters  `employee_id`, `branch_id`, `status`, `from`, `to`
     */
    public function __construct(
        public readonly array $filters = [],
        public readonly mixed $pageSize = null,
        public readonly mixed $cursor = null,
        public readonly ?string $actorId = null,
    ) {}
}
