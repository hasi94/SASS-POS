<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Rows;

use Flexipos\Hr\Support\TenantConnection;
use Illuminate\Database\Query\Builder;
use LogicException;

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
    /** How many day ids one statement of a bulk stamp names. */
    private const UPDATE_CHUNK = 500;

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

    /** The day row of one employee and date under a shared lock: a writer that only needs to know whether the day is locked. */
    public function forDateShared(string $employeeId, string $businessDate): ?object
    {
        return $this->query()
            ->where('employee_id', $employeeId)
            ->where('business_date', $businessDate)
            ->sharedLock()
            ->first();
    }

    /** A day row by id under a shared lock: the day an overtime decision is about. */
    public function byIdShared(string $id): ?object
    {
        return $this->query()->where('id', $id)->sharedLock()->first();
    }

    /**
     * Every day row of one employee within an inclusive date range, `FOR
     * UPDATE`, in date order: the rebuild takes its employee's days as a set
     * before it recomputes any of them (Ruling 4).
     *
     * @return list<object>
     */
    public function inRangeForUpdate(string $employeeId, string $from, string $to): array
    {
        return array_values(
            $this->query()
                ->where('employee_id', $employeeId)
                ->where('business_date', '>=', $from)
                ->where('business_date', '<=', $to)
                ->orderBy('business_date')
                ->lockForUpdate()
                ->get()
                ->all(),
        );
    }

    /**
     * Every day row of these employees within an inclusive date range, `FOR
     * UPDATE`: the set a payroll lock stamps, taken after the employees' own
     * rows (Ruling 4).
     *
     * @param  list<string>  $employeeIds
     * @return list<object>
     */
    public function inRangeForEmployeesForUpdate(array $employeeIds, string $from, string $to): array
    {
        return array_values(
            $this->query()
                ->whereIn('employee_id', $employeeIds)
                ->where('business_date', '>=', $from)
                ->where('business_date', '<=', $to)
                ->orderBy('employee_id')
                ->orderBy('business_date')
                ->lockForUpdate()
                ->get()
                ->all(),
        );
    }

    /**
     * How many of these employees' day rows in range carry the stored review flag.
     *
     * @param  list<string>  $employeeIds
     */
    public function countNeedingReviewInRangeShared(array $employeeIds, string $from, string $to): int
    {
        return (int) $this->query()
            ->whereIn('employee_id', $employeeIds)
            ->where('business_date', '>=', $from)
            ->where('business_date', '<=', $to)
            ->where('needs_review', true)
            ->sharedLock()
            ->count();
    }

    /**
     * How many of these employees' day rows in range lie after a date: not yet
     * over in every timezone, so not final.
     *
     * @param  list<string>  $employeeIds
     */
    public function countAfterInRangeShared(array $employeeIds, string $from, string $to, string $after): int
    {
        return (int) $this->query()
            ->whereIn('employee_id', $employeeIds)
            ->where('business_date', '>=', $from)
            ->where('business_date', '<=', $to)
            ->where('business_date', '>', $after)
            ->sharedLock()
            ->count();
    }

    /**
     * The dates on which one employee has a day row within an inclusive range.
     *
     * @return list<string>
     */
    public function datesInRangeShared(string $employeeId, string $from, string $to): array
    {
        return array_values(array_map(
            static fn (object $row): string => substr((string) $row->business_date, 0, 10),
            $this->query()
                ->select('business_date')
                ->where('employee_id', $employeeId)
                ->where('business_date', '>=', $from)
                ->where('business_date', '<=', $to)
                ->orderBy('business_date')
                ->sharedLock()
                ->get()
                ->all(),
        ));
    }

    /**
     * The dates on which one employee has a day row **locked by payroll** within
     * an inclusive range, in date order, under a shared lock (T-044 plan Ruling
     * 2, AC-40). Served by the unique key `(employee_id, business_date)`.
     *
     * @return list<string>
     */
    public function lockedDatesInRangeShared(string $employeeId, string $from, string $to): array
    {
        return array_values(array_map(
            static fn (object $row): string => substr((string) $row->business_date, 0, 10),
            $this->query()
                ->select('business_date')
                ->where('employee_id', $employeeId)
                ->where('is_locked', true)
                ->where('business_date', '>=', $from)
                ->where('business_date', '<=', $to)
                ->orderBy('business_date')
                ->sharedLock()
                ->get()
                ->all(),
        ));
    }

    /**
     * The day rows of the given employees carrying a lock reference, `FOR UPDATE`:
     * what an unlock clears. Scoped to the employees whose rows the caller holds,
     * so a day stamped for another employee since the caller looked is left alone
     * (written without that employee's row held it would break Ruling 4).
     *
     * @param  list<string>  $employeeIds
     * @return list<object>
     */
    public function byReferenceForUpdate(string $reference, array $employeeIds): array
    {
        return array_values(
            $this->query()
                ->where('locked_ref', $reference)
                ->whereIn('employee_id', $employeeIds)
                ->orderBy('employee_id')
                ->orderBy('business_date')
                ->lockForUpdate()
                ->get()
                ->all(),
        );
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

    /**
     * Delete one day row that payroll has not locked (T-045 plan Ruling 4, AC-33,
     * D-10): the **only** deletion of a day row in HR, called by the refresh of a
     * leave decision under its five conditions and by nothing else. The lock flag
     * is part of the statement, so a day locked since it was read is never
     * removed; a statement that removes no row means the caller's picture of the
     * day was wrong, which is a defect, not a case to skip.
     *
     * @throws LogicException no unlocked row with this id was deleted
     */
    public function removeIfUnlocked(string $id): void
    {
        $deleted = $this->query()->where('id', $id)->where('is_locked', false)->delete();

        if ($deleted !== 1) {
            throw new LogicException('A day row to remove was not there, or is locked.');
        }
    }

    /**
     * Stamp day rows as locked under a reference (AC-69): `is_locked`, `locked_at`
     * and `locked_ref`, nothing else. The list is cut into pieces so a long range
     * never builds one oversized statement.
     *
     * @param  list<string>  $dayIds
     */
    public function markLocked(array $dayIds, string $reference, string $lockedAt): void
    {
        foreach (array_chunk($dayIds, self::UPDATE_CHUNK) as $chunk) {
            $this->query()->whereIn('id', $chunk)->update(['is_locked' => true, 'locked_at' => $lockedAt, 'locked_ref' => $reference]);
        }
    }

    /**
     * Clear the lock of day rows (AC-70): `is_locked` false, `locked_at` and `locked_ref` null.
     *
     * @param  list<string>  $dayIds
     */
    public function markUnlocked(array $dayIds): void
    {
        foreach (array_chunk($dayIds, self::UPDATE_CHUNK) as $chunk) {
            $this->query()->whereIn('id', $chunk)->update(['is_locked' => false, 'locked_at' => null, 'locked_ref' => null]);
        }
    }

    // -- Plain reads: the read slices --------------------------------------

    /**
     * Every day row of one employee within an inclusive date range, in date order: what the payroll contract reads.
     *
     * @return list<object>
     */
    public function inRangeUnlocked(string $employeeId, string $from, string $to): array
    {
        return array_values(
            $this->query()
                ->where('employee_id', $employeeId)
                ->where('business_date', '>=', $from)
                ->where('business_date', '<=', $to)
                ->orderBy('business_date')
                ->get()
                ->all(),
        );
    }

    /**
     * The employees with a day carrying a lock reference, in id order: the discovery read of an unlock.
     *
     * @return list<string>
     */
    public function employeesWithReferenceUnlocked(string $reference): array
    {
        return array_values(array_map(
            static fn (object $row): string => (string) $row->employee_id,
            $this->query()->select('employee_id')->distinct()->where('locked_ref', $reference)->orderBy('employee_id')->get()->all(),
        ));
    }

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

    /**
     * Only the id and the payroll-lock flag of one employee's day, no lock: what
     * the refresh of a leave decision reads before it writes (T-045 plan Ruling
     * 5, AC-37). It selects **nothing else** of the earlier row, so a day cannot
     * be derived from its own earlier figures, the link or the quantities.
     *
     * Sound only inside a transaction that already holds the employee's row
     * exclusively; a locking read of a key that may be absent would take a gap
     * lock on InnoDB (`[ENGINE]`, NOT VERIFIED on the stand-in).
     */
    public function lockStateOfDateUnlocked(string $employeeId, string $businessDate): ?object
    {
        return $this->query()
            ->select(['id', 'is_locked'])
            ->where('employee_id', $employeeId)
            ->where('business_date', $businessDate)
            ->first();
    }

    /**
     * One keyset page, `ORDER BY business_date, employee_id`, after the
     * cursor's `[business_date, employee_id]` (AC-66). The pair is the table's
     * unique key, so the order is total.
     *
     * @param  array<string, mixed>  $filters  `employee_id`, `status`, `from` and `to`, each validated
     * @param  list<string>|null  $after
     * @return list<object>
     */
    public function pageUnlocked(array $filters, int $limit, ?array $after): array
    {
        $query = $this->query();

        foreach (['employee_id', 'status'] as $column) {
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
            [$date, $employee] = $after;

            $query->where(static function (Builder $keyset) use ($date, $employee): void {
                $keyset->where('business_date', '>', $date)
                    ->orWhere(static function (Builder $tie) use ($date, $employee): void {
                        $tie->where('business_date', $date)->where('employee_id', '>', $employee);
                    });
            });
        }

        return array_values($query->orderBy('business_date')->orderBy('employee_id')->limit($limit)->get()->all());
    }

    /** The business date of a stored row as `Y-m-d`. */
    public function dateOf(object $row): string
    {
        return substr((string) $row->business_date, 0, 10);
    }

    private function query(): Builder
    {
        return $this->tenant->get()->table('attendance_days');
    }
}
