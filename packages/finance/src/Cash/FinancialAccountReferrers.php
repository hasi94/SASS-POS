<?php

declare(strict_types=1);

namespace Flexipos\Finance\Cash;

use Flexipos\Contracts\Finance\AccountReferrer;
use Flexipos\Contracts\Finance\AccountReferrers;
use Flexipos\Finance\Support\TenantConnection;

/**
 * Which financial accounts name a ledger account (T-042 AC-30, plan Ruling 9
 * item 1).
 *
 * The register is a referrer of the accounts it maps, in the same shape catalog
 * and customers already use: `FinanceServiceProvider` declares this class
 * through `DeclaresAccountReferrers`, and T-032's own delete, deactivate,
 * retype, subtype, control type and header guards then refuse while a holder
 * exists. A live holder blocks a delete and a deactivation; a soft-deleted
 * holder blocks a delete only, because the census counts the two separately
 * (D-14 of T-032).
 *
 * **Every count is a locking read** (`sharedLock()`), live and soft-deleted
 * separately. A soft delete does not trip a foreign key, so a plain count could
 * miss a financial account a concurrent create is adding. It must be called
 * inside the account's own transaction, after that handler has locked the
 * account row: the account-then-referrer order is the one the transfer's lock
 * order is built around (Ruling 9 item 1).
 */
final class FinancialAccountReferrers implements AccountReferrers
{
    /** The kind the census reports. */
    public const KIND = 'financial_accounts.account_id';

    public function __construct(private readonly TenantConnection $tenant) {}

    public function referrersOf(string $accountId): array
    {
        $connection = $this->tenant->get();

        $live = $connection->table('financial_accounts')->where('account_id', $accountId)->whereNull('deleted_at')->sharedLock()->count();
        $deleted = $connection->table('financial_accounts')->where('account_id', $accountId)->whereNotNull('deleted_at')->sharedLock()->count();

        return [new AccountReferrer(self::KIND, $live, $deleted)];
    }
}
