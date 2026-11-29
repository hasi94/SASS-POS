<?php

declare(strict_types=1);

namespace Flexipos\Contracts\Finance;

/**
 * The kinds of financial account (docs/database.md section 6.10, T-042 AC-8,
 * D-5).
 *
 * All eight documented values are listed, in the documented order, so a
 * follow-up that supports another one adds no case here. Only the first three
 * are accepted by this task: {@see self::isSupported()} says which, and the
 * register refuses the others with `type_not_supported`.
 */
enum FinancialAccountType: string
{
    case CashDrawer = 'cash_drawer';
    case PettyCash = 'petty_cash';
    case Bank = 'bank';
    case CreditCard = 'credit_card';
    case Gateway = 'gateway';
    case Wallet = 'wallet';
    case ChequeClearing = 'cheque_clearing';
    case UndepositedFunds = 'undeposited_funds';

    /**
     * Whether this task accepts the type (AC-8, D-5).
     */
    public function isSupported(): bool
    {
        return match ($this) {
            self::CashDrawer, self::PettyCash, self::Bank => true,
            self::CreditCard, self::Gateway, self::Wallet, self::ChequeClearing, self::UndepositedFunds => false,
        };
    }

    /**
     * The subtype the mapped ledger account must carry, which is also an
     * `asset` account (AC-9). Null for a type that is not supported yet.
     */
    public function requiredSubtype(): ?AccountSubtype
    {
        return match ($this) {
            self::CashDrawer, self::PettyCash => AccountSubtype::Cash,
            self::Bank => AccountSubtype::Bank,
            self::CreditCard, self::Gateway, self::Wallet, self::ChequeClearing, self::UndepositedFunds => null,
        };
    }
}
