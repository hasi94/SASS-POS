<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\GetTransfer;

/**
 * Read one transfer with both its movements (T-042 AC-67).
 *
 * `transferId` is `mixed` and validated by the handler.
 */
final class GetTransfer
{
    public function __construct(
        public readonly mixed $transferId,
        public readonly ?string $actorId = null,
    ) {}
}
