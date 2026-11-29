<?php

declare(strict_types=1);

namespace Flexipos\Finance\Cash;

/**
 * The movement types this task writes (T-042 AC-46, D-11).
 *
 * The documented table also names deposits, withdrawals and the rest; each is
 * added by the task that writes it, so no case here is unused.
 */
enum BankTransactionType: string
{
    /** The leg on the source: a negative amount. */
    case TransferOut = 'transfer_out';

    /** The leg on the destination: a positive amount. */
    case TransferIn = 'transfer_in';

    /**
     * The other leg of a transfer.
     */
    public function other(): self
    {
        return match ($this) {
            self::TransferOut => self::TransferIn,
            self::TransferIn => self::TransferOut,
        };
    }
}
