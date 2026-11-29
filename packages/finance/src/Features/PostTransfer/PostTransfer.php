<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\PostTransfer;

/**
 * Post a transfer between two financial accounts (T-042 AC-39 to AC-58).
 *
 * `body` is the decoded request: `transfer_id` (the caller's ULID, resent on a
 * retry), `from_financial_account_id`, `to_financial_account_id`, `amount`,
 * `transfer_date`, and optionally `reference` and `description`. Every value
 * is validated by the handler in one fixed order; a key the operation does not
 * define is refused as an unknown field.
 */
final class PostTransfer
{
    /**
     * @param  array<array-key, mixed>  $body
     */
    public function __construct(
        public readonly array $body,
        public readonly ?string $actorId = null,
    ) {}
}
