<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\PostTransfer;

use Brick\Math\BigDecimal;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Contracts\Finance\PostedEntry;
use Flexipos\Contracts\Finance\PostingLine;
use Flexipos\Contracts\Finance\PostingRefusal;
use Flexipos\Contracts\Finance\PostingRefused;
use Flexipos\Contracts\Finance\PostingRequest;
use Flexipos\Contracts\Finance\PostingService;
use Flexipos\Finance\Accounts\AccountRows;
use Flexipos\Finance\Cash\BankTransactionRows;
use Flexipos\Finance\Cash\BankTransactionStatus;
use Flexipos\Finance\Cash\BankTransactionType;
use Flexipos\Finance\Cash\BankTransactionWriter;
use Flexipos\Finance\Cash\FinancialAccountRefusals;
use Flexipos\Finance\Cash\FinancialAccountRows;
use Flexipos\Finance\Cash\Money;
use Flexipos\Finance\Cash\TransferDraft;
use Flexipos\Finance\Cash\TransferInput;
use Flexipos\Finance\Cash\TransferLegs;
use Flexipos\Finance\Cash\TransferStatus;
use Flexipos\Finance\Cash\TransferView;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Journal\LedgerReads;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Support\Authorize;
use Flexipos\Finance\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;

/**
 * Post a transfer (T-042 plan Ruling 7, Ruling 9, AC-39 to AC-58, AC-72).
 *
 * **The fixed order** (D-21): `finance.cash.transfer` first, before the body is
 * read; the pure checks of {@see TransferInput::forPost()}; then the **replay
 * look-up, outside any transaction**: a transfer already stored is answered
 * from its stored legs without a single state check, so it still succeeds
 * after its period closed or an account was deactivated (AC-51). A plain read
 * inside the transaction would also start the snapshot before the balance is
 * read (Ruling 9 item 4), so the look-up and the one peek (the two ledger
 * account ids) are made before it opens.
 *
 * **Inside the transaction, the lock order of Ruling 9**: the two ledger
 * accounts shared, ascending, judging nothing; the two financial accounts `FOR
 * UPDATE`, ascending, then judged source first; then the balance as a plain
 * read, which is the first consistent read of the transaction, so it sees every
 * transfer that committed before this one got its row locks (AC-57); then the
 * posting service ("post last"); then the two legs in one insert; then the
 * audit row. **A step that adds a plain read before the balance breaks AC-57
 * silently**: `QaCashSourceRulesTest` and the construction test guard it.
 *
 * **A lost race is a replay or a conflict, never a key error** (AC-54): when
 * the service answers `replayed`, or refuses `idempotency_conflict`, the winner's
 * legs are re-read under a lock and the request is judged against them. A loser
 * whose amount is the whole balance never reaches the service: it reads a
 * balance that already counts the winner's transfer, so before the overdraft
 * refusal it looks for the winner's legs (a plain read, in the balance's view)
 * and answers from them; only with no legs does it refuse for the balance.
 *
 * Opens its own transaction, with one retry for an engine deadlock
 * (`attempts: 2`). Every refusal of the posting service, the period gate and
 * the chart passes through unchanged and leaves nothing written (AC-47).
 */
final class PostTransferHandler
{
    public const ACTION = 'transfer_posted';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly FinancialAccountRows $accounts,
        private readonly BankTransactionRows $legs,
        private readonly BankTransactionWriter $writer,
        private readonly AccountRows $ledgerAccounts,
        private readonly LedgerReads $ledger,
        private readonly PostingService $posting,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws FinanceRefused
     * @throws PostingRefused
     */
    public function handle(PostTransfer $command): TransferView
    {
        $this->authorize->require($command->actorId, FinancePermissions::CASH_TRANSFER);

        $actorId = $command->actorId ?? throw new LogicException('Authorization passed for a null actor.');

        $draft = TransferInput::forPost($command->body);

        $stored = $this->legs->legsOfTransferUnlocked($draft->transferId);

        if ($stored !== []) {
            return $this->answer(TransferLegs::of($stored), $draft);
        }

        $ledgerOf = $this->accounts->ledgerAccountsUnlocked([$draft->fromId, $draft->toId]);

        return $this->tenant->get()->transaction(fn (): TransferView => $this->post($draft, $ledgerOf, $actorId), 2);
    }

    /**
     * @param  array<string, string>  $ledgerOf  the peeked ledger account of each financial account
     */
    private function post(TransferDraft $draft, array $ledgerOf, string $actorId): TransferView
    {
        $this->lockLedgerAccounts($ledgerOf);

        [$from, $to] = $this->lockAccounts($draft, $ledgerOf);

        $amount = Money::format($draft->amount);

        if (! (bool) $from->allow_negative) {
            $balance = $this->ledger->balanceUnlocked((string) $from->account_id);

            if ($draft->amount->compareTo(BigDecimal::of($balance)) > 0) {
                // A race loser reads a balance that already counts the winner's transfer (the same view as the balance
                // read, AC-54): the winner's legs, if any, answer before the overdraft refusal does.
                $winner = $this->legs->legsOfTransferUnlocked($draft->transferId);

                if ($winner !== []) {
                    return $this->answer(TransferLegs::of($winner), $draft);
                }

                throw FinanceRefused::because(
                    FinanceRefusal::InsufficientBalance,
                    'The amount is more than the balance of the source account.',
                    'amount',
                    ['balance' => $balance, 'amount' => $amount],
                );
            }
        }

        try {
            $posted = $this->posting->post($this->entry($draft, $from, $to, $amount, $actorId));
        } catch (PostingRefused $refused) {
            if ($refused->reason !== PostingRefusal::IdempotencyConflict) {
                throw $refused;
            }

            return $this->lostRace($draft);
        }

        if ($posted->replayed) {
            return $this->lostRace($draft);
        }

        $now = $this->clock->timestamp();
        $outId = strtoupper((string) Str::ulid());
        $inId = strtoupper((string) Str::ulid());

        $this->writer->insertLegs([
            $this->leg($outId, $draft, BankTransactionType::TransferOut, (string) $from->id, (string) $to->id, '-'.$amount, $posted, $actorId, $now),
            $this->leg($inId, $draft, BankTransactionType::TransferIn, (string) $to->id, (string) $from->id, $amount, $posted, $actorId, $now),
        ]);

        $this->audit->record(
            FinancePermissions::MODULE,
            $actorId,
            self::ACTION,
            'transfer',
            $draft->transferId,
            null,
            [
                'from_financial_account_id' => (string) $from->id,
                'to_financial_account_id' => (string) $to->id,
                'amount' => $amount,
                'transfer_date' => $draft->transferDate,
                'reference' => $draft->reference,
                'journal_entry_id' => $posted->id,
                'journal_entry_number' => $posted->number,
            ],
        );

        return new TransferView(
            $draft->transferId,
            $draft->transferDate,
            (string) $from->id,
            (string) $to->id,
            $amount,
            '-'.$amount,
            $amount,
            $draft->reference,
            $draft->description,
            TransferStatus::Posted,
            $posted->id,
            $posted->number,
            $outId,
            $inId,
            null,
            null,
            null,
            null,
            null,
            null,
            false,
        );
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
     * first (AC-49, Ruling 9 L2).
     *
     * @param  array<string, string>  $ledgerOf
     * @return array{0: object, 1: object}
     */
    private function lockAccounts(TransferDraft $draft, array $ledgerOf): array
    {
        $ids = [$draft->fromId, $draft->toId];

        sort($ids, SORT_STRING);

        $rows = [];

        foreach ($ids as $id) {
            $rows[$id] = $this->accounts->anyForUpdate($id);
        }

        $from = FinancialAccountRefusals::usable($rows[$draft->fromId], $draft->fromId, 'from_financial_account_id');
        $to = FinancialAccountRefusals::usable($rows[$draft->toId], $draft->toId, 'to_financial_account_id');

        foreach ([$from, $to] as $row) {
            if (($ledgerOf[(string) $row->id] ?? null) !== (string) $row->account_id) {
                throw new LogicException('A financial account\'s ledger account changed under its own lock.');
            }
        }

        return [$from, $to];
    }

    /**
     * Line 1 debits the destination's ledger account, line 2 credits the
     * source's, each carrying its own account's branch (AC-45).
     */
    private function entry(TransferDraft $draft, object $from, object $to, string $amount, string $actorId): PostingRequest
    {
        return new PostingRequest(
            'bank_transaction',
            $draft->transferId,
            'transfer',
            $draft->transferDate,
            $draft->description,
            null,
            [
                new PostingLine((string) $to->account_id, $amount, '0', null, $this->dimensions($to)),
                new PostingLine((string) $from->account_id, '0', $amount, null, $this->dimensions($from)),
            ],
            $actorId,
        );
    }

    /**
     * @return array<string, string>
     */
    private function dimensions(object $account): array
    {
        return $account->branch_id === null ? [] : ['branch_id' => (string) $account->branch_id];
    }

    /**
     * @return array<string, mixed>
     */
    private function leg(
        string $id,
        TransferDraft $draft,
        BankTransactionType $type,
        string $accountId,
        string $contraId,
        string $amount,
        PostedEntry $posted,
        string $actorId,
        string $now,
    ): array {
        return [
            'id' => $id,
            'financial_account_id' => $accountId,
            'type' => $type->value,
            'transaction_date' => $draft->transferDate,
            'amount' => $amount,
            'reference' => $draft->reference,
            'contra_financial_account_id' => $contraId,
            'description' => $draft->description,
            'status' => BankTransactionStatus::Pending->value,
            'journal_entry_id' => $posted->id,
            'transfer_id' => $draft->transferId,
            'reversal_entry_id' => null,
            'reversal_date' => null,
            'reversal_reason' => null,
            'reversed_at' => null,
            'reversed_by' => null,
            'created_by' => $actorId,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    /**
     * The request came second: judge it against the winner's legs, read under a
     * lock (AC-54). No legs under an entry that exists is a broken invariant
     * (plan Ruling 7 step 8), whatever the service answered about the key.
     */
    private function lostRace(TransferDraft $draft): TransferView
    {
        $stored = $this->legs->legsOfTransferForUpdate($draft->transferId);

        if ($stored === []) {
            throw new RuntimeException('A journal entry exists under the transfer key but the transfer has no movements.');
        }

        return $this->answer(TransferLegs::of($stored), $draft);
    }

    /**
     * A stored transfer answers a request with the same payload as a replay,
     * and any other as `idempotency_conflict` (AC-51, AC-52, AC-53). Actor and
     * clock are not compared.
     */
    private function answer(TransferLegs $legs, TransferDraft $draft): TransferView
    {
        if (! $legs->matches($draft)) {
            throw FinanceRefused::because(
                FinanceRefusal::IdempotencyConflict,
                'The transfer id was used before with a different request.',
                'transfer_id',
                ['transfer_id' => $draft->transferId],
            );
        }

        $entryIds = array_values(array_filter([$legs->entryId(), $legs->out->reversal_entry_id === null ? null : (string) $legs->out->reversal_entry_id]));

        return TransferView::fromLegs($legs, $this->ledger->numbersUnlocked($entryIds), true);
    }
}
