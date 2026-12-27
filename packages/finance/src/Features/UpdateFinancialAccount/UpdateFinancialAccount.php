<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\UpdateFinancialAccount;

/**
 * Change a financial account's name, notes, `allow_negative` or bank details
 * (T-042 AC-24, AC-25).
 *
 * `body` names only the fields to change. A field that never changes after
 * creation (`code`, `type`, `account_id`, `branch_id`) is refused, and so is
 * any key the operation does not define.
 */
final class UpdateFinancialAccount
{
    /**
     * @param  array<array-key, mixed>  $body
     */
    public function __construct(
        public readonly mixed $financialAccountId,
        public readonly array $body,
        public readonly ?string $actorId = null,
    ) {}
}
