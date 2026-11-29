<?php

declare(strict_types=1);

namespace Flexipos\Finance\Cash;

/**
 * The status of a movement (docs/database.md section 6.10, T-042 AC-46,
 * AC-59, AC-65).
 *
 * This task writes `pending` and flips it to `cancelled` on a reversal.
 * `cleared` and `reconciled` belong to reconciliation (FP-290); they are
 * listed so a stored value always reads back, and a `reconciled` movement
 * refuses a reversal.
 */
enum BankTransactionStatus: string
{
    case Pending = 'pending';
    case Cleared = 'cleared';
    case Reconciled = 'reconciled';
    case Cancelled = 'cancelled';
}
