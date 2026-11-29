<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\DeactivateFinancialAccount;

/**
 * Deactivate a financial account (T-042 AC-26).
 */
final class DeactivateFinancialAccount
{
    public function __construct(
        public readonly mixed $financialAccountId,
        public readonly ?string $actorId = null,
    ) {}
}
