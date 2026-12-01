<?php

declare(strict_types=1);

namespace Flexipos\Finance\Expenses;

use Flexipos\Finance\Support\TenantConnection;
use Illuminate\Database\Query\Builder;

/**
 * Every read of the `expenses` table (T-046 plan Rulings 5 to 9 and 14).
 *
 * **A method's name states its lock mode.** `byIdForUpdate` is the one locking
 * read, for the write path (a decision, a payment and a payment reversal lock the
 * expense row and judge on it). Every other method is a plain read:
 * `byIdUnlocked` for the replay look-ups and the read slices, `withCodeUnlocked`
 * and `payPeekUnlocked` for the views and the one peek a payment makes before
 * its transaction opens (the category's account cannot change while an expense
 * names it, AC-6, so the peeked account is the locked one),
 * `countOfCategoryUnlocked` for the category guards (a plain read made after
 * the category's row lock sees every recording that committed while it waited:
 * a recording holds the category shared until it commits, Ruling 5), and
 * `pageUnlocked` for the list. A source scan (J1) enforces that every terminal
 * read outside a method named `*Unlocked` chains a lock.
 *
 * Methods return rows as the query builder hands them back (`stdClass`). Reads
 * only: the one writer of this table is {@see ExpenseWriter}.
 *
 * Not final, on purpose: a test replaces a read to make it miss, or to move a
 * row between the plain read and the lock, because the stand-in has no second
 * connection to race with.
 */
class ExpenseRows
{
    public function __construct(private readonly TenantConnection $tenant) {}

    // -- Locking reads: the write path ----------------------------------

    /**
     * The expense under `FOR UPDATE`: what a decision, a payment and a payment
     * reversal judge their status on.
     */
    public function byIdForUpdate(string $id): ?object
    {
        return $this->query()->where('id', $id)->lockForUpdate()->first();
    }

    // -- Plain reads ----------------------------------------------------

    /**
     * The expense row, or null.
     */
    public function byIdUnlocked(string $id): ?object
    {
        return $this->query()->where('id', $id)->first();
    }

    /**
     * The expense row with its category's code as `category_code`, or null: what
     * a view is built from.
     */
    public function withCodeUnlocked(string $id): ?object
    {
        return $this->joined()->where('expenses.id', $id)->first();
    }

    /**
     * What a payment needs to know before its transaction opens, in one
     * statement: the expense's category id and code and that category's account
     * id, as `{category_id, category_code, account_id}`, or null when the
     * expense does not exist (AC-44).
     */
    public function payPeekUnlocked(string $id): ?object
    {
        return $this->tenant->get()->table('expenses')
            ->join('expense_categories', 'expense_categories.id', '=', 'expenses.category_id')
            ->where('expenses.id', $id)
            ->first(['expenses.category_id as category_id', 'expense_categories.code as category_code', 'expense_categories.account_id as account_id']);
    }

    /**
     * How many expenses of any status name the category (AC-6, AC-8). A plain
     * read: it is made after the category's row lock, so it sees every recording
     * that committed while the lock was awaited.
     */
    public function countOfCategoryUnlocked(string $categoryId): int
    {
        return $this->query()->where('category_id', $categoryId)->count();
    }

    /**
     * One keyset page of expenses, newest first: `expense_date` descending then
     * `id` descending (AC-55). One statement for the page, not one per row: the
     * category's code and the payment's id come from a join and a left join.
     * `$limit` is the page size plus one. The filters arrive validated and in
     * final form (`from` and `to` strict dates, ids folded to upper case, the
     * status an exact value); the cursor is both parts or neither.
     *
     * @param  array{from?: string, to?: string, status?: string, category_id?: string, branch_id?: string, recorded_by?: string}  $filters
     * @return list<object>
     */
    public function pageUnlocked(array $filters, int $limit, ?string $afterDate, ?string $afterId): array
    {
        $query = $this->joined()
            ->leftJoin('expense_payments', 'expense_payments.expense_id', '=', 'expenses.id')
            ->select('expenses.*', 'expense_categories.code as category_code', 'expense_payments.id as expense_payment_id');

        if (isset($filters['from'])) {
            $query->where('expenses.expense_date', '>=', $filters['from']);
        }

        if (isset($filters['to'])) {
            $query->where('expenses.expense_date', '<=', $filters['to']);
        }

        foreach (['status', 'category_id', 'branch_id'] as $column) {
            if (isset($filters[$column])) {
                $query->where('expenses.'.$column, $filters[$column]);
            }
        }

        if (isset($filters['recorded_by'])) {
            $query->where('expenses.created_by', $filters['recorded_by']);
        }

        if ($afterDate !== null && $afterId !== null) {
            $query->where(function (Builder $page) use ($afterDate, $afterId): void {
                $page->where('expenses.expense_date', '<', $afterDate)
                    ->orWhere(fn (Builder $same) => $same->where('expenses.expense_date', $afterDate)->where('expenses.id', '<', $afterId));
            });
        }

        return array_values($query->orderByDesc('expenses.expense_date')->orderByDesc('expenses.id')->limit($limit)->get()->all());
    }

    private function query(): Builder
    {
        return $this->tenant->get()->table('expenses');
    }

    /**
     * The expense joined to its category (`category_code`). Selects only the
     * expense's own columns plus the code, so no category column shadows one.
     */
    private function joined(): Builder
    {
        return $this->tenant->get()->table('expenses')
            ->join('expense_categories', 'expense_categories.id', '=', 'expenses.category_id')
            ->select('expenses.*', 'expense_categories.code as category_code');
    }
}
