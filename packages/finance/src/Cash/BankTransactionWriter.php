<?php

declare(strict_types=1);

namespace Flexipos\Finance\Cash;

use Flexipos\Finance\Support\TenantConnection;
use Illuminate\Database\UniqueConstraintViolationException;
use LogicException;

/**
 * The only writer of `bank_transactions` (T-042 AC-77, AC-78 a, Ruling 4).
 *
 * Two operations and no others: insert the two legs of a transfer in **one**
 * statement, and flip the legs of a transfer to `cancelled` with the reversal
 * record. There is no delete, no soft delete and no other update (AC-77): the
 * flip sets exactly `status`, `reversal_entry_id`, `reversal_date`,
 * `reversal_reason`, `reversed_at`, `reversed_by` and `updated_at`, and only
 * on a leg that is neither `cancelled` nor `reconciled`, so it is a
 * compare-and-set whose row count the caller checks.
 *
 * Not final, on purpose: a test replaces `insertLegs` to fail the second leg
 * after the entry is posted (AC-47), and `markTransferReversed` to lose the
 * compare-and-set (AC-66).
 */
class BankTransactionWriter
{
    public function __construct(private readonly TenantConnection $tenant) {}

    /**
     * The two legs of one transfer, in a single `insert` statement, so a
     * failure leaves neither (AC-47).
     *
     * @param  list<array<string, mixed>>  $rows
     *
     * @throws LogicException when the rows are not exactly two, before anything is written
     * @throws UniqueConstraintViolationException when a leg type already exists for the transfer id
     */
    public function insertLegs(array $rows): void
    {
        if (count($rows) !== 2) {
            throw new LogicException('A transfer is exactly two legs, not '.count($rows).'.');
        }

        $this->tenant->get()->table('bank_transactions')->insert($rows);
    }

    /**
     * Flip every leg of a transfer that is not yet cancelled or reconciled,
     * and record the reversal on it. Returns the number of rows changed: the
     * caller expects exactly two.
     */
    public function markTransferReversed(
        string $transferId,
        string $reversalEntryId,
        string $reversalDate,
        string $reason,
        string $actorId,
        string $now,
    ): int {
        return $this->tenant->get()->table('bank_transactions')
            ->where('transfer_id', $transferId)
            ->where('status', '<>', BankTransactionStatus::Cancelled->value)
            ->where('status', '<>', BankTransactionStatus::Reconciled->value)
            ->update([
                'status' => BankTransactionStatus::Cancelled->value,
                'reversal_entry_id' => $reversalEntryId,
                'reversal_date' => $reversalDate,
                'reversal_reason' => $reason,
                'reversed_at' => $now,
                'reversed_by' => $actorId,
                'updated_at' => $now,
            ]);
    }
}
