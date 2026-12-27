<?php

declare(strict_types=1);

namespace Flexipos\Finance\Cash;

use Brick\Math\BigDecimal;

/**
 * A transfer request after every pure check (T-042 plan Ruling 7 step 3,
 * AC-39 to AC-43).
 *
 * The three ids are folded to upper case, the amount is a positive exact
 * decimal, the source and destination differ, and `reference` and
 * `description` are trimmed with blank as null.
 */
final readonly class TransferDraft
{
    public function __construct(
        public string $transferId,
        public string $fromId,
        public string $toId,
        public BigDecimal $amount,
        public string $transferDate,
        public ?string $reference,
        public ?string $description,
    ) {}
}
