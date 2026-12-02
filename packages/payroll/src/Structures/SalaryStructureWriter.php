<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Structures;

use Flexipos\Payroll\Support\PayrollWriteFailed;
use Flexipos\Payroll\Support\TenantConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use LogicException;
use RuntimeException;

/**
 * The only class that writes `salary_structures` (T-048 AC-4, plan Ruling 8,
 * source rule (a)). Not final: tests subclass it to force a failure. Every
 * statement sits inside a `try` that replaces the framework's query exception
 * with `PayrollWriteFailed` (the bound description is salary-adjacent text).
 */
class SalaryStructureWriter
{
    private const UPDATABLE = ['name', 'description'];

    public function __construct(private readonly TenantConnection $tenant) {}

    /**
     * @param  array<string, mixed>  $row
     */
    public function insert(array $row): void
    {
        try {
            $this->table()->insert($row);
        } catch (QueryException $failure) {
            throw PayrollWriteFailed::from($failure, 'salary_structures', 'insert');
        }
    }

    /**
     * Change `name` and `description` of a live row and stamp `updated_at`.
     *
     * @param  array<string, mixed>  $changes  only `name` and `description`
     *
     * @throws LogicException on any other key, before any statement
     */
    public function update(string $id, array $changes, string $now): void
    {
        if ($changes === [] || array_diff(array_keys($changes), self::UPDATABLE) !== []) {
            throw new LogicException('A structure update may change name and description only.');
        }

        try {
            $changed = $this->table()->where('id', $id)->whereNull('deleted_at')->update([...$changes, 'updated_at' => $now]);
        } catch (QueryException $failure) {
            throw PayrollWriteFailed::from($failure, 'salary_structures', 'update');
        }

        $this->exactlyOne($changed);
    }

    /**
     * Stamp `updated_at` of a live row (a line replacement changed its lines). Accepts a report of 0 or 1 changed rows.
     */
    public function touch(string $id, string $now): void
    {
        try {
            $changed = $this->table()->where('id', $id)->whereNull('deleted_at')->update(['updated_at' => $now]);
        } catch (QueryException $failure) {
            throw PayrollWriteFailed::from($failure, 'salary_structures', 'touch');
        }

        // MySQL reports changed rows, so a timestamp equal to the stored one reports 0; the row is still the right one.
        if ($changed > 1) {
            throw new RuntimeException('A structure write changed an unexpected number of rows.');
        }
    }

    public function setActive(string $id, bool $active, string $now): void
    {
        try {
            $changed = $this->table()->where('id', $id)->whereNull('deleted_at')->where('is_active', ! $active)
                ->update(['is_active' => $active, 'updated_at' => $now]);
        } catch (QueryException $failure) {
            throw PayrollWriteFailed::from($failure, 'salary_structures', 'set_active');
        }

        $this->exactlyOne($changed);
    }

    public function softDelete(string $id, string $now): void
    {
        try {
            $changed = $this->table()->where('id', $id)->whereNull('deleted_at')->update(['deleted_at' => $now, 'updated_at' => $now]);
        } catch (QueryException $failure) {
            throw PayrollWriteFailed::from($failure, 'salary_structures', 'soft_delete');
        }

        $this->exactlyOne($changed);
    }

    private function exactlyOne(int $changed): void
    {
        if ($changed !== 1) {
            throw new RuntimeException('A structure write changed an unexpected number of rows.');
        }
    }

    private function table(): Builder
    {
        return $this->tenant->get()->table('salary_structures');
    }
}
