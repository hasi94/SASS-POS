<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\GetProfitAndLoss;

/**
 * A profit and loss for a period, optionally beside another (T-049 AC-33 to AC-40).
 *
 * `body` holds `from` and `to` (both required), optionally `compare_from` and
 * `compare_to` (both or neither), `branch_id` and `include_zero`. Any other key
 * is `unknown_field`. The body is a plain array and nothing of it is read
 * before the caller's permission is checked.
 */
final class GetProfitAndLoss
{
    /**
     * @param  array<array-key, mixed>  $body
     */
    public function __construct(
        public readonly array $body = [],
        public readonly ?string $actorId = null,
    ) {}
}
