<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\ReverseBankTransaction;

use Brick\Math\BigDecimal;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Contracts\Finance\JournalEntryStatus;
use Flexipos\Contracts\Finance\PostingRefused;
use Flexipos\Contracts\Finance\PostingService;
use Flexipos\Contracts\Finance\ReversalRequest;
use Flexipos\Finance\Accounts\AccountRows;
use Flexipos\Finance\Cash\BankTransactionInput;
use Flexipos\Finance\Cash\BankTransactionRecord;
use Flexipos\Finance\Cash\BankTransactionReversalDraft;
use Flexipos\Finance\Cash\BankTransactionRows;
use Flexipos\Finance\Cash\BankTransactionType;
use Flexipos\Finance\Cash\BankTransactionView;
use Flexipos\Finance\Cash\BankTransactionWriter;
use Flexipos\Finance\Cash\FinancialAccountRefusals;
use Flexipos\Finance\Cash\FinancialAccountRows;
use Flexipos\Finance\Cash\Money;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Journal\JournalRows;
use Flexipos\Finance\Journal\LedgerReads;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Support\Authorize;
use Flexipos\Finance\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use LogicException;
use RuntimeException;

/**
 * Reverse a bank transaction of any of the seven types (T-043 plan Rulings 6
 * and 7, AC-39 to AC-48, D-12, D-33, D-37).
 *
 * **The fixed order**: `finance.cash.reverse` first, before the body is read
 * (also for an adjustment: it needs no other key); the pure checks of
 * {@see BankTransactionInput::forReverse()}; then, **outside any transaction**,
 * the look-up and the replay (D-33): an unknown id is `bank_transaction_not_found`;
 * a transfer leg, cancelled or not, is `reversal_owned_by_source` (a transfer is
 * reversed through its own operation), and so is an expense payment's movement
 * (T-046 AC-69, reversed through the payment's own operation); a transaction already `cancelled` answers
 * the identical request (same date, same trimmed reason) as a replay and any
 * other as `already_reversed`, never `idempotency_conflict`. The same place
 * peeks the ledger account of the financial account, the original entry (its
 * number only) and its two lines, which name the counter account.
 *
 * **Inside the transaction, the lock order of Ruling 7**: the ledger account and
 * the counter account shared, ascending (L1); the financial account `FOR UPDATE`
 * (L2); the movement `FOR UPDATE`, re-judged because a concurrent reversal may
 * have won (L3, AC-48). Then, in this order, the financial account's state (a
 * reversal is not a way past a deactivation, AC-44), `transaction_reconciled`
 * (AC-46), the original entry `FOR UPDATE` (L4, whose status is read here), the
 * overdraft rule for money in, which a reversal takes back out (a plain read of
 * the balance, the first plain read of this transaction, AC-45), then
 * `PostingService::reverse`, then one compare-and-set on the movement that must
 * change exactly one row, then the audit row.
 *
 * **Already reversed through the posting contract** (AC-47, D-37, the T-042
 * W-2 fix, the T-043 review W-1 fix): when the entry, **as locked at L4**, is
 * `reversed`, the service answers the replay of an identical request, no money
 * moves, and the overdraft check is **not** run; the movement catches up to the
 * ledger. The decision is made on the locked read, not on a peek made before the
 * transaction: a reversal through the contract that commits between the peek and
 * the locks leaves a balance that already excludes the money, and the overdraft
 * check against it would wrongly refuse. A locking read builds no read view, so
 * the balance stays the first plain read, and the entry's lock is the one the
 * posting contract takes next, so it adds no new ordering to the contract's own.
 *
 * Opens its own transaction, with one retry for an engine deadlock
 * (`attempts: 2`).
 */
final class ReverseBankTransactionHandler
{
    public const ACTION = 'bank_transaction_reversed';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly FinancialAccountRows $accounts,
        private readonly BankTransactionRows $movements,
        private readonly BankTransactionWriter $writer,
        private readonly AccountRows $ledgerAccounts,
        private readonly JournalRows $entries,
        private readonly LedgerReads $ledger,
        private readonly PostingService $posting,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws FinanceRefused
     * @throws PostingRefused
     */
    public function handle(ReverseBankTransaction $command): BankTransactionView
    {
        $this->authorize->require($command->actorId, FinancePermissions::CASH_REVERSE);

        $actorId = $command->actorId ?? throw new LogicException('Authorization passed for a null actor.');

        $draft = BankTransactionInput::forReverse($command->body);

        $stored = $this->movements->byIdUnlocked($draft->bankTransactionId);

        if ($stored === null) {
            throw $this->notFound($draft->bankTransactionId);
        }

        if (BankTransactionRecord::isTransferRow($stored)) {
            throw FinanceRefused::because(
                FinanceRefusal::ReversalOwnedBySource,
                'The movement is a leg of a transfer, which is reversed through the transfer\'s own operation.',
                'bank_transaction_id',
                ['transfer_id' => (string) $stored->transfer_id],
            );
        }

        // An expense payment's movement belongs to the payment, cancelled or not (T-046 AC-69, D-34): the refusal names the
        // payment, which is the source of the movement's own entry, and comes before any line read or replay answer.
        if (BankTransactionType::from((string) $stored->type) === BankTransactionType::ExpensePayment) {
            $owner = $this->entries->entryByIdUnlocked((string) $stored->journal_entry_id)
                ?? throw new RuntimeException('The journal entry of bank transaction ['.(string) $stored->id.'] does not exist.');

            throw FinanceRefused::because(
                FinanceRefusal::ReversalOwnedBySource,
                'The movement is the payment of an expense, which is reversed through the payment\'s own operation.',
                'bank_transaction_id',
                ['expense_payment_id' => (string) $owner->source_id],
            );
        }

        $lines = $this->entries->linesOfEntryUnlocked((string) $stored->journal_entry_id);
        $looked = BankTransactionRecord::of($stored, $lines);

        if ($looked->isCancelled()) {
            return $this->answer($looked, $draft);
        }

        $ledgerOf = $this->accounts->ledgerAccountsUnlocked([$looked->financialAccountId()]);

        // A plain peek of the original entry, outside the transaction, for its number, which never changes and goes in the
        // audit row and the answer. Its status is not read: whether the entry was already reversed through the posting
        // contract is decided inside the transaction, on the entry as locked (W-1).
        $entry = $this->entries->entryByIdUnlocked($looked->entryId())
            ?? throw new RuntimeException('The journal entry of bank transaction ['.$looked->id().'] does not exist.');

        return $this->tenant->get()->transaction(
            fn (): BankTransactionView => $this->reverse($draft, $looked, $lines, $ledgerOf, (string) $entry->number, $actorId),
            2,
        );
    }

    /**
     * @param  list<object>  $lines  the original entry's two lines, immutable
     * @param  array<string, string>  $ledgerOf  the peeked ledger account of the financial account
     */
    private function reverse(
        BankTransactionReversalDraft $draft,
        BankTransactionRecord $looked,
        array $lines,
        array $ledgerOf,
        string $entryNumber,
        string $actorId,
    ): BankTransactionView {
        $peeked = $ledgerOf[$looked->financialAccountId()] ?? null;

        // L1: the financial account's ledger account and the counter account, shared, ascending, judging nothing. Both come
        // before the financial account's row so every Finance path is "accounts, then financial accounts" (Ruling 7 item 1).
        $accountIds = array_values(array_unique(array_filter([$peeked, $looked->counterAccountId()])));

        sort($accountIds, SORT_STRING);

        foreach ($accountIds as $accountId) {
            $this->ledgerAccounts->anySharedLock($accountId);
        }

        // L2: the financial account, for update.
        $account = $this->accounts->anyForUpdate($looked->financialAccountId());

        // L3: the movement, for update, and judged again: a concurrent reversal may have won while this one waited (AC-48).
        $locked = $this->movements->byIdForUpdate($draft->bankTransactionId);

        if ($locked === null) {
            throw $this->notFound($draft->bankTransactionId);
        }

        $record = BankTransactionRecord::of($locked, $lines);

        if ($record->isCancelled()) {
            return $this->answer($record, $draft);
        }

        $account = FinancialAccountRefusals::usable($account, $record->financialAccountId(), 'bank_transaction_id');

        if ($peeked !== (string) $account->account_id) {
            throw new LogicException('A financial account\'s ledger account changed under its own lock.');
        }

        if ($record->isReconciled()) {
            throw FinanceRefused::because(
                FinanceRefusal::TransactionReconciled,
                'The movement has been reconciled, so it cannot be reversed.',
                'bank_transaction_id',
                ['financial_account_id' => $record->financialAccountId()],
            );
        }

        // L4: the original entry, for update, and its status judged here and nowhere else: a reversal through the posting
        // contract that committed after the plain peek is seen now, and the posting contract's own lock on the entry cannot
        // be won by anyone else from here on. A locking read builds no read view, so the balance below is still the first
        // plain read of this transaction.
        $original = $this->entries->entryForUpdate($record->entryId())
            ?? throw new RuntimeException('The journal entry of bank transaction ['.$record->id().'] vanished inside its own reversal.');

        $alreadyReversed = (string) $original->status === JournalEntryStatus::Reversed->value;

        $amount = Money::format($record->magnitude());

        if ($record->isMoneyIn() && ! $alreadyReversed && ! (bool) $account->allow_negative) {
            $balance = $this->ledger->balanceUnlocked((string) $account->account_id);

            if ($record->magnitude()->compareTo(BigDecimal::of($balance)) > 0) {
                throw FinanceRefused::because(
                    FinanceRefusal::InsufficientBalance,
                    'The financial account no longer holds the amount, so the transaction cannot be reversed.',
                    'bank_transaction_id',
                    ['balance' => $balance, 'amount' => $amount, 'financial_account_id' => $record->financialAccountId()],
                );
            }
        }

        $reversal = $this->posting->reverse(new ReversalRequest($record->entryId(), $draft->reversalDate, $draft->reason, $actorId));
        $now = $this->clock->timestamp();

        $changed = $this->writer->markTransactionReversed($record->id(), $reversal->id, $draft->reversalDate, $draft->reason, $actorId, $now);

        if ($changed !== 1) {
            throw new RuntimeException("Reversing bank transaction [{$record->id()}] changed {$changed} movements instead of 1.");
        }

        // No description and no bank detail in the audit row (AC-59, AC-60).
        $this->audit->record(
            FinancePermissions::MODULE,
            $actorId,
            self::ACTION,
            'bank_transaction',
            $record->id(),
            null,
            [
                'financial_account_id' => $record->financialAccountId(),
                'type' => (string) $locked->type,
                'amount' => Money::stored($locked->amount),
                'transaction_date' => (string) $locked->transaction_date,
                'counter_account_id' => $record->counterAccountId(),
                'reference' => $locked->reference === null ? null : (string) $locked->reference,
                'journal_entry_id' => $record->entryId(),
                'journal_entry_number' => $entryNumber,
                'reversal_date' => $draft->reversalDate,
                'reason' => $draft->reason,
                'reversal_entry_id' => $reversal->id,
                'reversal_entry_number' => $reversal->number,
            ],
        );

        $fresh = $this->movements->byIdUnlocked($record->id())
            ?? throw new RuntimeException("Bank transaction [{$record->id()}] vanished inside its own reversal.");

        return BankTransactionView::fromRecord(
            BankTransactionRecord::of($fresh, $lines),
            [$record->entryId() => $entryNumber, $reversal->id => $reversal->number],
            false,
        );
    }

    /**
     * A reversed transaction answers the identical request (same date, same
     * reason) as a replay, and any other as `already_reversed` (AC-41). A reversal
     * never answers `idempotency_conflict`.
     */
    private function answer(BankTransactionRecord $record, BankTransactionReversalDraft $draft): BankTransactionView
    {
        if (! $record->reversedAs($draft)) {
            throw FinanceRefused::because(
                FinanceRefusal::AlreadyReversed,
                'The transaction was already reversed, with another date or reason.',
                'bank_transaction_id',
                ['bank_transaction_id' => $draft->bankTransactionId],
            );
        }

        $entryIds = array_values(array_filter([$record->entryId(), $record->reversalEntryId()]));

        return BankTransactionView::fromRecord($record, $this->ledger->numbersUnlocked($entryIds), true);
    }

    private function notFound(string $id): FinanceRefused
    {
        return FinanceRefused::because(
            FinanceRefusal::BankTransactionNotFound,
            'There is no bank transaction with that id.',
            'bank_transaction_id',
            ['bank_transaction_id' => $id],
        );
    }
}
