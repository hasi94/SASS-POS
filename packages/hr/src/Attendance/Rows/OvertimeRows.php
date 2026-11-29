<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Rows;

use Flexipos\Hr\Attendance\Support\OvertimeType;
use Flexipos\Hr\Support\TenantConnection;
use Illuminate\Database\Query\Builder;

/**
 * Every read and write of the `overtime_records` table (T-041 plan Ruling 4,
 * the {@see ShiftRows} construction).
 *
 * One row per (employee, business date, type) and only the type `normal` is
 * built, so a day's record is found by employee and date. The recompute reads
 * it `FOR UPDATE` after the day row, as the lock table of Ruling 4 orders.
 */
class OvertimeRows
{
    public function __construct(private readonly TenantConnection $tenant) {}

    // -- Locking reads: the write path ----------------------------------

    /** The day's overtime record, `FOR UPDATE`, whatever its status. */
    public function forDayForUpdate(string $employeeId, string $businessDate): ?object
    {
        return $this->query()
            ->where('employee_id', $employeeId)
            ->where('business_date', $businessDate)
            ->where('type', OvertimeType::Normal->value)
            ->lockForUpdate()
            ->first();
    }

    public function byIdForUpdate(string $id): ?object
    {
        return $this->query()->where('id', $id)->lockForUpdate()->first();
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

    public function forDayUnlocked(string $employeeId, string $businessDate): ?object
    {
        return $this->query()
            ->where('employee_id', $employeeId)
            ->where('business_date', $businessDate)
            ->where('type', OvertimeType::Normal->value)
            ->first();
    }

    private function query(): Builder
    {
        return $this->tenant->get()->table('overtime_records');
    }
}
