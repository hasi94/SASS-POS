<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\ListTransfers;

/**
 * One keyset page of transfer summaries (T-042 AC-68). Pass the two `nextAfter`
 * values back together to get the next page; both are null on the last page.
 * Rows never carry movements.
 */
final readonly class ListTransfersResult
{
    /**
     * @param  list<array<string, mixed>>  $rows
     */
    public function __construct(
        public array $rows,
        public ?string $nextAfterTransferDate,
        public ?string $nextAfterTransferId,
    ) {}
}
