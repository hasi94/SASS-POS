<?php

declare(strict_types=1);

namespace Flexipos\Hr\Attendance\Rows;

use Flexipos\Hr\Attendance\Rules\ShiftInput;
use Flexipos\Hr\Attendance\Rules\ShiftTerms;
use Flexipos\Hr\Departments\DepartmentRows;
use Flexipos\Hr\Support\TenantConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Every read and write of the `shifts` table (T-041 plan Ruling 4, the
 * {@see DepartmentRows} construction).
 *
 * **A write handler never builds a query on `shifts` itself**: it calls a
 * method here, and the method's name states its lock mode. The `*ForUpdate` and
 * `*SharedLock` methods are the locking reads of the write path; the
 * `*Unlocked` ones are the only plain reads, and belong to the read slices and
 * to the day recompute, which reads the shift in force without waiting on a
 * shift writer. On the SQLite stand-in a lock compiles to nothing, so the
 * lock's presence is a source construction and its effect is `[ENGINE]`, NOT
 * VERIFIED while the engine hold stands.
 *
 * **Not final, on purpose**: a test replaces a read with a blind one to prove
 * the unique index on `code` catches what a racing pre-check misses.
 */
class ShiftRows
{
    public function __construct(private readonly TenantConnection $tenant) {}

    // -- Locking reads: the write path ----------------------------------

    /** The target of a write, live only, `FOR UPDATE`. */
    public function liveForUpdate(string $id): ?object
    {
        return $this->query()->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first();
    }

    /** A row of any liveness, `FOR UPDATE` (the audit `after` is what the database holds). */
    public function anyForUpdate(string $id): ?object
    {
        return $this->query()->where('id', $id)->lockForUpdate()->first();
    }

    /** A row of any liveness under a shared lock: the shift an assignment is about to point at. */
    public function anySharedLock(string $id): ?object
    {
        return $this->query()->where('id', $id)->sharedLock()->first();
    }

    /** The row holding a code, live or soft-deleted: a deleted shift keeps its code reserved. */
    public function byCodeSharedLock(string $code): ?object
    {
        return $this->query()->where('code', $code)->sharedLock()->first();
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
     * @param  array<string, mixed>  $changes
     */
    public function update(string $id, array $changes): void
    {
        $this->query()->where('id', $id)->update($changes);
    }

    // -- Plain reads: the read slices and the recompute ------------------

    public function liveByIdUnlocked(string $id): ?object
    {
        return $this->query()->where('id', $id)->whereNull('deleted_at')->first();
    }

    /** A row of any liveness, no lock: the shift an assignment names, read by the recompute. */
    public function anyByIdUnlocked(string $id): ?object
    {
        return $this->query()->where('id', $id)->first();
    }

    /**
     * One keyset page of live shifts, `ORDER BY code, id`, after the cursor
     * (AC-20). `$filters` are validated and in final form; the name is matched
     * case-insensitively with `%`, `_` and the escape character taken literally.
     *
     * @param  array<string, mixed>  $filters
     * @return list<object>
     */
    public function pageUnlocked(array $filters, int $limit, ?string $afterCode, ?string $afterId): array
    {
        $query = $this->query()->whereNull('deleted_at');

        foreach (['is_active', 'branch_id'] as $column) {
            if (array_key_exists($column, $filters)) {
                $query->where($column, $filters[$column]);
            }
        }

        if (isset($filters['name'])) {
            $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower((string) $filters['name'])).'%';
            $query->whereRaw("lower(name) like ? escape '!'", [$like]);
        }

        if ($afterCode !== null && $afterId !== null) {
            $query->where(static function (Builder $keyset) use ($afterCode, $afterId): void {
                $keyset->where('code', '>', $afterCode)
                    ->orWhere(static function (Builder $tie) use ($afterCode, $afterId): void {
                        $tie->where('code', $afterCode)->where('id', '>', $afterId);
                    });
            });
        }

        return array_values($query->orderBy('code')->orderBy('id')->limit($limit)->get()->all());
    }

    // -- Row to value ------------------------------------------------------

    /**
     * What a read returns for one shift (AC-20): the two hour thresholds as
     * two-decimal strings (the stored width is wider, D-41), every flag a bool.
     *
     * @return array{id: string, code: string, name: string, start_time: string, end_time: string, crosses_midnight: bool, break_minutes: int, grace_minutes: int, half_day_hours: string, full_day_hours: string, overtime_after_minutes: ?int, branch_id: ?string, is_active: bool}
     */
    public function present(object $row): array
    {
        /** @var object{id: string, code: string, name: string, start_time: string, end_time: string, crosses_midnight: int|bool, break_minutes: int|string, grace_minutes: int|string, half_day_hours: int|float|string, full_day_hours: int|float|string, overtime_after_minutes: int|string|null, branch_id: ?string, is_active: int|bool} $row */
        return [
            'id' => (string) $row->id,
            'code' => (string) $row->code,
            'name' => (string) $row->name,
            'start_time' => substr((string) $row->start_time, 0, 5),
            'end_time' => substr((string) $row->end_time, 0, 5),
            'crosses_midnight' => (bool) $row->crosses_midnight,
            'break_minutes' => (int) $row->break_minutes,
            'grace_minutes' => (int) $row->grace_minutes,
            'half_day_hours' => self::hours($row->half_day_hours),
            'full_day_hours' => self::hours($row->full_day_hours),
            'overtime_after_minutes' => $row->overtime_after_minutes === null ? null : (int) $row->overtime_after_minutes,
            'branch_id' => $row->branch_id === null ? null : (string) $row->branch_id,
            'is_active' => (bool) $row->is_active,
        ];
    }

    /**
     * What an audit row carries for a shift: the read's fields and whether it
     * is deleted. Nothing in it is free text a person typed, beyond the name.
     *
     * @return array<string, mixed>
     */
    public function auditShape(object $row): array
    {
        return $this->present($row) + ['deleted_at' => $row->deleted_at === null ? null : (string) $row->deleted_at];
    }

    /**
     * A stored shift as the validated input an update merges into.
     */
    public function inputOf(object $row): ShiftInput
    {
        $shape = $this->present($row);

        return new ShiftInput(
            $shape['code'],
            $shape['name'],
            $shape['start_time'],
            $shape['end_time'],
            $shape['crosses_midnight'],
            $shape['break_minutes'],
            $shape['grace_minutes'],
            $shape['half_day_hours'],
            $shape['full_day_hours'],
            $shape['overtime_after_minutes'],
            $shape['branch_id'],
        );
    }

    /**
     * The part of a stored shift the day figures read.
     */
    public function termsOf(object $row): ShiftTerms
    {
        $shape = $this->present($row);

        return new ShiftTerms(
            $shape['start_time'],
            $shape['end_time'],
            $shape['crosses_midnight'],
            $shape['break_minutes'],
            $shape['grace_minutes'],
            $shape['half_day_hours'],
            $shape['full_day_hours'],
            $shape['overtime_after_minutes'],
            $shape['id'],
        );
    }

    /**
     * Hours as the two-decimal string a request carries. The stand-in returns a
     * `DECIMAL(9,4)` as a number and an engine as `4.0000`; both read the same.
     */
    private static function hours(int|float|string $stored): string
    {
        return number_format((float) $stored, 2, '.', '');
    }

    private function query(): Builder
    {
        return $this->tenant->get()->table('shifts');
    }
}
