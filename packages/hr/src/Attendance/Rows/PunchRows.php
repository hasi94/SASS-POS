<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Rows;

use Flexipos\Hr\Attendance\Rules\CorrectionChange;
use Flexipos\Hr\Attendance\Rules\CorrectionChanges;
use Flexipos\Hr\Attendance\Rules\CorrectionDay;
use Flexipos\Hr\Attendance\Rules\Punch;
use Flexipos\Hr\Attendance\Rules\WallClock;
use Flexipos\Hr\Attendance\Support\PunchSource;
use Flexipos\Hr\Attendance\Support\PunchType;
use Flexipos\Hr\Support\TenantConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use LogicException;

/**
 * Every read and write of `attendance_records`, and the read of
 * `attendance_record_voids` that decides which punches are effective (T-041
 * plan Ruling 4, the {@see ShiftRows} construction).
 *
 * **Append-only: this class has no update and no delete**, and its source is
 * scanned for either (AC-5). A punch is cancelled by a void row pointing at it,
 * which a correction writes; the void is never written here (a later step adds
 * that single insert). A punch is **effective** when it has no void row, so
 * every read that feeds a rule left-joins the voids and keeps the rows with no
 * match; the reads that count (the 50-punch limit, the unique key) deliberately
 * include voided punches.
 *
 * The method name states the lock mode: `*Shared` and `*ForUpdate` are the
 * locking reads of the write path (under the employee's exclusive row lock,
 * Ruling 4), `*Unlocked` the only plain reads. On the stand-in a lock compiles
 * to nothing; its presence is a source construction and its effect `[ENGINE]`,
 * NOT VERIFIED while the engine hold stands.
 */
class PunchRows
{
    /**
     * The most punches that can share one instant for one employee: one of each
     * type (the unique key). A neighbour read takes twice that, so the tie group
     * at the candidate's instant and the one just before it are both seen whole.
     */
    private const TIE_WINDOW = 2 * 4;

    public function __construct(private readonly TenantConnection $tenant) {}

    // -- Locking reads: the write path ----------------------------------

    /** One punch by id, voided or not, under a shared lock: the replay re-check inside the transaction. */
    public function byIdShared(string $id): ?object
    {
        return $this->query()->where('id', $id)->sharedLock()->first();
    }

    /** The punch holding the unique key (employee, type, instant), voided ones included. */
    public function byKeyShared(string $employeeId, PunchType $type, int $punchedAtMs): ?object
    {
        return $this->query()
            ->where('employee_id', $employeeId)
            ->where('type', $type->value)
            ->where('punched_at', WallClock::formatStorage($punchedAtMs))
            ->sharedLock()
            ->first();
    }

    /** How many punch rows the employee holds for a business date, voided ones included (the 50-punch limit, D-31). */
    public function countForDateShared(string $employeeId, string $businessDate): int
    {
        return (int) $this->query()
            ->where('employee_id', $employeeId)
            ->where('business_date', $businessDate)
            ->sharedLock()
            ->count();
    }

    /**
     * Every punch row of one employee and business date, voided ones included,
     * each with `voided_at` (null when effective) and `void_correction_id`.
     *
     * @return list<object>
     */
    public function forDateShared(string $employeeId, string $businessDate): array
    {
        return array_values(
            $this->withVoids()
                ->where('r.employee_id', $employeeId)
                ->where('r.business_date', $businessDate)
                ->orderBy('r.punched_at')
                ->orderBy('r.id')
                ->sharedLock()
                ->get()
                ->all(),
        );
    }

    /**
     * The same rows as {@see self::forDateShared()}, with **no lock**: what the
     * refresh of a leave decision reads (T-045 plan Ruling 5, AC-48).
     *
     * Sound only inside a transaction that already holds the employee's row
     * exclusively: every writer of the employee's punches holds it first, so a
     * plain read sees all of their committed work. A locking read of a date
     * that holds no punch would take a gap lock on InnoDB, and the refresh
     * reads up to 366 dates, most of them with no punch (`[ENGINE]`, NOT
     * VERIFIED on the stand-in).
     *
     * @return list<object>
     */
    public function forDateUnlocked(string $employeeId, string $businessDate): array
    {
        return array_values(
            $this->withVoids()
                ->where('r.employee_id', $employeeId)
                ->where('r.business_date', $businessDate)
                ->orderBy('r.punched_at')
                ->orderBy('r.id')
                ->get()
                ->all(),
        );
    }

    /**
     * One employee's business date as a correction judges it: every punch row
     * (voided and system ones included, for the unique key and the 50-row
     * limit), the effective ones, and the effective punches of **other** business
     * dates next to where the changes would put the date's first punch, whatever
     * those punches' dates say (the neighbours the sequence is judged against),
     * all read under shared locks.
     *
     * @param  list<CorrectionChange>  $changes
     */
    public function correctionDayShared(string $employeeId, string $businessDate, string $branchId, string $timezone, array $changes): CorrectionDay
    {
        $rows = $this->forDateShared($employeeId, $businessDate);

        $day = new CorrectionDay(
            $businessDate,
            $branchId,
            $timezone,
            $this->effectivePunches($rows),
            array_map($this->punchOf(...), $rows),
        );

        $first = CorrectionChanges::firstResulting($changes, $day);

        if ($first === null) {
            return $day;
        }

        return $day->withNeighbours(array_map($this->punchOf(...), [
            ...$this->effectiveOutsideDateAtOrBeforeShared($employeeId, $businessDate, $first->at),
            ...$this->effectiveOutsideDateAtOrAfterShared($employeeId, $businessDate, $first->at),
        ]));
    }

    /**
     * The effective punches of business dates other than one at or before an
     * instant, latest first, at most one tie window of them. The supporting index
     * is `(employee_id, punched_at)`.
     *
     * @return list<object>
     */
    public function effectiveOutsideDateAtOrBeforeShared(string $employeeId, string $businessDate, int $instantMs): array
    {
        return array_values(
            $this->withVoids()
                ->whereNull('v.record_id')
                ->where('r.employee_id', $employeeId)
                ->where('r.business_date', '<>', $businessDate)
                ->where('r.punched_at', '<=', WallClock::formatStorage($instantMs))
                ->orderByDesc('r.punched_at')
                ->limit(self::TIE_WINDOW)
                ->sharedLock()
                ->get()
                ->all(),
        );
    }

    /**
     * The effective punches of business dates other than one at or after an
     * instant, earliest first, at most one tie window of them.
     *
     * @return list<object>
     */
    public function effectiveOutsideDateAtOrAfterShared(string $employeeId, string $businessDate, int $instantMs): array
    {
        return array_values(
            $this->withVoids()
                ->whereNull('v.record_id')
                ->where('r.employee_id', $employeeId)
                ->where('r.business_date', '<>', $businessDate)
                ->where('r.punched_at', '>=', WallClock::formatStorage($instantMs))
                ->orderBy('r.punched_at')
                ->limit(self::TIE_WINDOW)
                ->sharedLock()
                ->get()
                ->all(),
        );
    }

    /**
     * The effective punches at or before an instant, latest first: at most one
     * tie window of them, which is all the predecessor of a candidate needs.
     *
     * @return list<object>
     */
    public function effectiveAtOrBeforeShared(string $employeeId, int $instantMs): array
    {
        return array_values(
            $this->withVoids()
                ->whereNull('v.record_id')
                ->where('r.employee_id', $employeeId)
                ->where('r.punched_at', '<=', WallClock::formatStorage($instantMs))
                ->orderByDesc('r.punched_at')
                ->limit(self::TIE_WINDOW)
                ->sharedLock()
                ->get()
                ->all(),
        );
    }

    /**
     * The effective punches at or after an instant, earliest first: at most one
     * tie window of them, which is all the successor of a candidate needs.
     *
     * @return list<object>
     */
    public function effectiveAtOrAfterShared(string $employeeId, int $instantMs): array
    {
        return array_values(
            $this->withVoids()
                ->whereNull('v.record_id')
                ->where('r.employee_id', $employeeId)
                ->where('r.punched_at', '>=', WallClock::formatStorage($instantMs))
                ->orderBy('r.punched_at')
                ->limit(self::TIE_WINDOW)
                ->sharedLock()
                ->get()
                ->all(),
        );
    }

    /**
     * The latest effective clock-in at or before an instant: the start of the
     * session a candidate would belong to. A clock-in sorts before every other
     * type at one instant, so "at or before" in time is "at or before" in sort order.
     */
    public function latestEffectiveClockInAtOrBeforeShared(string $employeeId, int $instantMs): ?object
    {
        return $this->withVoids()
            ->whereNull('v.record_id')
            ->where('r.employee_id', $employeeId)
            ->where('r.type', PunchType::ClockIn->value)
            ->where('r.punched_at', '<=', WallClock::formatStorage($instantMs))
            ->orderByDesc('r.punched_at')
            ->sharedLock()
            ->first();
    }

    // -- Writes ---------------------------------------------------------

    /**
     * @param  array<string, mixed>  $row
     *
     * @throws UniqueConstraintViolationException
     */
    public function insert(array $row): void
    {
        $this->query()->insert($row);
    }

    /**
     * **The one place a punch is cancelled**: a row of `attendance_record_voids`
     * pointing at it, written by an approved correction (AC-50). The punch row
     * itself is never touched, so this class still has no update and no delete.
     * The primary key on the punch id means a second void of one punch is
     * refused by the engine as well as by the correction's own checks (AC-52).
     */
    public function insertCancellation(string $recordId, string $correctionId, string $voidedBy, int $voidedAtMs): void
    {
        $this->tenant->get()->table('attendance_record_voids')->insert([
            'record_id' => $recordId,
            'correction_id' => $correctionId,
            'voided_by' => $voidedBy,
            'voided_at' => WallClock::formatStorage($voidedAtMs),
        ]);
    }

    /**
     * The business dates on which the employee holds a punch row, voided ones
     * included, within an inclusive range: the dates a rebuild recomputes.
     *
     * @return list<string>
     */
    public function businessDatesInRangeShared(string $employeeId, string $from, string $to): array
    {
        return array_values(array_map(
            static fn (object $row): string => substr((string) $row->business_date, 0, 10),
            $this->query()
                ->select('business_date')
                ->distinct()
                ->where('employee_id', $employeeId)
                ->where('business_date', '>=', $from)
                ->where('business_date', '<=', $to)
                ->orderBy('business_date')
                ->sharedLock()
                ->get()
                ->all(),
        ));
    }

    // -- Plain reads: the read slices and the replay lookup ---------------

    /**
     * The employees who hold a punch row on a business date within an inclusive
     * range, in id order: the set a rebuild with no employee named walks (AC-61).
     *
     * @return list<string>
     */
    public function employeesInRangeUnlocked(string $from, string $to): array
    {
        return array_values(array_map(
            static fn (object $row): string => (string) $row->employee_id,
            $this->query()
                ->select('employee_id')
                ->distinct()
                ->where('business_date', '>=', $from)
                ->where('business_date', '<=', $to)
                ->orderBy('employee_id')
                ->get()
                ->all(),
        ));
    }

    /** One punch by id, voided or not, no lock: the replay lookup before a transaction opens (Ruling 7). */
    public function byIdUnlocked(string $id): ?object
    {
        return $this->query()->where('id', $id)->first();
    }

    /**
     * The latest effective punches of one employee, latest first, at most one
     * tie window of them: what the clock state is read from.
     *
     * @return list<object>
     */
    public function latestEffectiveUnlocked(string $employeeId): array
    {
        return array_values(
            $this->withVoids()
                ->whereNull('v.record_id')
                ->where('r.employee_id', $employeeId)
                ->orderByDesc('r.punched_at')
                ->limit(self::TIE_WINDOW)
                ->get()
                ->all(),
        );
    }

    /** The latest effective clock-in of one employee: the start of the session a status read reports. */
    public function latestEffectiveClockInUnlocked(string $employeeId): ?object
    {
        return $this->withVoids()
            ->whereNull('v.record_id')
            ->where('r.employee_id', $employeeId)
            ->where('r.type', PunchType::ClockIn->value)
            ->orderByDesc('r.punched_at')
            ->first();
    }

    /**
     * One keyset page of an employee's punches over a business-date range, voided
     * ones included and flagged, ordered by instant, then the tie rank of AC-35,
     * then id; after the cursor's `[instant, rank, id]` (AC-42).
     *
     * @param  list<string>|null  $after  the last row's instant (storage form), tie rank and id, in that order
     * @return list<object>
     */
    public function pageUnlocked(string $employeeId, string $from, string $to, int $limit, ?array $after): array
    {
        $rank = $this->rankSql();

        $query = $this->withVoids()
            ->where('r.employee_id', $employeeId)
            ->where('r.business_date', '>=', $from)
            ->where('r.business_date', '<=', $to);

        if ($after !== null) {
            [$at, $tie, $id] = $after;

            $query->whereRaw(
                "(r.punched_at > ? or (r.punched_at = ? and ({$rank} > ? or ({$rank} = ? and r.id > ?))))",
                [$at, $at, (int) $tie, (int) $tie, $id],
            );
        }

        return array_values($query->orderBy('r.punched_at')->orderByRaw($rank)->orderBy('r.id')->limit($limit)->get()->all());
    }

    /**
     * Effective clock-ins with no effective clock-out at or after them: the open
     * sessions, ordered by instant then employee, after the cursor's `[instant, employee]`
     * (AC-53). A system close is a clock-out like any other.
     *
     * @param  list<string>|null  $after  the last row's instant (storage form) and employee id
     * @return list<object>
     */
    public function openSessionsUnlocked(?string $branchId, int $limit, ?array $after): array
    {
        $query = $this->withVoids()
            ->whereNull('v.record_id')
            ->where('r.type', PunchType::ClockIn->value)
            ->whereNotExists(static function (Builder $later): void {
                $later->selectRaw('1')
                    ->from('attendance_records as o')
                    ->leftJoin('attendance_record_voids as ov', 'ov.record_id', '=', 'o.id')
                    ->whereNull('ov.record_id')
                    ->whereColumn('o.employee_id', 'r.employee_id')
                    ->where('o.type', PunchType::ClockOut->value)
                    ->whereColumn('o.punched_at', '>=', 'r.punched_at');
            });

        if ($branchId !== null) {
            $query->where('r.branch_id', $branchId);
        }

        if ($after !== null) {
            [$at, $employee] = $after;

            $query->where(static function (Builder $keyset) use ($at, $employee): void {
                $keyset->where('r.punched_at', '>', $at)
                    ->orWhere(static function (Builder $tie) use ($at, $employee): void {
                        $tie->where('r.punched_at', $at)->where('r.employee_id', '>', $employee);
                    });
            });
        }

        return array_values($query->orderBy('r.punched_at')->orderBy('r.employee_id')->limit($limit)->get()->all());
    }

    // -- Row to value ------------------------------------------------------

    /** The tie rank of a stored punch, as the key a cursor carries. */
    public function rankOf(object $row): int
    {
        return PunchType::from((string) $row->type)->rank();
    }

    /** SQL for the tie rank of AC-35, built from the one place the ranks live. */
    private function rankSql(): string
    {
        $cases = '';

        foreach (PunchType::cases() as $type) {
            $cases .= " when '{$type->value}' then {$type->rank()}";
        }

        return "(case r.type{$cases} end)";
    }

    /**
     * A stored punch as the pure rules see it.
     *
     * @throws LogicException a row whose instant cannot be read
     */
    public function punchOf(object $row): Punch
    {
        $at = WallClock::parseStorage((string) $row->punched_at);

        if ($at === null) {
            throw new LogicException('A stored punch carries an instant the storage form does not describe.');
        }

        return new Punch(
            PunchType::from((string) $row->type),
            $at,
            (string) $row->branch_id,
            PunchSource::from((string) $row->source),
            (string) $row->id,
        );
    }

    /** The business date of a stored punch as `Y-m-d`. */
    public function dateOf(object $row): string
    {
        return substr((string) $row->business_date, 0, 10);
    }

    /**
     * The instant of a stored punch, in epoch milliseconds.
     *
     * @throws LogicException a row whose instant cannot be read
     */
    public function instantOf(object $row): int
    {
        return $this->punchOf($row)->at;
    }

    /**
     * The punches that are effective among these rows (those with no void), as pure punches.
     *
     * @param  list<object>  $rows  rows from a read that carries `voided_at`
     * @return list<Punch>
     */
    public function effectivePunches(array $rows): array
    {
        $punches = [];

        foreach ($rows as $row) {
            if ($row->voided_at === null) {
                $punches[] = $this->punchOf($row);
            }
        }

        return $punches;
    }

    private function query(): Builder
    {
        return $this->tenant->get()->table('attendance_records');
    }

    /**
     * The punch table joined to its void rows: `r` is the punch, `v` its void or
     * nothing. Every read of an effective punch keeps the rows where `v` is empty.
     */
    private function withVoids(): Builder
    {
        return $this->tenant->get()
            ->table('attendance_records as r')
            ->leftJoin('attendance_record_voids as v', 'v.record_id', '=', 'r.id')
            ->select('r.*', 'v.voided_at as voided_at', 'v.correction_id as void_correction_id');
    }
}
