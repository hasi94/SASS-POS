<?php

declare(strict_types=1);

namespace Flexipos\Finance\Cash;

/**
 * The status a transfer reports, derived from its legs (T-042 Ruling 4, AC-46,
 * AC-59).
 *
 * A transfer has no table, so it has no status column: a `cancelled` leg means
 * the transfer was reversed, any other leg status means it stands.
 */
enum TransferStatus: string
{
    case Posted = 'posted';
    case Reversed = 'reversed';

    public static function fromLeg(BankTransactionStatus $leg): self
    {
        return $leg === BankTransactionStatus::Cancelled ? self::Reversed : self::Posted;
    }
}
