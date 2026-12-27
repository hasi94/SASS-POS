<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\ReverseTransfer;

use Brick\Math\BigDecimal;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Contracts\Finance\JournalEntryStatus;
use Flexipos\Contracts\Finance\PostingRefused;
use Flexipos\Contracts\Finance\PostingService;
use Flexipos\Contracts\Finance\ReversalRequest;
use Flexipos\Finance\Accounts\AccountRows;
use Flexipos\Finance\Cash\BankTransactionRows;
use Flexipos\Finance\Cash\BankTransactionStatus;
use Flexipos\Finance\Cash\BankTransactionWriter;
use Flexipos\Finance\Cash\FinancialAccountRefusals;
use Flexipos\Finance\Cash\FinancialAccountRows;
use Flexipos\Finance\Cash\Money;
use Flexipos\Finance\Cash\ReversalDraft;
use Flexipos\Finance\Cash\TransferInput;
use Flexipos\Finance\Cash\TransferLegs;
use Flexipos\Finance\Cash\TransferView;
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
 * Reverse a transfer (T-042 plan Ruling 8, Ruling 9, AC-59 to AC-66, AC-72,
 * D-12).
 *
 * **The fixed order**: `finance.cash.reverse` first, before the body is read;
 * the pure checks of {@see TransferInput::forReverse()}; then the look-up and
 * the replay, **outside any transaction** (the same reason as a post: the
 * snapshot must not start before the balance is read): an unknown transfer is
 * `transfer_not_found`, and a reversed one answers the identical request (same
 * date, same reason) as a replay and any other as `already_reversed`. A
 * reversal never answers `idempotency_conflict` (AC-60). The original entry is
 * peeked there too, for its status alone (see the catch-up below).
 *
 * **Inside the transaction**, the lock order of a post: the two ledger accounts
 * shared, ascending; the two financial accounts `FOR UPDATE`, ascending, judged
 * source first (a reversal is not a way past a deactivation, AC-63); the legs
 * `FOR UPDATE`, re-judged because a concurrent reversal may have won (AC-66),
 * and a `reconciled` leg refuses (AC-65); the balance of the **destination**,
 * which loses the money, as a plain read (AC-64); then `PostingService::reverse`;
 * then one compare-and-set on the two legs that must change exactly two rows;
 * then the audit row.
 *
 * If the service answers `replayed`, the entry was already reversed with these
 * exact values through the manual journal path (Q-1), and the legs catch up
 * with the ledger instead of staying wrong for good. Then no money moves, and
 * the balance of the destination, already restored by that reversal, is not
 * judged: the destination overdraft check runs only when the peeked entry is
 * not `reversed` (plan section 9a, D-9).
 */
final class ReverseTransferHandler
{
    public const ACTION = 'transfer_reversed';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly FinancialAccountRows $accounts,
        private readonly BankTransactionRows $legs,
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
    public function handle(ReverseTransfer $command): TransferView
    {
        $this->authorize->require($command->actorId, FinancePermissions::CASH_REVERSE);

        $actorId = $command->actorId ?? throw new LogicException('Authorization passed for a null actor.');

        $draft = TransferInput::forReverse($command->body);

        $stored = $this->legs->legsOfTransferUnlocked($draft->transferId);

        if ($stored === []) {
            throw $this->notFound($draft->transferId);
        }

        $legs = TransferLegs::of($stored);

        if ($legs->isReversed()) {
            return $this->answer($legs, $draft);
        }

        $ledgerOf = $this->accounts->ledgerAccountsUnlocked([$legs->fromId(), $legs->toId()]);

        // A plain peek, outside the transaction: an entry that is already reversed (through the journal path, Q-1) moves no
        // money when the service answers its replay, so the destination's overdraft rule has nothing to judge. `reversed`
        // is terminal, so a peek that says so stays true.
        $entry = $this->entries->entryByIdUnlocked($legs->entryId());
        $alreadyReversed = $entry !== null && $entry->status === JournalEntryStatus::Reversed->value;

        return $this->tenant->get()->transaction(fn (): TransferView => $this->reverse($draft, $legs, $ledgerOf, $alreadyReversed, $actorId), 2);
    }

    /**
     * @param  array<string, string>  $ledgerOf
     */
    private function reverse(ReversalDraft $draft, TransferLegs $looked, array $ledgerOf, bool $alreadyReversed, string $actorId): TransferView
    {
        $this->lockLedgerAccounts($ledgerOf);

        $to = $this->lockAccounts($looked, $ledgerOf);

        $locked = $this->legs->legsOfTransferForUpdate($draft->transferId);

        if ($locked === []) {
            throw $this->notFound($draft->transferId);
        }

        $legs = TransferLegs::of($locked);

        if ($legs->isReversed()) {
            return $this->answer($legs, $draft);
        }

        if ($legs->anyLegIs(BankTransactionStatus::Reconciled)) {
            throw FinanceRefused::because(
                FinanceRefusal::TransferReconciled,
                'A movement of this transfer has been reconciled, so the transfer cannot be reversed.',
                'transfer_id',
                ['transfer_id' => $draft->transferId],
            );
        }

        $amount = Money::format($legs->amount());

        if (! $alreadyReversed && ! (bool) $to->allow_negative) {
            $balance = $this->ledger->balanceUnlocked((string) $to->account_id);

            if ($legs->amount()->compareTo(BigDecimal::of($balance)) > 0) {
                throw FinanceRefused::because(
                    FinanceRefusal::InsufficientBalance,
                    'The destination account no longer holds the amount, so the transfer cannot be reversed.',
                    'transfer_id',
                    ['balance' => $balance, 'amount' => $amount],
                );
            }
        }

        $reversal = $this->posting->reverse(new ReversalRequest($legs->entryId(), $draft->reversalDate, $draft->reason, $actorId));
        $now = $this->clock->timestamp();

        $changed = $this->writer->markTransferReversed($draft->transferId, $reversal->id, $draft->reversalDate, $draft->reason, $actorId, $now);

        if ($changed !== 2) {
            throw new RuntimeException("Reversing transfer [{$draft->transferId}] changed {$changed} movements instead of 2.");
        }

        $this->audit->record(
            FinancePermissions::MODULE,
            $actorId,
            self::ACTION,
            'transfer',
            $draft->transferId,
            null,
            [
                'from_financial_account_id' => $legs->fromId(),
                'to_financial_account_id' => $legs->toId(),
                'amount' => $amount,
                'transfer_date' => (string) $legs->out->transaction_date,
                'reference' => $legs->out->reference === null ? null : (string) $legs->out->reference,
                'journal_entry_id' => $legs->entryId(),
                'reversal_date' => $draft->reversalDate,
                'reason' => $draft->reason,
                'reversal_entry_id' => $reversal->id,
                'reversal_entry_number' => $reversal->number,
            ],
        );

        $fresh = TransferLegs::of($this->legs->legsOfTransferForUpdate($draft->transferId));

        return TransferView::fromLegs($fresh, $this->ledger->numbersUnlocked([$fresh->entryId(), $reversal->id]), false);
    }

    /**
     * Ledger accounts shared, ascending, judging nothing (Ruling 9 L1).
     *
     * @param  array<string, string>  $ledgerOf
     */
    private function lockLedgerAccounts(array $ledgerOf): void
    {
        $ids = array_values(array_unique($ledgerOf));

        sort($ids, SORT_STRING);

        foreach ($ids as $accountId) {
            $this->ledgerAccounts->anySharedLock($accountId);
        }
    }

    /**
     * The two financial accounts `FOR UPDATE`, ascending, then judged source
     * first (AC-63). Returns the destination's locked row.
     *
     * @param  array<string, string>  $ledgerOf
     */
    private function lockAccounts(TransferLegs $legs, array $ledgerOf): object
    {
        $ids = [$legs->fromId(), $legs->toId()];

        sort($ids, SORT_STRING);

        $rows = [];

        foreach ($ids as $id) {
            $rows[$id] = $this->accounts->anyForUpdate($id);
        }

        $from = FinancialAccountRefusals::usable($rows[$legs->fromId()], $legs->fromId(), 'transfer_id');
        $to = FinancialAccountRefusals::usable($rows[$legs->toId()], $legs->toId(), 'transfer_id');

        foreach ([$from, $to] as $row) {
            if (($ledgerOf[(string) $row->id] ?? null) !== (string) $row->account_id) {
                throw new LogicException('A financial account\'s ledger account changed under its own lock.');
            }
        }

        return $to;
    }

    /**
     * A reversed transfer answers the identical request (same date, same
     * reason) as a replay, and any other as `already_reversed` (AC-60).
     */
    private function answer(TransferLegs $legs, ReversalDraft $draft): TransferView
    {
        if (! $legs->reversedAs($draft)) {
            throw FinanceRefused::because(
                FinanceRefusal::AlreadyReversed,
                'The transfer was already reversed, with another date or reason.',
                'transfer_id',
                ['transfer_id' => $draft->transferId],
            );
        }

        $entryIds = [$legs->entryId()];

        if ($legs->out->reversal_entry_id !== null) {
            $entryIds[] = (string) $legs->out->reversal_entry_id;
        }

        return TransferView::fromLegs($legs, $this->ledger->numbersUnlocked($entryIds), true);
    }

    private function notFound(string $transferId): FinanceRefused
    {
        return FinanceRefused::because(
            FinanceRefusal::TransferNotFound,
            'There is no transfer with that id.',
            'transfer_id',
            ['transfer_id' => $transferId],
        );
    }
}
