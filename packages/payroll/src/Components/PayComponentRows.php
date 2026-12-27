<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Components;

use Flexipos\Payroll\Support\PayrollLimits;
use Flexipos\Payroll\Support\TenantConnection;
use Illuminate\Database\Query\Builder;

/**
 * Reads of `pay_components` (T-048 plan Ruling 5, step D1).
 *
 * **Every terminal read outside a `*Unlocked` method chains a lock** (source
 * rule (j)): a read named `*Unlocked` is a plain read and is the only kind that
 * decides anything. A lock judges nothing (Ruling 9); the decision is the plain
 * read made after the last lock. Nothing here reads a money column, and no
 * method issues a locking read over a key that may be absent that a decision
 * rests on.
 */
class PayComponentRows
{
    public function __construct(private readonly TenantConnection $tenant) {}

    /**
     * The row by id, soft-deleted included, as a plain read.
     */
    public function byIdUnlocked(string $id): ?object
    {
        return $this->table()->where('id', $id)->first();
    }

    /**
     * The row by id under an exclusive lock: judges nothing (a component's own writers).
     */
    public function byIdForUpdate(string $id): ?object
    {
        return $this->table()->where('id', $id)->lockForUpdate()->first();
    }

    /**
     * The row by code, live or soft-deleted, as a plain read (a code is reserved by a deleted holder).
     */
    public function byCodeUnlocked(string $code): ?object
    {
        return $this->table()->where('code', $code)->first();
    }

    /**
     * Shared locks on the named components in ascending id order, one statement per id; judges nothing.
     *
     * @param  list<string>  $ids
     */
    public function lockSharedAscending(array $ids): void
    {
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_STRING);

        foreach ($ids as $id) {
            $this->table()->where('id', $id)->sharedLock()->first();
        }
    }

    /**
     * The named rows, soft-deleted included, keyed by id, as one plain read.
     *
     * @param  list<string>  $ids
     * @return array<string, object>
     */
    public function manyUnlocked(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $rows = [];

        foreach ($this->table()->whereIn('id', array_values(array_unique($ids)))->get() as $row) {
            $rows[(string) $row->id] = $row;
        }

        return $rows;
    }

    /**
     * One page of live components ordered `code, id`, a plain single statement; the caller asks for `size + 1`.
     *
     * @param  array{is_active?: bool, kind?: string, calculation?: string, q?: string}  $filters
     * @param  array{code: string, id: string}|null  $cursor
     * @return list<object>
     */
    public function pageUnlocked(array $filters, int $size, ?array $cursor): array
    {
        $query = $this->table()->whereNull('deleted_at');

        if (array_key_exists('is_active', $filters)) {
            $query->where('is_active', $filters['is_active']);
        }

        foreach (['kind', 'calculation'] as $column) {
            if (array_key_exists($column, $filters)) {
                $query->where($column, $filters[$column]);
            }
        }

        if (array_key_exists('q', $filters)) {
            $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], strtolower($filters['q'])).'%';
            $query->whereRaw("(lower(code) like ? escape '!' or lower(name) like ? escape '!')", [$like, $like]);
        }

        if ($cursor !== null) {
            $query->where(static function (Builder $nested) use ($cursor): void {
                $nested->where('code', '>', $cursor['code'])
                    ->orWhere(static function (Builder $tie) use ($cursor): void {
                        $tie->where('code', $cursor['code'])->where('id', '>', $cursor['id']);
                    });
            });
        }

        /** @var list<object> $rows */
        $rows = $query->orderBy('code')->orderBy('id')->limit(min($size, PayrollLimits::PAGE_MAX) + 1)->get()->all();

        return $rows;
    }

    private function table(): Builder
    {
        return $this->tenant->get()->table('pay_components');
    }
}
