<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Components;

use Flexipos\Payroll\Support\PayrollWriteFailed;
use Flexipos\Payroll\Support\TenantConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use LogicException;
use RuntimeException;

/**
 * The only class that writes `pay_components` (T-048 AC-4, plan Ruling 8, source
 * rule (a)). Not final: tests subclass it to force a failure at one statement.
 *
 * Every statement sits inside a `try` whose catch replaces the framework's query
 * exception with `PayrollWriteFailed` (no SQL, no bindings, no previous
 * exception: the bound values are a code and a name, and in the sibling writers
 * amounts). A component is never hard-deleted: a delete is a mark.
 */
class PayComponentWriter
{
    private const UPDATABLE = ['name', 'kind', 'calculation', 'is_taxable'];

    public function __construct(private readonly TenantConnection $tenant) {}

    /**
     * @param  array<string, mixed>  $row
     */
    public function insert(array $row): void
    {
        try {
            $this->table()->insert($row);
        } catch (QueryException $failure) {
            throw PayrollWriteFailed::from($failure, 'pay_components', 'insert');
        }
    }

    /**
     * Change `name`, `kind`, `calculation` and `is_taxable` of a live row and stamp `updated_at`.
     *
     * @param  array<string, mixed>  $changes  only the four updatable keys
     *
     * @throws LogicException on any other key, before any statement
     * @throws RuntimeException when the row is not live
     */
    public function update(string $id, array $changes, string $now): void
    {
        if ($changes === [] || array_diff(array_keys($changes), self::UPDATABLE) !== []) {
            throw new LogicException('A component update may change name, kind, calculation and is_taxable only.');
        }

        try {
            $changed = $this->table()->where('id', $id)->whereNull('deleted_at')->update([...$changes, 'updated_at' => $now]);
        } catch (QueryException $failure) {
            throw PayrollWriteFailed::from($failure, 'pay_components', 'update');
        }

        $this->exactlyOne($changed);
    }

    /**
     * Flip `is_active` of a live row to `$active`, only when it differs.
     */
    public function setActive(string $id, bool $active, string $now): void
    {
        try {
            $changed = $this->table()->where('id', $id)->whereNull('deleted_at')->where('is_active', ! $active)
                ->update(['is_active' => $active, 'updated_at' => $now]);
        } catch (QueryException $failure) {
            throw PayrollWriteFailed::from($failure, 'pay_components', 'set_active');
        }

        $this->exactlyOne($changed);
    }

    /**
     * Mark a live row deleted. The code stays reserved; nothing else changes.
     */
    public function softDelete(string $id, string $now): void
    {
        try {
            $changed = $this->table()->where('id', $id)->whereNull('deleted_at')->update(['deleted_at' => $now, 'updated_at' => $now]);
        } catch (QueryException $failure) {
            throw PayrollWriteFailed::from($failure, 'pay_components', 'soft_delete');
        }

        $this->exactlyOne($changed);
    }

    private function exactlyOne(int $changed): void
    {
        if ($changed !== 1) {
            throw new RuntimeException('A component write changed an unexpected number of rows.');
        }
    }

    private function table(): Builder
    {
        return $this->tenant->get()->table('pay_components');
    }
}
