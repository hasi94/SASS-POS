<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\GetTrialBalance;

/**
 * A trial balance, as at a date or for a period (T-049 AC-17 to AC-23).
 *
 * `body` holds exactly one mode: `as_at` alone, or `from` and `to` together;
 * and optionally `branch_id` and `include_zero`. Any other key is
 * `unknown_field`. The body is a plain array and nothing of it is read before
 * the caller's permission is checked.
 */
final class GetTrialBalance
{
    /**
     * @param  array<array-key, mixed>  $body
     */
    public function __construct(
        public readonly array $body = [],
        public readonly ?string $actorId = null,
    ) {}
}
