<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Rows;

use Flexipos\Hr\Support\TenantConnection;
use Illuminate\Database\Query\Builder;

/**
 * Every read and write of the `leave_balances` table (T-044 plan Ruling 8,
 * AC-5, AC-20; the `TypeRows` construction).
 *
 * **A balance row is a derived summary**, rewritten from the ledger in the same
 * transaction as every entry, never accepted as input and never the input of a
 * decision. This class has an `insert` and an `update` and **no `delete`** (a
 * source rule proves it), and **only `LeaveLedger` calls them**, so the cache
 * and the ledger it summarises are written by one class. The method name states
 * the lock mode of every read.
 */
class BalanceRows
{
    public function __construct(private readonly TenantConnection $tenant) {}

    // -- Locking reads: the write path ----------------------------------

    /**
     * The row of one employee, leave type and year, `FOR UPDATE`, or null when
     * the first entry of the triple is about to create it. The employee's row
     * serialises the writers, not this read: a locking read over a row that does
     * not exist yet guards nothing (Ruling 4).
     */
    public function forUpdate(string $employeeId, string $typeId, int $year): ?object
    {
        return $this->query()
            ->where('employee_id', $employeeId)
            ->where('leave_type_id', $typeId)
            ->where('period_year', $year)
            ->lockForUpdate()
            ->first();
    }

    /** How many balance rows name a type, under a shared lock: what keeps a type's four fields and its deletion honest (AC-16, AC-18). */
    public function countByTypeShared(string $typeId): int
    {
        return (int) $this->query()->where('leave_type_id', $typeId)->sharedLock()->count();
    }

    // -- Writes ---------------------------------------------------------

    /**
     * @param  array<string, mixed>  $row
     */
    public function insert(array $row): void
    {
        $this->query()->insert($row);
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    public function update(string $id, array $changes): void
    {
        $this->query()->where('id', $id)->update($changes);
    }

    private function query(): Builder
    {
        return $this->tenant->get()->table('leave_balances');
    }
}
