<?php

declare(strict_types=1);

namespace Flexipos\Finance\Cash;

use Flexipos\Finance\Support\TenantConnection;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use LogicException;

/**
 * The only writer of `bank_transactions` (T-042 AC-77, AC-78 a, Ruling 4).
 *
 * Four operations and no others (T-043 AC-64 added the last two). Insert the two
 * legs of a transfer in **one** statement, and flip the legs of a transfer to
 * `cancelled` with the reversal record; insert one bank transaction, and flip
 * one bank transaction, found by its id, to `cancelled` with the same record.
 * There is no delete, no soft delete and no other update (AC-77): each flip sets
 * exactly `status`, `reversal_entry_id`, `reversal_date`, `reversal_reason`,
 * `reversed_at`, `reversed_by` and `updated_at`, and only on a movement that is
 * neither `cancelled` nor `reconciled`, so it is a compare-and-set whose row
 * count the caller checks. The transaction flip also never touches a transfer
 * leg: it is guarded on `transfer_id IS NULL`.
 *
 * **The two T-043 statements wrap a failure** ({@see BankTransactionWriteFailed}):
 * the insert binds the description, free text that is deliberately not audited,
 * and the framework's own error would carry it. The two T-042 statements are
 * unchanged (a follow-up wraps the leg insert).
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

    /**
     * One bank transaction row: a single-account movement, never a transfer
     * leg (T-043 Ruling 9). Its callers are `PostBankTransaction` (the seven
     * postable types) and `PayExpense` (the type `expense_payment`, T-046).
     *
     * @param  array<string, mixed>  $row
     *
     * @throws LogicException when the row is a transfer type or names a transfer, before anything is written
     * @throws UniqueConstraintViolationException a duplicate id, with no statement and no bindings
     * @throws BankTransactionWriteFailed any other database failure, with no statement and no bindings
     */
    public function insertTransaction(array $row): void
    {
        $type = $row['type'] ?? null;

        if (! is_string($type) || BankTransactionType::tryFrom($type)?->isTransfer() !== false) {
            throw new LogicException('A bank transaction row must carry a known single-account type.');
        }

        if (($row['transfer_id'] ?? null) !== null) {
            throw new LogicException('A bank transaction row cannot name a transfer.');
        }

        try {
            $this->tenant->get()->table('bank_transactions')->insert($row);
        } catch (QueryException $failure) {
            throw BankTransactionWriteFailed::from($failure, 'insert');
        }
    }

    /**
     * Flip one bank transaction, found by its id, to `cancelled` and record the
     * reversal on it. Returns the number of rows changed: the caller expects
     * exactly one. Guarded so a transfer leg's id changes nothing (the leg is
     * reversed with its transfer), and so does a movement that is already
     * `cancelled` or is `reconciled`.
     *
     * @throws BankTransactionWriteFailed a database failure, with no statement and no bindings
     */
    public function markTransactionReversed(
        string $id,
        string $reversalEntryId,
        string $reversalDate,
        string $reason,
        string $actorId,
        string $now,
    ): int {
        try {
            return $this->tenant->get()->table('bank_transactions')
                ->where('id', $id)
                ->whereNull('transfer_id')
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
        } catch (QueryException $failure) {
            throw BankTransactionWriteFailed::from($failure, 'update');
        }
    }
}
