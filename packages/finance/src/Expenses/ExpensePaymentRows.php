<?php

declare(strict_types=1);

namespace Flexipos\Finance\Expenses;

use Flexipos\Finance\Support\TenantConnection;
use Illuminate\Database\Query\Builder;

/**
 * Every read of the `expense_payments` table (T-046 plan Rulings 9, 10 and 14).
 *
 * **A method's name states its lock mode.** `byIdForUpdate` is the one locking
 * read, for the write path: the reversal locks the payment row and the lost-race
 * answer of a payment reads it under lock. `byIdUnlocked` is the replay look-up
 * (outside the transaction, and again as the payment's first plain read inside
 * it, lesson 1), and `ofExpenseUnlocked` is what a view reads. A source scan (J1)
 * enforces that every terminal read outside a method named `*Unlocked` chains a
 * lock.
 *
 * Methods return rows as the query builder hands them back (`stdClass`). Reads
 * only: the one writer of this table is {@see ExpensePaymentWriter}.
 *
 * Not final, on purpose: a test replaces a read to make it miss while the
 * winner's row exists, because the stand-in has no second connection to race
 * with.
 */
class ExpensePaymentRows
{
    public function __construct(private readonly TenantConnection $tenant) {}

    // -- Locking reads: the write path ----------------------------------

    /**
     * The payment under `FOR UPDATE`.
     */
    public function byIdForUpdate(string $id): ?object
    {
        return $this->query()->where('id', $id)->lockForUpdate()->first();
    }

    // -- Plain reads ----------------------------------------------------

    /**
     * The payment row, or null.
     */
    public function byIdUnlocked(string $id): ?object
    {
        return $this->query()->where('id', $id)->first();
    }

    /**
     * The one payment of an expense, or null: `unique (expense_id)` keeps it to
     * at most one, ever (D-9).
     */
    public function ofExpenseUnlocked(string $expenseId): ?object
    {
        return $this->query()->where('expense_id', $expenseId)->first();
    }

    private function query(): Builder
    {
        return $this->tenant->get()->table('expense_payments');
    }
}
