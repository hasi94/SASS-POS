<?php

declare(strict_types=1);

namespace Flexipos\Finance\Expenses;

use Flexipos\Finance\Support\TenantConnection;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use LogicException;

/**
 * The only writer of `expenses` (T-046 AC-65, plan Ruling 13).
 *
 * Seven operations and no others: insert an expense, and the six flips of its
 * life, approve, reject, cancel, mark paid and mark reversed. There is no
 * delete, no soft delete and no other update (AC-65): an expense is never
 * edited. Each flip sets exactly its own columns plus `status` and
 * `updated_at`, and **carries the one status it may leave in the same
 * statement**, so it is a compare-and-set whose row count the caller checks: a
 * count of zero means the row was not in the status the caller read it in, and
 * the caller raises (AC-29). The guard is inside each method, not in a helper,
 * so a source scan can locate it by method (J1 rule b).
 *
 * **Every statement wraps a failure** ({@see ExpenseWriteFailed}): they bind the
 * description, the reference and the reasons, free text that is deliberately
 * not audited, and the framework's own error would carry it.
 *
 * Not final, on purpose: a test replaces a flip to lose the compare-and-set, or
 * an operation to fail it, because the stand-in has no second connection to
 * race with.
 */
class ExpenseWriter
{
    private const TABLE = 'expenses';

    public function __construct(private readonly TenantConnection $tenant) {}

    /**
     * One expense row.
     *
     * @param  array<string, mixed>  $row
     *
     * @throws UniqueConstraintViolationException a duplicate id, with no statement and no bindings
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
     * `submitted` to `approved`, recording the approver and the time.
     *
     * @throws ExpenseWriteFailed a database failure, with no statement and no bindings
     */
    public function approve(string $id, string $actorId, string $now): int
    {
        try {
            return $this->tenant->get()->table(self::TABLE)
                ->where('id', $id)
                ->where('status', ExpenseStatus::Submitted->value)
                ->update([
                    'status' => ExpenseStatus::Approved->value,
                    'approved_by' => $actorId,
                    'approved_at' => $now,
                    'updated_at' => $now,
                ]);
        } catch (QueryException $failure) {
            throw ExpenseWriteFailed::from($failure, self::TABLE, 'approve');
        }
    }

    /**
     * `submitted` to `rejected`, recording the rejecter, the time and the reason.
     *
     * @throws ExpenseWriteFailed a database failure, with no statement and no bindings
     */
    public function reject(string $id, string $actorId, string $reason, string $now): int
    {
        try {
            return $this->tenant->get()->table(self::TABLE)
                ->where('id', $id)
                ->where('status', ExpenseStatus::Submitted->value)
                ->update([
                    'status' => ExpenseStatus::Rejected->value,
                    'rejected_by' => $actorId,
                    'rejected_at' => $now,
                    'rejected_reason' => $reason,
                    'updated_at' => $now,
                ]);
        } catch (QueryException $failure) {
            throw ExpenseWriteFailed::from($failure, self::TABLE, 'reject');
        }
    }

    /**
     * `submitted` or `approved` to `cancelled`, recording the canceller, the
     * time and the reason. `$from` is the status the caller read the row in; it
     * is the one status the statement may leave.
     *
     * @throws LogicException when `$from` is not `submitted` or `approved`, before anything is built
     * @throws ExpenseWriteFailed a database failure, with no statement and no bindings
     */
    public function cancel(string $id, ExpenseStatus $from, string $actorId, string $reason, string $now): int
    {
        if (! $from->canBecome(ExpenseStatus::Cancelled)) {
            throw new LogicException("An expense in [{$from->value}] cannot be cancelled.");
        }

        try {
            return $this->tenant->get()->table(self::TABLE)
                ->where('id', $id)
                ->where('status', $from->value)
                ->update([
                    'status' => ExpenseStatus::Cancelled->value,
                    'cancelled_by' => $actorId,
                    'cancelled_at' => $now,
                    'cancel_reason' => $reason,
                    'updated_at' => $now,
                ]);
        } catch (QueryException $failure) {
            throw ExpenseWriteFailed::from($failure, self::TABLE, 'cancel');
        }
    }

    /**
     * `approved` to `paid`, recording the paying time (`posted_at`).
     *
     * @throws ExpenseWriteFailed a database failure, with no statement and no bindings
     */
    public function markPaid(string $id, string $now): int
    {
        try {
            return $this->tenant->get()->table(self::TABLE)
                ->where('id', $id)
                ->where('status', ExpenseStatus::Approved->value)
                ->update([
                    'status' => ExpenseStatus::Paid->value,
                    'posted_at' => $now,
                    'updated_at' => $now,
                ]);
        } catch (QueryException $failure) {
            throw ExpenseWriteFailed::from($failure, self::TABLE, 'mark_paid');
        }
    }

    /**
     * `paid` to `reversed`.
     *
     * @throws ExpenseWriteFailed a database failure, with no statement and no bindings
     */
    public function markReversed(string $id, string $now): int
    {
        try {
            return $this->tenant->get()->table(self::TABLE)
                ->where('id', $id)
                ->where('status', ExpenseStatus::Paid->value)
                ->update([
                    'status' => ExpenseStatus::Reversed->value,
                    'updated_at' => $now,
                ]);
        } catch (QueryException $failure) {
            throw ExpenseWriteFailed::from($failure, self::TABLE, 'mark_reversed');
        }
    }
}
