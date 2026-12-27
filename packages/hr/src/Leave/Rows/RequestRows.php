<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Rows;

use Flexipos\Hr\Leave\Support\LeaveDays;
use Flexipos\Hr\Leave\Support\LeaveWriteFailed;
use Flexipos\Hr\Leave\Support\RequestStatus;
use Flexipos\Hr\Support\TenantConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Every read and write of the `leave_requests` table (T-044 plan Ruling 4, the
 * `TypeRows` construction).
 *
 * The method name states the lock mode. **Every write binds free text** (the
 * `reason` of a request, the note of a decision or a cancellation), so both
 * writes are wrapped: a failed statement raises {@see LeaveWriteFailed}, which
 * carries the table, the operation, the SQLSTATE and the driver code and no
 * binding (lesson 7). A duplicate key still comes back as a
 * `UniqueConstraintViolationException`, with the statement withheld, so the
 * caller can tell a racing send of one request id from any other failure.
 *
 * **Not final, on purpose**: a test replaces a read with a blind one to prove
 * the unique key on the request id catches what a racing replay lookup misses.
 */
class RequestRows
{
    /** The characters of a `Y-m-d` date: what a DATE column is cut to, whichever way the engine renders it. */
    private const DATE_LENGTH = 10;

    public function __construct(private readonly TenantConnection $tenant) {}

    // -- A plain read that is sound only after the employee's lock --------

    /**
     * The employee's pending and approved requests whose range intersects an
     * inclusive range, no lock, in date order (AC-37, D-12): what the overlap
     * rule judges. `$exceptId` leaves one request out, so an approval compares a
     * request with the **others** (plan Q-4).
     *
     * **Call it only inside a transaction that has already locked the
     * employee's row** (Ruling 4, T-044 fix round W-1): every writer of the
     * employee's requests holds that row exclusively, so a plain read sees all
     * of their committed work and its snapshot starts here, after the lock. The
     * answer is usually empty and a request insert into the same index follows.
     * A *locking* read over an empty range takes a gap lock on InnoDB, and two
     * employees adjacent in the index each hold the same gap and block the
     * other's insert. The unique key on the request id remains the backstop for
     * a racing send of one id.
     *
     * @return list<object>
     */
    public function activeForEmployeeInRangeUnlocked(string $employeeId, string $from, string $to, ?string $exceptId = null): array
    {
        $query = $this->query()
            ->where('employee_id', $employeeId)
            ->whereIn('status', [RequestStatus::Pending->value, RequestStatus::Approved->value])
            ->where('from_date', '<=', $to)
            ->where('to_date', '>=', $from);

        if ($exceptId !== null) {
            $query->where('id', '!=', $exceptId);
        }

        return array_values($query->orderBy('from_date')->orderBy('id')->get()->all());
    }

    // -- Locking reads: the write path ----------------------------------

    /** A request by id, `FOR UPDATE`: the target of a decision, under the employee's row. */
    public function byIdForUpdate(string $id): ?object
    {
        return $this->query()->where('id', $id)->lockForUpdate()->first();
    }

    /**
     * A request by id under a shared lock: the request's own row read back after its insert, for the audit row. It is
     * for a row that exists. A re-check of an id that may be absent is `byIdUnlocked`: a locking read of a key that is
     * not there takes a gap lock (T-044 fix round W-1).
     */
    public function byIdShared(string $id): ?object
    {
        return $this->query()->where('id', $id)->sharedLock()->first();
    }

    /** How many requests name a type, under a shared lock: what keeps a type's four fields and its deletion honest (AC-16, AC-18). */
    public function countByTypeShared(string $typeId): int
    {
        return (int) $this->query()->where('leave_type_id', $typeId)->sharedLock()->count();
    }

    // -- Writes ---------------------------------------------------------

    /**
     * @param  array<string, mixed>  $row
     *
     * @throws UniqueConstraintViolationException the request id is already stored, with no statement and no bindings
     * @throws LeaveWriteFailed any other database failure, with no statement and no bindings
     */
    public function insert(array $row): void
    {
        try {
            $this->query()->insert($row);
        } catch (QueryException $failure) {
            throw LeaveWriteFailed::from($failure, 'leave_requests', 'insert');
        }
    }

    /**
     * @param  array<string, mixed>  $changes
     *
     * @throws LeaveWriteFailed a database failure, with no statement and no bindings
     */
    public function update(string $id, array $changes): void
    {
        try {
            $this->query()->where('id', $id)->update($changes);
        } catch (QueryException $failure) {
            throw LeaveWriteFailed::from($failure, 'leave_requests', 'update');
        }
    }

    // -- Plain reads: the discovery read and the read slices -------------

    /** A request by id, no lock: the one discovery read before a decision's transaction, and the replay lookup. */
    public function byIdUnlocked(string $id): ?object
    {
        return $this->query()->where('id', $id)->first();
    }

    /**
     * One keyset page of requests, `ORDER BY from_date, id`, after the cursor
     * (AC-45). `$filters` are validated and in final form; `from` and `to`
     * bound `from_date`, both ends inclusive. Nothing here joins a parent: a
     * request of a deleted employee or of an inactive type is still read.
     *
     * @param  array<string, mixed>  $filters  `employee_id`, `leave_type_id`, `branch_id`, `status`, `from`, `to`
     * @return list<object>
     */
    public function pageUnlocked(array $filters, int $limit, ?string $afterFromDate, ?string $afterId): array
    {
        $query = $this->query();

        foreach (['employee_id', 'leave_type_id', 'branch_id', 'status'] as $column) {
            if (array_key_exists($column, $filters)) {
                $query->where($column, $filters[$column]);
            }
        }

        if (array_key_exists('from', $filters)) {
            $query->where('from_date', '>=', $filters['from']);
        }

        if (array_key_exists('to', $filters)) {
            $query->where('from_date', '<=', $filters['to']);
        }

        if ($afterFromDate !== null && $afterId !== null) {
            $query->where(static function (Builder $keyset) use ($afterFromDate, $afterId): void {
                $keyset->where('from_date', '>', $afterFromDate)
                    ->orWhere(static function (Builder $tie) use ($afterFromDate, $afterId): void {
                        $tie->where('from_date', $afterFromDate)->where('id', '>', $afterId);
                    });
            });
        }

        return array_values($query->orderBy('from_date')->orderBy('id')->limit($limit)->get()->all());
    }

    /**
     * How many **pending** requests of these employees intersect an inclusive
     * range, no lock (AC-61): the payroll contract's readiness. A soft-deleted
     * employee's requests count: nothing here joins `employees`.
     *
     * @param  list<string>  $employeeIds
     */
    public function pendingCountInRangeUnlocked(array $employeeIds, string $from, string $to): int
    {
        return (int) $this->query()
            ->whereIn('employee_id', $employeeIds)
            ->where('status', RequestStatus::Pending->value)
            ->where('from_date', '<=', $to)
            ->where('to_date', '>=', $from)
            ->count();
    }

    /**
     * The employees with an **approved** request that intersects an inclusive
     * range, no lock, in id order (T-045 plan Ruling 8, AC-34, Q-12): the
     * discovery read of an attendance rebuild that names no employee. A superset
     * of the employees with a counted date in the range, and harmless. Nothing
     * here joins `employees`, so a soft-deleted employee's leave is found.
     * Served by the index on (`status`, `from_date`).
     *
     * @return list<string>
     */
    public function employeesWithApprovedInRangeUnlocked(string $from, string $to): array
    {
        return array_values(array_map(
            static fn (object $row): string => (string) $row->employee_id,
            $this->query()
                ->select('employee_id')
                ->distinct()
                ->where('status', RequestStatus::Approved->value)
                ->where('from_date', '<=', $to)
                ->where('to_date', '>=', $from)
                ->orderBy('employee_id')
                ->get()
                ->all(),
        ));
    }

    // -- Row to value ------------------------------------------------------

    /**
     * What the request reads return for one request (AC-45): every field of the
     * row a viewer may see, the days as a four-decimal string. The reason and
     * the notes are shown here, to holders of the view key; only audit rows
     * keep them out (AC-64).
     *
     * @return array<string, mixed>
     */
    public function present(object $row): array
    {
        /** @var object{id: string, employee_id: string, leave_type_id: string, branch_id: string, period_year: int|string, from_date: string, to_date: string, days: int|float|string, is_half_day: int|bool, half_day_period: ?string, reason: ?string, status: string, requested_by: string, decided_by: ?string, decided_at: ?string, decision_note: ?string, cancelled_by: ?string, cancelled_at: ?string, cancel_note: ?string, created_at: string} $row */
        return [
            'id' => (string) $row->id,
            'employee_id' => (string) $row->employee_id,
            'leave_type_id' => (string) $row->leave_type_id,
            'branch_id' => (string) $row->branch_id,
            'period_year' => (int) $row->period_year,
            'from_date' => $this->dateOf((string) $row->from_date),
            'to_date' => $this->dateOf((string) $row->to_date),
            'days' => LeaveDays::fromStored($row->days)->toStored(),
            'is_half_day' => (bool) $row->is_half_day,
            'half_day_period' => $row->half_day_period === null ? null : (string) $row->half_day_period,
            'reason' => $row->reason === null ? null : (string) $row->reason,
            'status' => (string) $row->status,
            'requested_by' => (string) $row->requested_by,
            'decided_by' => $row->decided_by === null ? null : (string) $row->decided_by,
            'decided_at' => $row->decided_at === null ? null : (string) $row->decided_at,
            'decision_note' => $row->decision_note === null ? null : (string) $row->decision_note,
            'cancelled_by' => $row->cancelled_by === null ? null : (string) $row->cancelled_by,
            'cancelled_at' => $row->cancelled_at === null ? null : (string) $row->cancelled_at,
            'cancel_note' => $row->cancel_note === null ? null : (string) $row->cancel_note,
            'created_at' => (string) $row->created_at,
        ];
    }

    /** The first date of a stored request as `Y-m-d`, whichever way the engine renders a DATE: a mapper, it reads no table. */
    public function fromDateOf(object $row): string
    {
        return $this->dateOf((string) $row->from_date);
    }

    /** The last date of a stored request as `Y-m-d`: a mapper, it reads no table. */
    public function toDateOf(object $row): string
    {
        return $this->dateOf((string) $row->to_date);
    }

    /**
     * What an audit row carries for a request: ids, dates, the days and the
     * status. **Never the `reason`, the decision note or the cancel note**: an
     * audit row is read by more people than the request is, and these are words
     * a person typed about why they are away (AC-63, AC-64).
     *
     * @return array<string, mixed>
     */
    public function auditShape(object $row): array
    {
        /** @var object{id: string, employee_id: string, leave_type_id: string, branch_id: string, period_year: int|string, from_date: string, to_date: string, days: int|float|string, is_half_day: int|bool, half_day_period: ?string, status: string, requested_by: string, decided_by: ?string, decided_at: ?string, cancelled_by: ?string, cancelled_at: ?string} $row */
        return [
            'id' => (string) $row->id,
            'employee_id' => (string) $row->employee_id,
            'leave_type_id' => (string) $row->leave_type_id,
            'branch_id' => (string) $row->branch_id,
            'period_year' => (int) $row->period_year,
            'from_date' => $this->dateOf((string) $row->from_date),
            'to_date' => $this->dateOf((string) $row->to_date),
            'days' => LeaveDays::fromStored($row->days)->toStored(),
            'is_half_day' => (bool) $row->is_half_day,
            'half_day_period' => $row->half_day_period === null ? null : (string) $row->half_day_period,
            'status' => (string) $row->status,
            'requested_by' => (string) $row->requested_by,
            'decided_by' => $row->decided_by === null ? null : (string) $row->decided_by,
            'decided_at' => $row->decided_at === null ? null : (string) $row->decided_at,
            'cancelled_by' => $row->cancelled_by === null ? null : (string) $row->cancelled_by,
            'cancelled_at' => $row->cancelled_at === null ? null : (string) $row->cancelled_at,
        ];
    }

    private function dateOf(string $stored): string
    {
        return substr($stored, 0, self::DATE_LENGTH);
    }

    private function query(): Builder
    {
        return $this->tenant->get()->table('leave_requests');
    }
}
