<?php

declare(strict_types=1);

namespace Flexipos\Finance\Expenses;

/**
 * The status of an expense payment (docs/database.md section 6.11, T-046 D-9,
 * AC-37, AC-49).
 *
 * A payment is written `paid` and, when it is reversed, flipped to
 * `cancelled` with its reversal record. The documented `pending` and
 * `bounced` are not used. A cancelled payment is never revived: the expense is
 * final, and paying again means recording a new expense.
 */
enum ExpensePaymentStatus: string
{
    case Paid = 'paid';
    case Cancelled = 'cancelled';
}
