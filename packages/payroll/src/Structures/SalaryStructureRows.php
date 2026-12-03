<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Structures;

use Flexipos\Payroll\Support\PayrollLimits;
use Flexipos\Payroll\Support\TenantConnection;
use Illuminate\Database\Query\Builder;

/**
 * Reads of `salary_structures` (T-048 plan Ruling 6, step D1). The same rules as
 * `PayComponentRows`: a read outside a `*Unlocked` method chains a lock, and a
 * lock judges nothing.
 */
class SalaryStructureRows
{
    public function __construct(private readonly TenantConnection $tenant) {}

    public function byIdUnlocked(string $id): ?object
    {
        return $this->table()->where('id', $id)->first();
    }

    /**
     * The row with the count of assignment rows naming it (every revision, every employee), as one plain read.
     */
    public function byIdWithAssignmentCountUnlocked(string $id): ?object
    {
        return $this->table()
            ->select('salary_structures.*')
            ->selectRaw('(select count(*) from employee_salary_assignments a where a.salary_structure_id = salary_structures.id) as assignment_count')
            ->where('salary_structures.id', $id)
            ->first();
    }

    public function byIdForUpdate(string $id): ?object
    {
        return $this->table()->where('id', $id)->lockForUpdate()->first();
    }

    public function byIdShared(string $id): ?object
    {
        return $this->table()->where('id', $id)->sharedLock()->first();
    }

    public function byCodeUnlocked(string $code): ?object
    {
        return $this->table()->where('code', $code)->first();
    }

    /**
     * One page of live structures ordered `code, id`, a plain single statement; the caller asks for `size + 1`.
     *
     * @param  array{is_active?: bool, q?: string}  $filters
     * @param  array{code: string, id: string}|null  $cursor
     * @return list<object>
     */
    public function pageUnlocked(array $filters, int $size, ?array $cursor): array
    {
        $query = $this->table()->whereNull('deleted_at');

        if (array_key_exists('is_active', $filters)) {
            $query->where('is_active', $filters['is_active']);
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
        return $this->tenant->get()->table('salary_structures');
    }
}
