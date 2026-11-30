<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Rows;

use Flexipos\Hr\Leave\Support\LeaveDays;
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

    // -- A plain read that is sound only after the employee's lock --------

    /**
     * The row of one employee, leave type and year, no lock, or null when the
     * first entry of the triple is about to create it. **Call it only inside a
     * transaction that has already locked the employee's row** (Ruling 4, T-044
     * fix round W-1): the employee's row serialises the writers, not this read. A
     * locking read over a row that does not exist yet guards nothing, and on
     * InnoDB it takes a gap lock: two employees adjacent in the index each hold
     * the same gap and block the other's insert. The unique key over (employee,
     * type, year) is the backstop.
     */
    public function ofTripleUnlocked(string $employeeId, string $typeId, int $year): ?object
    {
        return $this->query()
            ->where('employee_id', $employeeId)
            ->where('leave_type_id', $typeId)
            ->where('period_year', $year)
            ->first();
    }

    // -- Locking reads: the write path ----------------------------------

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

    // -- Plain reads: the read slices -------------------------------------

    /**
     * The balance rows of one employee, optionally for one type and one year, no
     * lock (AC-25). A triple with no row is not here: it is zero.
     *
     * @return list<object>
     */
    public function ofEmployeeUnlocked(string $employeeId, ?string $typeId, ?int $year): array
    {
        $query = $this->query()->where('employee_id', $employeeId);

        if ($typeId !== null) {
            $query->where('leave_type_id', $typeId);
        }

        if ($year !== null) {
            $query->where('period_year', $year);
        }

        return array_values($query->orderBy('id')->get()->all());
    }

    /**
     * What the balance read returns for one row (AC-25): the five figures as
     * four-decimal strings.
     *
     * @return array<string, mixed>
     */
    public function present(object $row): array
    {
        /** @var object{leave_type_id: string, period_year: int|string, entitled: int|float|string, adjusted: int|float|string, taken: int|float|string, pending: int|float|string, available: int|float|string} $row */
        return [
            'leave_type_id' => (string) $row->leave_type_id,
            'period_year' => (int) $row->period_year,
            'entitled' => LeaveDays::fromStored($row->entitled)->toStored(),
            'adjusted' => LeaveDays::fromStored($row->adjusted)->toStored(),
            'taken' => LeaveDays::fromStored($row->taken)->toStored(),
            'pending' => LeaveDays::fromStored($row->pending)->toStored(),
            'available' => LeaveDays::fromStored($row->available)->toStored(),
        ];
    }

    private function query(): Builder
    {
        return $this->tenant->get()->table('leave_balances');
    }
}
