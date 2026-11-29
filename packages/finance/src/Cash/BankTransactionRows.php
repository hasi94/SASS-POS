<?php

declare(strict_types=1);

namespace Flexipos\Finance\Cash;

use Flexipos\Finance\Support\TenantConnection;
use Illuminate\Database\Query\Builder;

/**
 * Every read of the `bank_transactions` table (T-042 plan Rulings 4, 8, 9 and
 * 13, the `AccountRows` construction).
 *
 * **A method's name states its lock mode**, so a source scan (F1) can check
 * that every terminal read outside a method named `*Unlocked` chains a lock.
 * A transfer has no table of its own: its identity is the `transfer_id` both
 * of its legs carry, so "the transfer" is always these rows, the
 * `transfer_out` first and the `transfer_in` second.
 *
 * Reads only: the one writer of this table is {@see BankTransactionWriter}.
 *
 * Not final, on purpose: a test replaces a read to flip the legs between the
 * plain look-up and the lock, because the stand-in has no second connection
 * to race with (AC-66).
 */
class BankTransactionRows
{
    public function __construct(private readonly TenantConnection $tenant) {}

    // -- Plain reads ----------------------------------------------------

    /**
     * The legs of one transfer, the `transfer_out` first: the replay look-up
     * of a post or a reversal, made **outside** the transaction on purpose
     * (Ruling 9 item 4: a plain read inside it would start the snapshot
     * before the balance is read).
     *
     * @return list<object>
     */
    public function legsOfTransferUnlocked(string $transferId): array
    {
        return array_values($this->query()->where('transfer_id', $transferId)->orderByDesc('type')->get()->all());
    }

    /**
     * One keyset page of transfers, newest first (AC-68). A transfer is read as
     * its `transfer_out` leg alone, so there is one row per transfer and the
     * in leg is never joined. Ordered by `transaction_date` then `transfer_id`,
     * both descending; `$limit` is the page size plus one. The filters arrive
     * validated: `from` and `to` bound the date inclusively, `status` is
     * `posted` (the leg is not cancelled) or `reversed` (it is), and
     * `financial_account_id` matches a transfer whose source or destination it is.
     * The cursor is both parts or neither.
     *
     * @param  array{from?: string, to?: string, status?: string, financial_account_id?: string}  $filters
     * @return list<object>
     */
    public function transfersPageUnlocked(array $filters, int $limit, ?string $afterDate, ?string $afterTransferId): array
    {
        $query = $this->query()->where('type', BankTransactionType::TransferOut->value);

        if (isset($filters['from'])) {
            $query->where('transaction_date', '>=', $filters['from']);
        }

        if (isset($filters['to'])) {
            $query->where('transaction_date', '<=', $filters['to']);
        }

        if (isset($filters['status'])) {
            $filters['status'] === TransferStatus::Reversed->value
                ? $query->where('status', BankTransactionStatus::Cancelled->value)
                : $query->where('status', '<>', BankTransactionStatus::Cancelled->value);
        }

        if (isset($filters['financial_account_id'])) {
            $account = $filters['financial_account_id'];

            $query->where(function (Builder $names) use ($account): void {
                $names->where('financial_account_id', $account)->orWhere('contra_financial_account_id', $account);
            });
        }

        if ($afterDate !== null && $afterTransferId !== null) {
            $query->where(function (Builder $page) use ($afterDate, $afterTransferId): void {
                $page->where('transaction_date', '<', $afterDate)
                    ->orWhere(fn (Builder $same) => $same->where('transaction_date', $afterDate)->where('transfer_id', '<', $afterTransferId));
            });
        }

        return array_values($query->orderByDesc('transaction_date')->orderByDesc('transfer_id')->limit($limit)->get()->all());
    }

    // -- Locking reads: the write path ----------------------------------

    /**
     * The legs of one transfer, the `transfer_out` first, `FOR UPDATE`: the
     * read a reversal decides on, and the re-read after a lost race.
     *
     * @return list<object>
     */
    public function legsOfTransferForUpdate(string $transferId): array
    {
        return array_values($this->query()->where('transfer_id', $transferId)->orderByDesc('type')->lockForUpdate()->get()->all());
    }

    /**
     * Whether any movement names the financial account, as its account or as
     * its contra account, under a shared lock: what refuses a delete with
     * `has_movements` and cannot miss a transfer that is being posted (AC-29).
     */
    public function namesAccountSharedLock(string $financialAccountId): bool
    {
        return $this->query()
            ->where(function (Builder $names) use ($financialAccountId): void {
                $names->where('financial_account_id', $financialAccountId)
                    ->orWhere('contra_financial_account_id', $financialAccountId);
            })
            ->sharedLock()
            ->exists();
    }

    private function query(): Builder
    {
        return $this->tenant->get()->table('bank_transactions');
    }
}
