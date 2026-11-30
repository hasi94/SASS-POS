<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\PostBankTransaction;

use Brick\Math\BigDecimal;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Contracts\Finance\ChartOfAccounts;
use Flexipos\Contracts\Finance\FinancialAccountType;
use Flexipos\Contracts\Finance\PostedEntry;
use Flexipos\Contracts\Finance\PostingLine;
use Flexipos\Contracts\Finance\PostingRefusal;
use Flexipos\Contracts\Finance\PostingRefused;
use Flexipos\Contracts\Finance\PostingRequest;
use Flexipos\Contracts\Finance\PostingService;
use Flexipos\Finance\Accounts\AccountRows;
use Flexipos\Finance\Cash\BankTransactionDraft;
use Flexipos\Finance\Cash\BankTransactionInput;
use Flexipos\Finance\Cash\BankTransactionRecord;
use Flexipos\Finance\Cash\BankTransactionRows;
use Flexipos\Finance\Cash\BankTransactionStatus;
use Flexipos\Finance\Cash\BankTransactionType;
use Flexipos\Finance\Cash\BankTransactionView;
use Flexipos\Finance\Cash\BankTransactionWriter;
use Flexipos\Finance\Cash\CounterAccountRule;
use Flexipos\Finance\Cash\FinancialAccountRefusals;
use Flexipos\Finance\Cash\FinancialAccountRows;
use Flexipos\Finance\Cash\LedgerAccountCheck;
use Flexipos\Finance\Cash\Money;
use Flexipos\Finance\Cash\MovementDirection;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Journal\JournalRows;
use Flexipos\Finance\Journal\LedgerReads;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Support\Authorize;
use Flexipos\Finance\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Database\UniqueConstraintViolationException;
use LogicException;
use RuntimeException;

/**
 * Post a bank transaction (T-043 plan Rulings 5 and 7, AC-1 to AC-38, D-21,
 * D-35, D-36).
 *
 * **The fixed order**: `finance.cash.transact` first, before the body is read;
 * the head of the request (unknown keys, the id, the financial account, the
 * type); for an adjustment `finance.cash.adjust`, **before any further field
 * is read and before any read of Finance** (AC-56); the rest of the pure checks
 * ({@see BankTransactionInput::rest()}). Then the **replay look-up, outside any
 * transaction**: a transaction already stored is answered from its stored row
 * and the two lines of its entry without a state check, so it still succeeds
 * after its period closed or an account was deactivated (AC-27). One peek, the
 * ledger account of the financial account, is made there too.
 *
 * **Inside the transaction, the lock order of Ruling 7**: the ledger account and
 * the counter account shared, ascending, judging nothing (L1); the financial
 * account `FOR UPDATE` (L2); then the movement looked up **again, as a plain
 * read, which is the first consistent read of the transaction** and so sees
 * every winner that committed while this request waited for the account. A
 * request that lost a same-id race is answered there, as the replay or the
 * conflict, before any state check: never refused for the balance, the
 * account's state or the type (AC-32). Only then the account's state, the
 * type-for-account rule, the counter account and its type table, the overdraft
 * rule (money out, a plain read of the balance after the same view), the
 * posting service, the movement insert and the audit row.
 *
 * **A step that adds a plain read before the second look breaks AC-32, AC-35
 * and AC-36 silently**: `QaBankTransactionSourceRulesTest` and the construction
 * test guard it.
 *
 * **A peek that missed the financial account** (it was created between the peek
 * and the lock, the T-043 review S-2): the transaction cannot lock the ledger
 * account now without breaking the order, so `post()` answers null having written
 * nothing, and `handle()` peeks again and runs the transaction once more. The
 * retry is made once; a second miss is a `RuntimeException` (the ledger account
 * of an existing financial account is immutable, so a second miss is corrupt
 * data, not a race).
 *
 * **The races** (Ruling 7 item 6). Same id, same account: the loser waits at L2
 * and answers from the second look. Same id, same type, different accounts: the
 * posting service's savepoint loses on the journal key and answers a replay or a
 * conflict, which {@see self::lostRace()} judges against the winner's row, read
 * under a lock. Same id, different types, different accounts: both entries post
 * (the purposes differ) and the loser's movement insert collides on the primary
 * key; the framework rolls the whole transaction back and {@see self::handle()}
 * answers from the winner's row. A duplicate-key error never reaches the caller
 * for this id. An entry under the key with no movement under the id is corrupt
 * data: a `RuntimeException`, never a replay or a refusal (AC-33).
 *
 * Opens its own transaction, with one retry for an engine deadlock
 * (`attempts: 2`). Every refusal of the posting service, the period gate and the
 * chart passes through unchanged and leaves nothing written (AC-22).
 */
final class PostBankTransactionHandler
{
    public const ACTION = 'bank_transaction_posted';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly FinancialAccountRows $accounts,
        private readonly BankTransactionRows $movements,
        private readonly BankTransactionWriter $writer,
        private readonly AccountRows $ledgerAccounts,
        private readonly JournalRows $entries,
        private readonly LedgerReads $ledger,
        private readonly ChartOfAccounts $chart,
        private readonly PostingService $posting,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws FinanceRefused
     * @throws PostingRefused
     */
    public function handle(PostBankTransaction $command): BankTransactionView
    {
        $this->authorize->require($command->actorId, FinancePermissions::CASH_TRANSACT);

        $actorId = $command->actorId ?? throw new LogicException('Authorization passed for a null actor.');

        $head = BankTransactionInput::head($command->body);

        if ($head->type === BankTransactionType::Adjustment) {
            $this->authorize->require($actorId, FinancePermissions::CASH_ADJUST);
        }

        $draft = BankTransactionInput::rest($head, $command->body);

        $stored = $this->movements->byIdUnlocked($draft->bankTransactionId);

        if ($stored !== null) {
            return $this->answer($stored, $draft);
        }

        $ledgerOf = $this->accounts->ledgerAccountsUnlocked([$draft->financialAccountId]);

        try {
            $attempt = fn (array $peeked): ?BankTransactionView => $this->tenant->get()->transaction(fn (): ?BankTransactionView => $this->post($draft, $peeked, $actorId), 2);

            // A peek that found no financial account while the locked read finds one (it was created in between) cannot be
            // repaired inside the transaction: its ledger account was not locked first, and locking it now would break the
            // order. `post()` writes nothing before that point and answers null; one fresh peek, then one more attempt. A
            // second miss cannot be a creation race (the id exists and its ledger account is immutable): corrupt data.
            return $attempt($ledgerOf)
                ?? $attempt($this->accounts->ledgerAccountsUnlocked([$draft->financialAccountId]))
                ?? throw new RuntimeException('The ledger account of financial account ['.$draft->financialAccountId.'] was missed by two peeks although the account exists.');
        } catch (UniqueConstraintViolationException $collision) {
            // Same id, another type, another account: the winner's movement holds the primary key. The transaction was
            // rolled back with the loser's own entry; the winner's row, committed, answers (AC-32).
            $winner = $this->movements->byIdUnlocked($draft->bankTransactionId);

            if ($winner === null) {
                throw $collision;
            }

            return $this->answer($winner, $draft);
        }
    }

    /**
     * @param  array<string, string>  $ledgerOf  the peeked ledger account of the financial account
     * @return ?BankTransactionView null only when the peek found no financial account and the locked read did: nothing has
     *                              been written, and the caller peeks again
     */
    private function post(BankTransactionDraft $draft, array $ledgerOf, string $actorId): ?BankTransactionView
    {
        $peeked = $ledgerOf[$draft->financialAccountId] ?? null;

        // L1: the financial account's ledger account and the counter account, shared, ascending, judging nothing. Both come
        // before the financial account's row so every Finance path is "accounts, then financial accounts" (Ruling 7 item 1);
        // a peek that found no account has nothing to lock.
        $accountIds = array_values(array_unique(array_filter([$peeked, $draft->counterAccountId])));

        sort($accountIds, SORT_STRING);

        foreach ($accountIds as $accountId) {
            $this->ledgerAccounts->anySharedLock($accountId);
        }

        // L2: the financial account, for update.
        $account = $this->accounts->anyForUpdate($draft->financialAccountId);

        // The second look: a plain read, the first consistent read of this transaction, made after the account's lock was
        // granted. A winner that committed while this request waited is seen here and answers before any state check.
        $winner = $this->movements->byIdUnlocked($draft->bankTransactionId);

        if ($winner !== null) {
            return $this->answer($winner, $draft);
        }

        $account = FinancialAccountRefusals::usable($account, $draft->financialAccountId, 'financial_account_id');

        if ($peeked !== (string) $account->account_id) {
            // The peek found no account and the lock did: a creation committed between them. Nothing was written; retry.
            if ($peeked === null) {
                return null;
            }

            throw new LogicException('A financial account\'s ledger account changed under its own lock.');
        }

        $this->assertTypeAllowed($draft, $account);

        $counter = LedgerAccountCheck::postable($this->chart, $draft->counterAccountId, 'counter_account_id');
        CounterAccountRule::assert($draft->type, $draft->direction, $counter);

        $amount = Money::format($draft->amount);

        if ($draft->direction === MovementDirection::Out && ! (bool) $account->allow_negative) {
            $balance = $this->ledger->balanceUnlocked((string) $account->account_id);

            if ($draft->amount->compareTo(BigDecimal::of($balance)) > 0) {
                throw FinanceRefused::because(
                    FinanceRefusal::InsufficientBalance,
                    'The amount is more than the balance of the financial account.',
                    'amount',
                    ['balance' => $balance, 'amount' => $amount],
                );
            }
        }

        try {
            $posted = $this->posting->post($this->entry($draft, $account, $amount, $actorId));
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
        $signed = $draft->signedAmount();

        $this->writer->insertTransaction([
            'id' => $draft->bankTransactionId,
            'financial_account_id' => $draft->financialAccountId,
            'type' => $draft->type->value,
            'transaction_date' => $draft->transactionDate,
            'amount' => $signed,
            'reference' => $draft->reference,
            'contra_financial_account_id' => null,
            'description' => $draft->description,
            'status' => BankTransactionStatus::Pending->value,
            'journal_entry_id' => $posted->id,
            'transfer_id' => null,
            'reversal_entry_id' => null,
            'reversal_date' => null,
            'reversal_reason' => null,
            'reversed_at' => null,
            'reversed_by' => null,
            'created_by' => $actorId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // No description and no bank detail in the audit row (AC-59, AC-60).
        $this->audit->record(
            FinancePermissions::MODULE,
            $actorId,
            self::ACTION,
            'bank_transaction',
            $draft->bankTransactionId,
            null,
            [
                'financial_account_id' => $draft->financialAccountId,
                'type' => $draft->type->value,
                'amount' => $signed,
                'transaction_date' => $draft->transactionDate,
                'counter_account_id' => $draft->counterAccountId,
                'reference' => $draft->reference,
                'journal_entry_id' => $posted->id,
                'journal_entry_number' => $posted->number,
            ],
        );

        return $this->created($draft, $posted, $signed, $actorId, $now);
    }

    /**
     * The type must be one the financial account's own type takes (AC-3, D-3),
     * judged on the row read under its lock.
     */
    private function assertTypeAllowed(BankTransactionDraft $draft, object $account): void
    {
        $accountType = FinancialAccountType::tryFrom((string) $account->type);

        if ($accountType !== null && $draft->type->allowedOn($accountType)) {
            return;
        }

        throw FinanceRefused::because(
            FinanceRefusal::TransactionTypeNotAllowed,
            'A '.$draft->type->value.' cannot be posted on a financial account of type '.(string) $account->type.'.',
            'type',
            [
                'financial_account_type' => (string) $account->type,
                'allowed' => $accountType === null ? [] : BankTransactionType::allowedFor($accountType),
            ],
        );
    }

    /**
     * Money in debits the financial account's ledger account on line 1 and credits
     * the counter account on line 2; money out is the other way round. Both lines
     * carry the financial account's branch (AC-19, D-10).
     */
    private function entry(BankTransactionDraft $draft, object $account, string $amount, string $actorId): PostingRequest
    {
        $dimensions = $account->branch_id === null ? [] : ['branch_id' => (string) $account->branch_id];
        $ledger = (string) $account->account_id;

        $lines = $draft->direction === MovementDirection::In
            ? [
                new PostingLine($ledger, $amount, '0', null, $dimensions),
                new PostingLine($draft->counterAccountId, '0', $amount, null, $dimensions),
            ]
            : [
                new PostingLine($draft->counterAccountId, $amount, '0', null, $dimensions),
                new PostingLine($ledger, '0', $amount, null, $dimensions),
            ];

        return new PostingRequest(
            'bank_transaction',
            $draft->bankTransactionId,
            $draft->type->value,
            $draft->transactionDate,
            $draft->description,
            null,
            $lines,
            $actorId,
        );
    }

    private function created(BankTransactionDraft $draft, PostedEntry $posted, string $signed, string $actorId, string $now): BankTransactionView
    {
        return new BankTransactionView(
            $draft->bankTransactionId,
            $draft->financialAccountId,
            $draft->type->value,
            $signed,
            $draft->transactionDate,
            $draft->counterAccountId,
            $draft->reference,
            $draft->description,
            BankTransactionStatus::Pending->value,
            $posted->id,
            $posted->number,
            $actorId,
            $now,
            null,
            null,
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
     * The request came second: judge it against the winner's movement, read
     * under a lock (AC-32). An entry under the key with no movement is a broken
     * invariant (AC-33), whatever the service answered about the key.
     */
    private function lostRace(BankTransactionDraft $draft): BankTransactionView
    {
        $stored = $this->movements->byIdForUpdate($draft->bankTransactionId);

        if ($stored === null) {
            throw new RuntimeException('A journal entry exists under the bank transaction key but no movement carries the id.');
        }

        return $this->answer($stored, $draft);
    }

    /**
     * A stored movement answers a request with the same payload as a replay,
     * and any other as `idempotency_conflict` (AC-27, AC-28, AC-31). A transfer
     * leg is a conflict at once, and no line of it is read. Actor and clock are
     * not compared.
     */
    private function answer(object $stored, BankTransactionDraft $draft): BankTransactionView
    {
        if (BankTransactionRecord::isTransferRow($stored)) {
            throw $this->conflict($draft);
        }

        $record = BankTransactionRecord::of($stored, $this->entries->linesOfEntryUnlocked((string) $stored->journal_entry_id));

        if (! $record->matches($draft)) {
            throw $this->conflict($draft);
        }

        $entryIds = array_values(array_filter([$record->entryId(), $record->reversalEntryId()]));

        return BankTransactionView::fromRecord($record, $this->ledger->numbersUnlocked($entryIds), true);
    }

    private function conflict(BankTransactionDraft $draft): FinanceRefused
    {
        return FinanceRefused::because(
            FinanceRefusal::IdempotencyConflict,
            'The bank transaction id was used before with a different request.',
            'bank_transaction_id',
            ['bank_transaction_id' => $draft->bankTransactionId],
        );
    }
}
