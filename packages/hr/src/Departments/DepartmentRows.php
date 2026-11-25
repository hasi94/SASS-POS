<?php

declare(strict_types=1);

namespace Flexipos\Hr\Departments;

use Flexipos\Hr\Support\TenantConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Every read and write of the `departments` table (T-038 plan Ruling 7, the
 * `AccountRows` construction).
 *
 * **A write handler never builds a query on `departments` itself and never
 * calls a terminal read on one**: it calls a method here, and the method's
 * name states its lock mode. The `*ForUpdate` and `*SharedLock` methods are
 * the locking reads of the write path; the `*Unlocked` ones are the only
 * plain reads and belong to the read slices. A decision therefore cannot
 * quietly rest on a stale snapshot under REPEATABLE READ. On the SQLite
 * stand-in a lock compiles to nothing, so the lock's presence is a source
 * construction and its effect is `[ENGINE]`, NOT VERIFIED while the engine
 * hold stands.
 *
 * **Not final, on purpose**: a test replaces a read with a blind one to
 * prove the unique index on `code` catches what a racing pre-check misses.
 */
class DepartmentRows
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

    /** A row of any liveness under a shared lock: a parent, or an ancestor of one. */
    public function anySharedLock(string $id): ?object
    {
        return $this->query()->where('id', $id)->sharedLock()->first();
    }

    /** The row holding a code, live or soft-deleted: a deleted department keeps its code reserved. */
    public function byCodeSharedLock(string $code): ?object
    {
        return $this->query()->where('code', $code)->sharedLock()->first();
    }

    /**
     * The names of the live departments under one parent (null: the top
     * level), `FOR UPDATE` so a concurrent create under it waits, excluding
     * one id (the row being renamed or moved).
     *
     * @return list<string>
     */
    public function siblingNamesForUpdate(?string $parentId, ?string $exceptId = null): array
    {
        $query = $this->query()->whereNull('deleted_at');

        $parentId === null ? $query->whereNull('parent_id') : $query->where('parent_id', $parentId);

        if ($exceptId !== null) {
            $query->where('id', '!=', $exceptId);
        }

        return array_values(array_map(
            static fn (object $row): string => (string) $row->name,
            $query->orderBy('id')->lockForUpdate()->get()->all(),
        ));
    }

    /**
     * How many live departments name this employee as head, under a shared
     * lock (the employee-delete census, D-35).
     */
    public function liveHeadCountSharedLock(string $employeeId): int
    {
        return (int) $this->query()->where('manager_employee_id', $employeeId)->whereNull('deleted_at')->sharedLock()->count();
    }

    /** Live children of a department. */
    public function liveChildCountSharedLock(string $id): int
    {
        return (int) $this->query()->where('parent_id', $id)->whereNull('deleted_at')->sharedLock()->count();
    }

    /**
     * Every department row, live and soft-deleted, `FOR UPDATE`, in id order:
     * the whole-table lock a move takes (plan Ruling 7, the finance re-parent
     * precedent). A move reads every descendant, and a concurrent child
     * create below one would otherwise slip past the depth check.
     *
     * @return list<object>
     */
    public function allForUpdate(): array
    {
        return array_values($this->query()->orderBy('id')->lockForUpdate()->get()->all());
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

    // -- Plain reads: the read slices only --------------------------------

    public function liveByIdUnlocked(string $id): ?object
    {
        return $this->query()->where('id', $id)->whereNull('deleted_at')->first();
    }

    public function liveChildCountUnlocked(string $id): int
    {
        return (int) $this->query()->where('parent_id', $id)->whereNull('deleted_at')->count();
    }

    /**
     * Every live department, in code order, in one statement (AC-27).
     *
     * @return list<object>
     */
    public function liveAllUnlocked(): array
    {
        return array_values($this->query()->whereNull('deleted_at')->orderBy('code')->orderBy('id')->get()->all());
    }

    /**
     * One keyset page of live departments, `ORDER BY code, id`, after the
     * cursor (AC-26). `$filters` are validated and in final form; the name is
     * matched case-insensitively with `%`, `_` and the escape character
     * taken literally.
     *
     * @param  array<string, mixed>  $filters
     * @return list<object>
     */
    public function pageUnlocked(array $filters, int $limit, ?string $afterCode, ?string $afterId): array
    {
        $query = $this->query()->whereNull('deleted_at');

        if (array_key_exists('parent_id', $filters)) {
            $filters['parent_id'] === null ? $query->whereNull('parent_id') : $query->where('parent_id', $filters['parent_id']);
        }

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
     * What a read returns for one department (AC-26): the head, branch and
     * parent are ids only (AC-54), and nothing else leaves the table.
     *
     * @return array{id: string, code: string, name: string, parent_id: ?string, manager_employee_id: ?string, branch_id: ?string, is_active: bool}
     */
    public function present(object $row): array
    {
        /** @var object{id: string, code: string, name: string, parent_id: ?string, manager_employee_id: ?string, branch_id: ?string, is_active: int|bool} $row */
        return [
            'id' => (string) $row->id,
            'code' => (string) $row->code,
            'name' => (string) $row->name,
            'parent_id' => $row->parent_id === null ? null : (string) $row->parent_id,
            'manager_employee_id' => $row->manager_employee_id === null ? null : (string) $row->manager_employee_id,
            'branch_id' => $row->branch_id === null ? null : (string) $row->branch_id,
            'is_active' => (bool) $row->is_active,
        ];
    }

    private function query(): Builder
    {
        return $this->tenant->get()->table('departments');
    }
}
