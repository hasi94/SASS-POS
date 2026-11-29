<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\ReactivateFinancialAccount;

/**
 * Reactivate an inactive financial account (T-042 AC-27).
 */
final class ReactivateFinancialAccount
{
    public function __construct(
        public readonly mixed $financialAccountId,
        public readonly ?string $actorId = null,
    ) {}
}
