<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Rows;

use Flexipos\Hr\Support\TenantConnection;
use Illuminate\Database\Query\Builder;

/**
 * Every read and write of the `attendance_days` table (T-041 plan Ruling 4, the
 * {@see ShiftRows} construction).
 *
 * The method name states the lock mode. A day row is **derived**: the recompute
 * upserts it from the punches, and nothing a caller sends is stored as it came.
 * A day is read `FOR UPDATE` by the recompute, under the employee's exclusive
 * row lock, so two writers of one employee's day never interleave
 * (`[ENGINE]`, NOT VERIFIED on the stand-in).
 */
class DayRows
{
    public function __construct(private readonly TenantConnection $tenant) {}

    // -- Locking reads: the write path ----------------------------------

    /** The day row of one employee and date, `FOR UPDATE`: the recompute's own row. */
    public function forUpdate(string $employeeId, string $businessDate): ?object
    {
        return $this->query()
            ->where('employee_id', $employeeId)
            ->where('business_date', $businessDate)
            ->lockForUpdate()
            ->first();
    }

    /** A day row by id, `FOR UPDATE`. */
    public function byIdForUpdate(string $id): ?object
    {
        return $this->query()->where('id', $id)->lockForUpdate()->first();
    }

    /** How many day rows name this shift: the delete census (AC-19). */
    public function countForShiftSharedLock(string $shiftId): int
    {
        return (int) $this->query()->where('shift_id', $shiftId)->sharedLock()->count();
    }

    /**
     * The business dates of one employee's days that name a shift within an
     * inclusive date range: what an assignment delete is refused for (AC-25).
     *
     * @return list<string>
     */
    public function datesForShiftInRangeSharedLock(string $employeeId, string $shiftId, string $from, ?string $to): array
    {
        $query = $this->query()
            ->where('employee_id', $employeeId)
            ->where('shift_id', $shiftId)
            ->where('business_date', '>=', $from);

        if ($to !== null) {
            $query->where('business_date', '<=', $to);
        }

        return array_values(array_map(
            static fn (object $row): string => substr((string) $row->business_date, 0, 10),
            $query->orderBy('business_date')->sharedLock()->get()->all(),
        ));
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

    // -- Plain reads: the read slices --------------------------------------

    public function byIdUnlocked(string $id): ?object
    {
        return $this->query()->where('id', $id)->first();
    }

    public function forDateUnlocked(string $employeeId, string $businessDate): ?object
    {
        return $this->query()
            ->where('employee_id', $employeeId)
            ->where('business_date', $businessDate)
            ->first();
    }

    private function query(): Builder
    {
        return $this->tenant->get()->table('attendance_days');
    }
}
