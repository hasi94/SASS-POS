<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Rows;

use Flexipos\Hr\Attendance\Support\CorrectionStatus;
use Flexipos\Hr\Support\TenantConnection;
use Illuminate\Database\Query\Builder;

/**
 * Every read and write of the `attendance_corrections` table (T-041 plan Ruling
 * 4, the {@see ShiftRows} construction).
 *
 * The method name states the lock mode: `*ForUpdate` and `*Shared` are the
 * locking reads of the write path, `*Unlocked` the only plain reads (the read
 * slices and the discovery read that finds a correction's employee before the
 * transaction opens). A correction is read `FOR UPDATE` after the employees'
 * rows are locked, so a decision and a second decision of one correction
 * serialise (`[ENGINE]`, NOT VERIFIED on the stand-in).
 *
 * A correction is never deleted (D-29); a decision is an update of its own row.
 */
class CorrectionRows
{
    public function __construct(private readonly TenantConnection $tenant) {}

    // -- Locking reads: the write path ----------------------------------

    /** A correction by id, `FOR UPDATE`: the row a decision, a cancel or an approval acts on. */
    public function byIdForUpdate(string $id): ?object
    {
        return $this->query()->where('id', $id)->lockForUpdate()->first();
    }

    /**
     * How many corrections are still pending for these employees on a business
     * date within an inclusive range: what blocks a payroll lock (AC-69).
     *
     * @param  list<string>  $employeeIds
     */
    public function countPendingInRangeShared(array $employeeIds, string $from, string $to): int
    {
        return (int) $this->query()
            ->whereIn('employee_id', $employeeIds)
            ->where('status', CorrectionStatus::Pending->value)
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

    // -- Plain reads: the read slices and the discovery read --------------

    /**
     * The row, no lock: the discovery read that finds a correction's employee
     * and branch so the employee's row can be locked first (neither changes).
     */
    public function byIdUnlocked(string $id): ?object
    {
        return $this->query()->where('id', $id)->first();
    }

    /**
     * Pending corrections of one employee on one business date, no lock: a
     * payroll readiness read.
     *
     * @param  list<string>  $employeeIds
     */
    public function countPendingInRangeUnlocked(array $employeeIds, string $from, string $to): int
    {
        return (int) $this->query()
            ->whereIn('employee_id', $employeeIds)
            ->where('status', CorrectionStatus::Pending->value)
            ->where('business_date', '>=', $from)
            ->where('business_date', '<=', $to)
            ->count();
    }

    /**
     * One keyset page, `ORDER BY requested_at, id`, after the cursor's
     * `[requested_at, id]` (AC-54).
     *
     * @param  array<string, mixed>  $filters  `employee_id`, `branch_id`, `status`, `from` and `to`, each validated
     * @param  list<string>|null  $after  the last row's requested_at (storage form) and id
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
            [$at, $id] = $after;

            $query->where(static function (Builder $keyset) use ($at, $id): void {
                $keyset->where('requested_at', '>', $at)
                    ->orWhere(static function (Builder $tie) use ($at, $id): void {
                        $tie->where('requested_at', $at)->where('id', '>', $id);
                    });
            });
        }

        return array_values($query->orderBy('requested_at')->orderBy('id')->limit($limit)->get()->all());
    }

    // -- Row to value ------------------------------------------------------

    /**
     * A correction as a read presents it: every column, the changes as stored.
     *
     * @return array<string, mixed>
     */
    public function present(object $row): array
    {
        $changes = json_decode((string) $row->changes, true);

        return [
            'id' => (string) $row->id,
            'employee_id' => (string) $row->employee_id,
            'branch_id' => (string) $row->branch_id,
            'business_date' => substr((string) $row->business_date, 0, 10),
            'reason' => (string) $row->reason,
            'changes' => is_array($changes) ? $changes : [],
            'status' => (string) $row->status,
            'requested_by' => (string) $row->requested_by,
            'requested_at' => (string) $row->requested_at,
            'decided_by' => $row->decided_by === null ? null : (string) $row->decided_by,
            'decided_at' => $row->decided_at === null ? null : (string) $row->decided_at,
            'decision_note' => $row->decision_note === null ? null : (string) $row->decision_note,
            'created_at' => (string) $row->created_at,
            'updated_at' => (string) $row->updated_at,
        ];
    }

    /**
     * What an audit row carries for a correction: ids, a date, a status and
     * counts, **never the reason, the decision note or the changes** (AC-73).
     *
     * @return array<string, mixed>
     */
    public function auditShape(object $row): array
    {
        $changes = json_decode((string) $row->changes, true);
        $items = is_array($changes) ? $changes : [];
        $adds = count(array_filter($items, static fn (mixed $item): bool => is_array($item) && ($item['op'] ?? null) === 'add'));

        return [
            'employee_id' => (string) $row->employee_id,
            'branch_id' => (string) $row->branch_id,
            'business_date' => substr((string) $row->business_date, 0, 10),
            'status' => (string) $row->status,
            'requested_by' => (string) $row->requested_by,
            'decided_by' => $row->decided_by === null ? null : (string) $row->decided_by,
            'add_count' => $adds,
            'void_count' => count($items) - $adds,
        ];
    }

    /** The business date of a stored row as `Y-m-d`. */
    public function dateOf(object $row): string
    {
        return substr((string) $row->business_date, 0, 10);
    }

    private function query(): Builder
    {
        return $this->tenant->get()->table('attendance_corrections');
    }
}
