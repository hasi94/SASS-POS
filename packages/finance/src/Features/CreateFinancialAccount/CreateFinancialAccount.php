<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\CreateFinancialAccount;

/**
 * Register a financial account, optionally with an opening balance (T-042
 * AC-5 to AC-23).
 *
 * `body` is the decoded request: `code`, `name`, `type`, `account_id`,
 * `branch_id`, the bank details, `allow_negative`, `notes`, and the three
 * opening fields. Every value is validated by the handler in one fixed order;
 * a key the operation does not define is refused as an unknown field.
 */
final class CreateFinancialAccount
{
    /**
     * @param  array<array-key, mixed>  $body
     */
    public function __construct(
        public readonly array $body,
        public readonly ?string $actorId = null,
    ) {}
}
