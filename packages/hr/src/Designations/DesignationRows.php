<?php

declare(strict_types=1);

namespace Flexipos\Hr\Designations;

use Flexipos\Hr\Departments\DepartmentRows;
use Flexipos\Hr\Support\TenantConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Every read and write of the `designations` table (T-038 plan Ruling 7;
 * the {@see DepartmentRows} construction: the method
 * name states the lock mode, and write handlers call nothing else).
 *
 * Not final, on purpose: a test replaces a read with a blind one to prove the
 * unique index on `code` catches what a racing pre-check misses.
 */
class DesignationRows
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

    /** A row of any liveness under a shared lock: the designation a profile is about to hold. */
    public function anySharedLock(string $id): ?object
    {
        return $this->query()->where('id', $id)->sharedLock()->first();
    }

    /** The row holding a code, live or soft-deleted: a deleted designation keeps its code reserved. */
    public function byCodeSharedLock(string $code): ?object
    {
        return $this->query()->where('code', $code)->sharedLock()->first();
    }

    /**
     * The names of the live designations of one department group (null is a
     * group of its own), `FOR UPDATE`, excluding one id.
     *
     * @return list<string>
     */
    public function groupNamesForUpdate(?string $departmentId, ?string $exceptId = null): array
    {
        $query = $this->query()->whereNull('deleted_at');

        $departmentId === null ? $query->whereNull('department_id') : $query->where('department_id', $departmentId);

        if ($exceptId !== null) {
            $query->where('id', '!=', $exceptId);
        }

        return array_values(array_map(
            static fn (object $row): string => (string) $row->name,
            $query->orderBy('id')->lockForUpdate()->get()->all(),
        ));
    }

    /** Live designations that name a department (a department delete is refused while any exists). */
    public function liveCountInDepartmentSharedLock(string $departmentId): int
    {
        return (int) $this->query()->where('department_id', $departmentId)->whereNull('deleted_at')->sharedLock()->count();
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

    /**
     * One keyset page of live designations, `ORDER BY code, id` (AC-38).
     *
     * @param  array<string, mixed>  $filters
     * @return list<object>
     */
    public function pageUnlocked(array $filters, int $limit, ?string $afterCode, ?string $afterId): array
    {
        $query = $this->query()->whereNull('deleted_at');

        if (array_key_exists('department_id', $filters)) {
            $filters['department_id'] === null ? $query->whereNull('department_id') : $query->where('department_id', $filters['department_id']);
        }

        foreach (['is_active', 'level'] as $column) {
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
     * What a read returns for one designation (AC-38).
     *
     * @return array{id: string, code: string, name: string, department_id: ?string, level: int, is_active: bool}
     */
    public function present(object $row): array
    {
        /** @var object{id: string, code: string, name: string, department_id: ?string, level: int|string, is_active: int|bool} $row */
        return [
            'id' => (string) $row->id,
            'code' => (string) $row->code,
            'name' => (string) $row->name,
            'department_id' => $row->department_id === null ? null : (string) $row->department_id,
            'level' => (int) $row->level,
            'is_active' => (bool) $row->is_active,
        ];
    }

    private function query(): Builder
    {
        return $this->tenant->get()->table('designations');
    }
}
