<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\ListTransfers;

/**
 * List transfers, newest first, keyset-paged by `(transfer_date, transfer_id)`
 * (T-042 AC-68).
 *
 * Every value is `mixed`: a caller's page size, cursor and filter values are
 * validated by the handler, never trusted by a type declaration that would
 * turn `"50"` into 50 before it could be refused.
 */
final class ListTransfers
{
    /**
     * @param  array<array-key, mixed>  $filters  `from`, `to`, `status`, `financial_account_id`
     */
    public function __construct(
        public readonly array $filters = [],
        public readonly mixed $pageSize = null,
        public readonly mixed $afterTransferDate = null,
        public readonly mixed $afterTransferId = null,
        public readonly ?string $actorId = null,
    ) {}
}
