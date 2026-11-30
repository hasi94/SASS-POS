<?php

declare(strict_types=1);

namespace Flexipos\Hr\Leave\Rows;

use Flexipos\Hr\Leave\Support\LeaveDays;
use Flexipos\Hr\Leave\Support\LeaveWriteFailed;
use Flexipos\Hr\Leave\Support\LedgerKind;
use Flexipos\Hr\Support\TenantConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Every read and write of the `leave_ledger_entries` table (T-044 plan Ruling
 * 8, AC-5, AC-20; the `TypeRows` construction).
 *
 * **Append only**: this class has an `insert` and reads and no `update`, no
 * `delete`, no `upsert` (a source rule proves it). **Only `LeaveLedger` calls
 * `insert`** (the same rule), because the ledger and the balance row it
 * summarises are written by one class in one transaction. The method name
 * states the lock mode of every read.
 *
 * The insert binds the `note` of an adjustment, so it is wrapped: a failed
 * statement raises {@see LeaveWriteFailed} and carries no binding (lesson 7). A
 * duplicate key (a second entitlement for the triple, a second entry of one
 * kind for a request) still comes back as a `UniqueConstraintViolationException`
 * with the statement withheld.
 *
 * No statement here names `entitlement_marker`: the database writes it.
 */
class LedgerRows
{
    public function __construct(private readonly TenantConnection $tenant) {}

    // -- Plain reads that are sound only after the employee's lock --------

    /**
     * Every entry of one employee, leave type and year, no lock: what the
     * figures are derived from. **Call it only inside a transaction that has
     * already locked the employee's row** (Ruling 4, T-044 fix round W-1): every
     * writer of a triple holds that row exclusively, so a plain read sees all of
     * their committed work, and the read's snapshot starts here, after the lock.
     *
     * The answer may be empty, and it is followed by an insert into the same
     * index. A *locking* read over an empty range takes a gap lock, and two
     * employees adjacent in the index each hold the same gap and block the
     * other's insert: a deadlock on a first posting. A plain read takes none. The
     * unique keys over the entitlement marker and over a request's kinds remain
     * the backstop behind the employee's lock.
     *
     * @return list<array{kind: LedgerKind, halves: int}>
     */
    public function entriesOfTripleUnlocked(string $employeeId, string $typeId, int $year): array
    {
        return array_values(array_map(
            static fn (object $row): array => [
                'kind' => LedgerKind::from((string) $row->kind),
                'halves' => LeaveDays::fromStored($row->days)->halves,
            ],
            $this->query()
                ->select(['kind', 'days'])
                ->where('employee_id', $employeeId)
                ->where('leave_type_id', $typeId)
                ->where('period_year', $year)
                ->orderBy('created_at')
                ->orderBy('id')
                ->get()
                ->all(),
        ));
    }

    /**
     * Whether an entitlement already exists for the triple, no lock (the
     * application half of AC-4). **Call it only inside a transaction that has
     * already locked the employee's row**, for the reason given at
     * {@see self::entriesOfTripleUnlocked()}: the range is usually empty and an
     * insert into the same index follows. The unique key over the entitlement
     * marker is the backstop.
     */
    public function hasEntitlementUnlocked(string $employeeId, string $typeId, int $year): bool
    {
        return $this->query()
            ->where('employee_id', $employeeId)
            ->where('leave_type_id', $typeId)
            ->where('period_year', $year)
            ->where('kind', LedgerKind::Entitlement->value)
            ->exists();
    }

    // -- Locking reads: the write path ----------------------------------

    /**
     * The kinds of a request's own entries, under a shared lock: what decides
     * whether a decision writes anything (Ruling 8). It stays a locking read:
     * the range is the request's own entries, empty only for a type that keeps
     * no balance (and then nothing is inserted after it), and when it is not
     * empty the inserts that follow land beside the request's own entries, so
     * two decisions can wait on one another in request-id order but never in a
     * cycle.
     *
     * @return list<LedgerKind>
     */
    public function kindsOfRequestShared(string $requestId): array
    {
        return array_values(array_map(
            static fn (mixed $kind): LedgerKind => LedgerKind::from((string) $kind),
            $this->query()->where('request_id', $requestId)->orderBy('created_at')->orderBy('id')->sharedLock()->pluck('kind')->all(),
        ));
    }

    /**
     * Whether an entitlement exists for the triple, as a current read under a
     * shared lock: what a grant asks **after the database refused its insert** with
     * a unique violation, to tell a second entitlement from any other duplicate.
     * A plain read would answer from the transaction's older snapshot, which a
     * concurrent commit does not reach. The row the key matched exists, so the
     * lock is on a row and not on a gap; when none exists the caller rethrows at
     * once and the transaction ends.
     */
    public function hasEntitlementShared(string $employeeId, string $typeId, int $year): bool
    {
        return $this->query()
            ->where('employee_id', $employeeId)
            ->where('leave_type_id', $typeId)
            ->where('period_year', $year)
            ->where('kind', LedgerKind::Entitlement->value)
            ->sharedLock()
            ->exists();
    }

    /** How many entries name a type, under a shared lock: what keeps a type's four fields and its deletion honest (AC-16, AC-18). */
    public function countByTypeShared(string $typeId): int
    {
        return (int) $this->query()->where('leave_type_id', $typeId)->sharedLock()->count();
    }

    /** One entry by id under a shared lock: what a grant or an adjustment reads back to name in its audit row. */
    public function byIdShared(string $id): ?object
    {
        return $this->query()->where('id', $id)->sharedLock()->first();
    }

    // -- Writes ---------------------------------------------------------

    /**
     * @param  array<string, mixed>  $row
     *
     * @throws UniqueConstraintViolationException a second entitlement for the triple, or a second entry of a kind for a request, with no statement and no bindings
     * @throws LeaveWriteFailed any other database failure, with no statement and no bindings
     */
    public function insert(array $row): void
    {
        try {
            $this->query()->insert($row);
        } catch (QueryException $failure) {
            throw LeaveWriteFailed::from($failure, 'leave_ledger_entries', 'insert');
        }
    }

    // -- Plain reads: the read slices -------------------------------------

    /**
     * One keyset page of an employee's entries, `ORDER BY created_at, id`,
     * after the cursor (AC-26). `$filters` are validated and in final form.
     *
     * @param  array<string, mixed>  $filters  `leave_type_id`, `period_year`, `kind`
     * @return list<object>
     */
    public function pageUnlocked(string $employeeId, array $filters, int $limit, ?string $afterCreatedAt, ?string $afterId): array
    {
        $query = $this->query()->where('employee_id', $employeeId);

        foreach (['leave_type_id', 'period_year', 'kind'] as $column) {
            if (array_key_exists($column, $filters)) {
                $query->where($column, $filters[$column]);
            }
        }

        if ($afterCreatedAt !== null && $afterId !== null) {
            $query->where(static function (Builder $keyset) use ($afterCreatedAt, $afterId): void {
                $keyset->where('created_at', '>', $afterCreatedAt)
                    ->orWhere(static function (Builder $tie) use ($afterCreatedAt, $afterId): void {
                        $tie->where('created_at', $afterCreatedAt)->where('id', '>', $afterId);
                    });
            });
        }

        return array_values($query->orderBy('created_at')->orderBy('id')->limit($limit)->get()->all());
    }

    // -- Row to value ------------------------------------------------------

    /**
     * What the ledger list returns for one entry (AC-26): the note is shown to
     * a holder of the key, and the days are a four-decimal string.
     *
     * @return array<string, mixed>
     */
    public function present(object $row): array
    {
        /** @var object{id: string, leave_type_id: string, period_year: int|string, kind: string, days: int|float|string, request_id: ?string, note: ?string, created_by: string, created_at: string} $row */
        return [
            'id' => (string) $row->id,
            'leave_type_id' => (string) $row->leave_type_id,
            'period_year' => (int) $row->period_year,
            'kind' => (string) $row->kind,
            'days' => LeaveDays::fromStored($row->days)->toStored(),
            'request_id' => $row->request_id === null ? null : (string) $row->request_id,
            'note' => $row->note === null ? null : (string) $row->note,
            'created_by' => (string) $row->created_by,
            'created_at' => (string) $row->created_at,
        ];
    }

    /**
     * What an audit row carries for a ledger entry: ids, the year, the kind and
     * the days. **Never the `note`** (AC-23, AC-63, AC-64): it is words a person
     * typed about why a balance moved, and an audit row is read by more people
     * than the ledger is.
     *
     * @return array<string, mixed>
     */
    public function auditShape(object $row): array
    {
        /** @var object{id: string, employee_id: string, leave_type_id: string, period_year: int|string, kind: string, days: int|float|string, request_id: ?string, created_by: string} $row */
        return [
            'id' => (string) $row->id,
            'employee_id' => (string) $row->employee_id,
            'leave_type_id' => (string) $row->leave_type_id,
            'period_year' => (int) $row->period_year,
            'kind' => (string) $row->kind,
            'days' => LeaveDays::fromStored($row->days)->toStored(),
            'request_id' => $row->request_id === null ? null : (string) $row->request_id,
            'created_by' => (string) $row->created_by,
        ];
    }

    private function query(): Builder
    {
        return $this->tenant->get()->table('leave_ledger_entries');
    }
}
