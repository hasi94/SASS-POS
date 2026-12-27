<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\GetGeneralLedger;

/**
 * One account's general ledger over a date range, one page at a time (T-049
 * AC-24 to AC-32).
 *
 * `body` holds `account_id`, `from` and `to` (all required), and optionally
 * `branch_id`, `page_size` and the three halves of the keyset cursor
 * (`after_entry_date`, `after_number`, `after_line_no`: all or none). Any other
 * key is `unknown_field`. The body is a plain array and nothing of it is read
 * before the caller's permission is checked.
 */
final class GetGeneralLedger
{
    /**
     * @param  array<array-key, mixed>  $body
     */
    public function __construct(
        public readonly array $body = [],
        public readonly ?string $actorId = null,
    ) {}
}
