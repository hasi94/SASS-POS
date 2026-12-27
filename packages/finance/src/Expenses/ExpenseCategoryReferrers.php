<?php

declare(strict_types=1);

namespace Flexipos\Finance\Expenses;

use Flexipos\Contracts\Finance\AccountReferrer;
use Flexipos\Contracts\Finance\AccountReferrers;
use Flexipos\Finance\Cash\FinancialAccountReferrers;
use Flexipos\Finance\Support\TenantConnection;

/**
 * Which expense categories name a ledger account (T-046 AC-9, plan Ruling 15).
 *
 * A category is a referrer of the expense account it maps, in the same shape
 * catalog, customers and {@see FinancialAccountReferrers} already use:
 * `FinanceServiceProvider` declares this class through
 * `DeclaresAccountReferrers`, and T-032's own delete, deactivate, retype,
 * subtype, control type and header guards then refuse while a category exists.
 * A live category blocks a delete and a deactivation; a soft-deleted one blocks
 * a delete only, because the census counts the two separately (D-14 of T-032).
 *
 * **Every count is a locking read** (`sharedLock()`), live and soft-deleted
 * separately. A soft delete does not trip a foreign key, so a plain count could
 * miss a category a concurrent create is adding. It must be called inside the
 * account's own transaction, after that handler has locked the account row: the
 * account-then-referrer order is the one the lock order of this task is built
 * around (plan Ruling 11, reasoning 1). The counts ride on `index
 * (account_id)`.
 */
final class ExpenseCategoryReferrers implements AccountReferrers
{
    /** The kind the census reports. */
    public const KIND = 'expense_categories.account_id';

    public function __construct(private readonly TenantConnection $tenant) {}

    public function referrersOf(string $accountId): array
    {
        $connection = $this->tenant->get();

        $live = $connection->table('expense_categories')->where('account_id', $accountId)->whereNull('deleted_at')->sharedLock()->count();
        $deleted = $connection->table('expense_categories')->where('account_id', $accountId)->whereNotNull('deleted_at')->sharedLock()->count();

        return [new AccountReferrer(self::KIND, $live, $deleted)];
    }
}
