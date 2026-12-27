<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Rows;

use Flexipos\Hr\Attendance\Support\OvertimeStatus;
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

    /**
     * How many records are still pending for these employees on a business date
     * within an inclusive range: what blocks a payroll lock (AC-69).
     *
     * @param  list<string>  $employeeIds
     */
    public function countPendingInRangeShared(array $employeeIds, string $from, string $to): int
    {
        return (int) $this->query()
            ->whereIn('employee_id', $employeeIds)
            ->where('status', OvertimeStatus::Pending->value)
            ->where('business_date', '>=', $from)
            ->where('business_date', '<=', $to)
            ->sharedLock()
            ->count();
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

    /**
     * The **approved** records of one employee within an inclusive date range, keyed by business date: the only overtime payroll may pay (D-24).
     *
     * @return array<string, object>
     */
    public function approvedInRangeUnlocked(string $employeeId, string $from, string $to): array
    {
        $found = [];

        foreach ($this->query()
            ->where('employee_id', $employeeId)
            ->where('type', OvertimeType::Normal->value)
            ->where('status', OvertimeStatus::Approved->value)
            ->where('business_date', '>=', $from)
            ->where('business_date', '<=', $to)
            ->get() as $row) {
            $found[substr((string) $row->business_date, 0, 10)] = $row;
        }

        return $found;
    }

    public function forDayUnlocked(string $employeeId, string $businessDate): ?object
    {
        return $this->query()
            ->where('employee_id', $employeeId)
            ->where('business_date', $businessDate)
            ->where('type', OvertimeType::Normal->value)
            ->first();
    }

    /**
     * Whether any overtime record, of whatever type or status, names this day row.
     *
     * The foreign key `overtime_records.attendance_day_id` is on the day id and says nothing of the type, so the
     * question "may this day row be deleted" is asked by the id alone (T-045 AC-33, condition 5).
     */
    public function anyNamingDayUnlocked(string $dayId): bool
    {
        return $this->query()->where('attendance_day_id', $dayId)->exists();
    }

    /**
     * One keyset page, `ORDER BY business_date, id`, after the cursor's
     * `[business_date, id]` (AC-66).
     *
     * @param  array<string, mixed>  $filters  `employee_id`, `branch_id`, `status`, `from` and `to`, each validated
     * @param  list<string>|null  $after
     * @return list<object>
     */
    public function pageUnlocked(array $filters, int $limit, ?array $after): array
    {
        $query = $this->query();

        foreach (['employee_id', 'branch_id', 'status'] as $column) {
            if (isset($filters[$column])) {
                $query->where($column, $filters[$column]);
            }
        }

        if (isset($filters['from'])) {
            $query->where('business_date', '>=', $filters['from']);
        }

        if (isset($filters['to'])) {
            $query->where('business_date', '<=', $filters['to']);
        }

        if ($after !== null) {
            [$date, $id] = $after;

            $query->where(static function (Builder $keyset) use ($date, $id): void {
                $keyset->where('business_date', '>', $date)
                    ->orWhere(static function (Builder $tie) use ($date, $id): void {
                        $tie->where('business_date', $date)->where('id', '>', $id);
                    });
            });
        }

        return array_values($query->orderBy('business_date')->orderBy('id')->limit($limit)->get()->all());
    }

    // -- Row to value ------------------------------------------------------

    /**
     * An overtime record as a read presents it: every column, the multiplier as the four-decimal string it is stored as.
     *
     * @return array<string, mixed>
     */
    public function present(object $row): array
    {
        return [
            'id' => (string) $row->id,
            'employee_id' => (string) $row->employee_id,
            'business_date' => substr((string) $row->business_date, 0, 10),
            'attendance_day_id' => (string) $row->attendance_day_id,
            'branch_id' => (string) $row->branch_id,
            'minutes' => (int) $row->minutes,
            'rate_multiplier' => number_format((float) $row->rate_multiplier, 4, '.', ''),
            'type' => (string) $row->type,
            'status' => (string) $row->status,
            'approved_by' => $row->approved_by === null ? null : (string) $row->approved_by,
            'approved_at' => $row->approved_at === null ? null : (string) $row->approved_at,
            'rejected_by' => $row->rejected_by === null ? null : (string) $row->rejected_by,
            'rejected_at' => $row->rejected_at === null ? null : (string) $row->rejected_at,
            'decision_note' => $row->decision_note === null ? null : (string) $row->decision_note,
            'note' => $row->note === null ? null : (string) $row->note,
            'created_at' => (string) $row->created_at,
            'updated_at' => (string) $row->updated_at,
        ];
    }

    /**
     * What an audit row carries for a decision on an overtime record: ids, a
     * date, a status and the figures, **never a note** (AC-73, D-28).
     *
     * @return array<string, mixed>
     */
    public function auditShape(object $row): array
    {
        return [
            'employee_id' => (string) $row->employee_id,
            'business_date' => substr((string) $row->business_date, 0, 10),
            'status' => (string) $row->status,
            'minutes' => (int) $row->minutes,
            'rate_multiplier' => number_format((float) $row->rate_multiplier, 4, '.', ''),
            'approved_by' => $row->approved_by === null ? null : (string) $row->approved_by,
            'rejected_by' => $row->rejected_by === null ? null : (string) $row->rejected_by,
        ];
    }

    /** The business date of a stored row as `Y-m-d`. */
    public function dateOf(object $row): string
    {
        return substr((string) $row->business_date, 0, 10);
    }

    private function query(): Builder
    {
        return $this->tenant->get()->table('overtime_records');
    }
}
