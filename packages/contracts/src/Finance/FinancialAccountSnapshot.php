<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Finance;

use InvalidArgumentException;

/**
 * An immutable view of one financial account, as another module may see it
 * (T-042 AC-1).
 *
 * **No bank detail of any kind**: no bank name, account number, IBAN or SWIFT
 * code is carried, so a module that reads a snapshot can never leak one. The
 * balance is not a property either: it is read, at a date, through
 * {@see FinancialAccounts::balance()}.
 *
 * **Shape only**: the id must be a ULID (folded to upper case). Whether the
 * ledger account still suits the type is the register's business on the way
 * in, not this constructor's.
 */
final readonly class FinancialAccountSnapshot
{
    public string $id;

    public function __construct(
        string $id,
        public string $code,
        public string $name,
        public FinancialAccountType $type,
        public string $ledgerAccountId,
        public ?string $branchId,
        public bool $isActive,
        public bool $allowNegative,
    ) {
        if (preg_match('/\A[0-9A-Za-z]{26}\z/', $id) !== 1) {
            throw new InvalidArgumentException('[id] is not a 26-character ULID.');
        }

        $this->id = strtoupper($id);
    }
}
