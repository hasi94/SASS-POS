<?php

declare(strict_types=1);

namespace Flexipos\Finance\Cash;

use Brick\Math\BigDecimal;
use Flexipos\Contracts\Finance\FinancialAccountType;

/**
 * A create request after every pure check, ready for the locked ones (T-042
 * plan Ruling 10, AC-5 to AC-20).
 *
 * Every value is final: the code and the ids are folded to upper case, the
 * bank details are trimmed with blank as null and `iban` and `swift` upper-cased,
 * and the opening balance, when there is one, is a positive exact decimal with
 * its date and offset account. An opening balance of zero or none is `null`
 * here, and then the date and the offset are `null` too (AC-17).
 */
final readonly class FinancialAccountDraft
{
    public function __construct(
        public string $code,
        public string $name,
        public FinancialAccountType $type,
        public string $accountId,
        public ?string $branchId,
        public ?string $bankName,
        public ?string $bankBranchName,
        public ?string $accountNo,
        public ?string $iban,
        public ?string $swift,
        public bool $allowNegative,
        public ?string $notes,
        public ?BigDecimal $openingBalance,
        public ?string $openingDate,
        public ?string $openingOffsetAccountId,
    ) {}

    /**
     * Whether an opening entry is to be posted (AC-16).
     */
    public function hasOpening(): bool
    {
        return $this->openingBalance !== null;
    }
}
