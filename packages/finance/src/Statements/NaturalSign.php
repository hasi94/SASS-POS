<?php

declare(strict_types=1);

namespace Flexipos\Finance\Statements;

use Brick\Math\BigDecimal;
use Flexipos\Contracts\Finance\AccountType;
use Flexipos\Contracts\Finance\NormalBalance;

/**
 * An account's figure in its natural direction (T-049 AC-12, D-6).
 *
 * Debit minus credit for an asset or an expense, credit minus debit for a
 * liability, an equity or a revenue account. **The account's own `type`
 * decides**: never its subtype, never the stored `normal_balance` label and
 * never the sign of the balance, so an account on the opposite side of its
 * type is returned negative and is never reclassified.
 */
final class NaturalSign
{
    private function __construct() {}

    public static function of(AccountType $type, BigDecimal $debit, BigDecimal $credit): BigDecimal
    {
        return match ($type->normalBalance()) {
            NormalBalance::Debit => $debit->minus($credit),
            NormalBalance::Credit => $credit->minus($debit),
        };
    }
}
