<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Features\AdjustLeaveBalance;

/**
 * What an adjustment wrote: the new ledger entry's id and the signed days it
 * carries, as the four-decimal string the store holds.
 */
final readonly class AdjustLeaveBalanceResult
{
    public function __construct(
        public string $entryId,
        public string $days,
    ) {}
}
