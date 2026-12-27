<?php

declare(strict_types=1);

namespace Flexipos\Finance\Cash;

/**
 * A bank transaction reversal request after every pure check (T-043 plan
 * Ruling 6 step 2, AC-39).
 *
 * The id is folded to upper case, the date is a real strict `Y-m-d` and the
 * reason is trimmed and 1 to 500 characters.
 */
final readonly class BankTransactionReversalDraft
{
    public function __construct(
        public string $bankTransactionId,
        public string $reversalDate,
        public string $reason,
    ) {}
}
