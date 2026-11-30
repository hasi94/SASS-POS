<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\GetBankTransaction;

/**
 * Read one stored movement by its id (T-043 AC-51). The id is `mixed`: the
 * handler validates it, never a type declaration.
 */
final class GetBankTransaction
{
    public function __construct(
        public readonly mixed $bankTransactionId,
        public readonly ?string $actorId = null,
    ) {}
}
