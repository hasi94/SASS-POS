<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Features\ListLeaveLedgerEntries;

/**
 * List an employee's ledger entries, keyset-paged by `(created_at, id)` (T-044
 * AC-26).
 *
 * Every value is `mixed`: the handler validates.
 */
final class ListLeaveLedgerEntries
{
    /**
     * @param  array<array-key, mixed>  $filters  `leave_type_id`, `period_year`, `kind`
     */
    public function __construct(
        public readonly mixed $employeeId,
        public readonly array $filters = [],
        public readonly mixed $pageSize = null,
        public readonly mixed $cursor = null,
        public readonly ?string $actorId = null,
    ) {}
}
