<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Features\ListOpenSessions;

/**
 * List who is clocked in, keyset-paged by `(since, employee)` (T-041 AC-53, the
 * missed clock-out report).
 */
final class ListOpenSessions
{
    /**
     * @param  array<array-key, mixed>  $filters  `branch_id` and `stale_only`
     */
    public function __construct(
        public readonly array $filters = [],
        public readonly mixed $pageSize = null,
        public readonly mixed $cursor = null,
        public readonly ?string $actorId = null,
    ) {}
}
