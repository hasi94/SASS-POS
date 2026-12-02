<?php

declare(strict_types=1);

namespace Flexipos\Finance\Expenses;

/**
 * The status of an expense (docs/database.md section 6.11, T-046 D-5, AC-23
 * to AC-29, AC-49, plan Ruling 3).
 *
 * An expense is recorded as `submitted`. The only transitions are
 * `submitted` to `approved`, `rejected` or `cancelled`; `approved` to `paid`
 * or `cancelled`; and `paid` to `reversed`. `rejected`, `cancelled` and
 * `reversed` are final. Compared with the documented enumeration, `draft`,
 * `pending_approval`, `posted` and `partially_paid` are not used and
 * `reversed` is added.
 *
 * A status only moves forward, which is why a decision may refuse a status
 * outside its transaction as well (T-046 D-35): nothing can make a refused
 * status acceptable later.
 */
enum ExpenseStatus: string
{
    case Submitted = 'submitted';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Paid = 'paid';
    case Cancelled = 'cancelled';
    case Reversed = 'reversed';

    /**
     * Whether an expense in this status may become `$to`: exactly the six
     * transitions of the lifecycle.
     */
    public function canBecome(self $to): bool
    {
        return match ($this) {
            self::Submitted => $to === self::Approved || $to === self::Rejected || $to === self::Cancelled,
            self::Approved => $to === self::Paid || $to === self::Cancelled,
            self::Paid => $to === self::Reversed,
            self::Rejected, self::Cancelled, self::Reversed => false,
        };
    }
}
