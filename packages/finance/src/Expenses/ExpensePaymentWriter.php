<?php

declare(strict_types=1);

namespace Flexipos\Finance\Expenses;

use Flexipos\Finance\Support\TenantConnection;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * The only writer of `expense_payments` (T-046 AC-65, plan Ruling 13).
 *
 * Two operations and no others: insert a payment, and flip it to `cancelled`
 * with its reversal record. There is no delete, no soft delete and no other
 * update (AC-65). The flip sets exactly `status`, `reversal_entry_id`,
 * `reversal_date`, `reversal_reason`, `reversed_at`, `reversed_by` and
 * `updated_at`, and **carries `status = 'paid'` in the same statement**, so it
 * is a compare-and-set whose row count the caller checks. The guard is inside the
 * method, not in a helper, so a source scan can locate it by method (J1 rule b).
 *
 * **Both statements wrap a failure** ({@see ExpenseWriteFailed}): they bind the
 * reference and the reversal reason, free text that is deliberately not audited,
 * and the framework's own error would carry it.
 *
 * Not final, on purpose: a test replaces an operation to fail it, or to lose the
 * compare-and-set, because the stand-in has no second connection to race with.
 */
class ExpensePaymentWriter
{
    private const TABLE = 'expense_payments';

    public function __construct(private readonly TenantConnection $tenant) {}

    /**
     * One payment row.
     *
     * @param  array<string, mixed>  $row
     *
     * @throws UniqueConstraintViolationException a duplicate id, expense or movement, with no statement and no bindings
     * @throws ExpenseWriteFailed any other database failure, with no statement and no bindings
     */
    public function insert(array $row): void
    {
        try {
            $this->tenant->get()->table(self::TABLE)->insert($row);
        } catch (QueryException $failure) {
            throw ExpenseWriteFailed::from($failure, self::TABLE, 'insert');
        }
    }

    /**
     * `paid` to `cancelled`, recording the reversal. Returns the number of rows
     * changed: the caller expects exactly one.
     *
     * @throws ExpenseWriteFailed a database failure, with no statement and no bindings
     */
    public function markReversed(
        string $id,
        string $reversalEntryId,
        string $reversalDate,
        string $reason,
        string $actorId,
        string $now,
    ): int {
        try {
            return $this->tenant->get()->table(self::TABLE)
                ->where('id', $id)
                ->where('status', ExpensePaymentStatus::Paid->value)
                ->update([
                    'status' => ExpensePaymentStatus::Cancelled->value,
                    'reversal_entry_id' => $reversalEntryId,
                    'reversal_date' => $reversalDate,
                    'reversal_reason' => $reason,
                    'reversed_at' => $now,
                    'reversed_by' => $actorId,
                    'updated_at' => $now,
                ]);
        } catch (QueryException $failure) {
            throw ExpenseWriteFailed::from($failure, self::TABLE, 'mark_reversed');
        }
    }
}
