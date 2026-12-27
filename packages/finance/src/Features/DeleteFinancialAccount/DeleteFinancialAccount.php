<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\DeleteFinancialAccount;

/**
 * Soft-delete a financial account that has no history (T-042 AC-29).
 */
final class DeleteFinancialAccount
{
    public function __construct(
        public readonly mixed $financialAccountId,
        public readonly ?string $actorId = null,
    ) {}
}
