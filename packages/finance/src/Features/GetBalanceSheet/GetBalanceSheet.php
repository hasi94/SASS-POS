<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\GetBalanceSheet;

/**
 * A balance sheet as at a date (T-049 AC-41 to AC-47).
 *
 * `body` holds `as_at` (required) and optionally `include_zero`. `branch_id` is
 * refused as `branch_filter_not_supported` whatever its value, and any other key
 * is `unknown_field`. The body is a plain array and nothing of it is read before
 * the caller's permission is checked.
 */
final class GetBalanceSheet
{
    /**
     * @param  array<array-key, mixed>  $body
     */
    public function __construct(
        public readonly array $body = [],
        public readonly ?string $actorId = null,
    ) {}
}
