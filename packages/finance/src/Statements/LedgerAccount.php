<?php

declare(strict_types=1);

namespace Flexipos\Finance\Statements;

use Flexipos\Contracts\Finance\AccountType;

/**
 * The account a general ledger is for (T-049 AC-26, D-37).
 *
 * `normal_balance` is **derived from the account's type**, not read from the
 * stored label, so the label and the sign the ledger uses can never disagree
 * even on a corrupt row.
 */
final readonly class LedgerAccount
{
    public function __construct(
        public string $accountId,
        public string $code,
        public string $name,
        public AccountType $type,
        public ?string $subtype,
        public bool $isActive,
        public bool $deleted,
    ) {}

    public static function of(ChartAccount $account): self
    {
        return new self($account->id, $account->code, $account->name, $account->type, $account->subtype, $account->isActive, $account->deleted);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'account_id' => $this->accountId,
            'code' => $this->code,
            'name' => $this->name,
            'type' => $this->type->value,
            'subtype' => $this->subtype,
            'normal_balance' => $this->type->normalBalance()->value,
            'is_active' => $this->isActive,
            'deleted' => $this->deleted,
        ];
    }
}
