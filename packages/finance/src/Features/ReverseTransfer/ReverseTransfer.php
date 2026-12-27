<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\ReverseTransfer;

/**
 * Reverse a posted transfer (T-042 AC-59 to AC-66).
 *
 * `body` is the decoded request: `transfer_id`, `reversal_date` and `reason`.
 * Every value is validated by the handler in one fixed order; a key the
 * operation does not define is refused as an unknown field.
 */
final class ReverseTransfer
{
    /**
     * @param  array<array-key, mixed>  $body
     */
    public function __construct(
        public readonly array $body,
        public readonly ?string $actorId = null,
    ) {}
}
