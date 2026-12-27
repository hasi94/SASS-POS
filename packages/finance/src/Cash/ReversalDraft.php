<?php

declare(strict_types=1);

namespace Flexipos\Finance\Cash;

/**
 * A transfer reversal request after every pure check (T-042 plan Ruling 8
 * step 3, AC-61).
 *
 * The transfer id is folded to upper case, the date is a real strict
 * `Y-m-d` and the reason is trimmed and 1 to 500 characters.
 */
final readonly class ReversalDraft
{
    public function __construct(
        public string $transferId,
        public string $reversalDate,
        public string $reason,
    ) {}
}
