<?php

declare(strict_types=1);

namespace Flexipos\Finance\Expenses;

use Flexipos\Finance\Support\TenantConnection;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use LogicException;

/**
 * The only writer of `expense_categories` (T-046 AC-65, plan Ruling 13).
 *
 * Four operations and no others: insert a category; change its name or its
 * account; switch it active or inactive; soft-delete it. There is no hard
 * delete and no other update (AC-65): the update takes `name`, `account_id` and
 * `updated_at` only, and refuses any other key with a {@see LogicException}
 * before a statement is built, so a handler can never smuggle the code, the
 * creator or the activation flag through it.
 *
 * Every update carries `deleted_at IS NULL`, so a soft-deleted category is never
 * changed, and the activation flip carries the flag it expects to find, so it is
 * a compare-and-set whose row count the caller checks (a count of zero means the
 * row was not in the state the caller read it in).
 *
 * **Every statement wraps a failure** ({@see ExpenseWriteFailed}): they bind the
 * name, free text that a person may use for anything (the create and update
 * handlers do audit it, AC-62), and the framework's own error would carry it
 * into the exception handler and the log.
 *
 * Not final, on purpose: a test replaces an operation to fail it, or to lose the
 * compare-and-set, because the stand-in has no second connection to race with.
 */
class ExpenseCategoryWriter
{
    private const TABLE = 'expense_categories';

    /** The columns an update may set, and no others. */
    private const UPDATABLE = ['name', 'account_id', 'updated_at'];

    public function __construct(private readonly TenantConnection $tenant) {}

    /**
     * One category row.
     *
     * @param  array<string, mixed>  $row
     *
     * @throws UniqueConstraintViolationException a duplicate id or code, with no statement and no bindings
     * @throws ExpenseWriteFailed any other database failure, with no statement and no bindings
     */
    public function insert(array $row): void
    {
        try {
            $this->tenant->get()->table(self::TABLE)->insert($row);
        } catch (QueryException $failure) {
            throw ExpenseWriteFailed::from($failure, self::TABLE, 'insert');
        }
    }

    /**
     * Change the name, the account, or both, of a live category. Returns the
     * number of rows changed: the caller expects exactly one.
     *
     * @param  array<string, string>  $changes  the columns to set, from `name` and `account_id`
     *
     * @throws LogicException for a key outside the allow-list, before anything is built
     * @throws ExpenseWriteFailed a database failure, with no statement and no bindings
     */
    public function update(string $id, array $changes, string $now): int
    {
        $set = $changes + ['updated_at' => $now];

        foreach (array_keys($set) as $column) {
            if (! in_array($column, self::UPDATABLE, true)) {
                throw new LogicException("The column [{$column}] of a category is not updatable.");
            }
        }

        try {
            return $this->tenant->get()->table(self::TABLE)
                ->where('id', $id)
                ->whereNull('deleted_at')
                ->update($set);
        } catch (QueryException $failure) {
            throw ExpenseWriteFailed::from($failure, self::TABLE, 'update');
        }
    }

    /**
     * Switch a live category to `$active`, only if it is the other way now.
     * Returns the number of rows changed: the caller expects exactly one.
     *
     * @throws ExpenseWriteFailed a database failure, with no statement and no bindings
     */
    public function setActive(string $id, bool $active, string $now): int
    {
        try {
            return $this->tenant->get()->table(self::TABLE)
                ->where('id', $id)
                ->whereNull('deleted_at')
                ->where('is_active', ! $active)
                ->update(['is_active' => $active, 'updated_at' => $now]);
        } catch (QueryException $failure) {
            throw ExpenseWriteFailed::from($failure, self::TABLE, 'set_active');
        }
    }

    /**
     * Soft-delete a live category: it sets `deleted_at` and `updated_at` and
     * nothing else. Returns the number of rows changed: the caller expects
     * exactly one.
     *
     * @throws ExpenseWriteFailed a database failure, with no statement and no bindings
     */
    public function softDelete(string $id, string $now): int
    {
        try {
            return $this->tenant->get()->table(self::TABLE)
                ->where('id', $id)
                ->whereNull('deleted_at')
                ->update(['deleted_at' => $now, 'updated_at' => $now]);
        } catch (QueryException $failure) {
            throw ExpenseWriteFailed::from($failure, self::TABLE, 'soft_delete');
        }
    }
}
