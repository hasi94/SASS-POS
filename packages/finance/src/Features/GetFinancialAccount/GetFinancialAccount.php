<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\GetFinancialAccount;

/**
 * Read one financial account with its balance (T-042 AC-32).
 *
 * `balanceAsOf` is the optional strict `Y-m-d` the balance is read up to and
 * including. Both values are `mixed` and validated by the handler.
 */
final class GetFinancialAccount
{
    public function __construct(
        public readonly mixed $financialAccountId,
        public readonly mixed $balanceAsOf = null,
        public readonly ?string $actorId = null,
    ) {}
}
