<?php

declare(strict_types=1);

namespace Flexipos\Finance\Features\PayExpense;

use Brick\Math\BigDecimal;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Contracts\Finance\PostingLine;
use Flexipos\Contracts\Finance\PostingRefusal;
use Flexipos\Contracts\Finance\PostingRefused;
use Flexipos\Contracts\Finance\PostingRequest;
use Flexipos\Contracts\Finance\PostingService;
use Flexipos\Finance\Accounts\AccountRows;
use Flexipos\Finance\Cash\BankTransactionStatus;
use Flexipos\Finance\Cash\BankTransactionType;
use Flexipos\Finance\Cash\BankTransactionWriter;
use Flexipos\Finance\Cash\FinancialAccountRefusals;
use Flexipos\Finance\Cash\FinancialAccountRows;
use Flexipos\Finance\Cash\Money;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Expenses\ExpenseInput;
use Flexipos\Finance\Expenses\ExpensePaymentRows;
use Flexipos\Finance\Expenses\ExpensePaymentStatus;
use Flexipos\Finance\Expenses\ExpensePaymentWriter;
use Flexipos\Finance\Expenses\ExpenseReads;
use Flexipos\Finance\Expenses\ExpenseRecord;
use Flexipos\Finance\Expenses\ExpenseRefusals;
use Flexipos\Finance\Expenses\ExpenseRows;
use Flexipos\Finance\Expenses\ExpenseStatus;
use Flexipos\Finance\Expenses\ExpenseText;
use Flexipos\Finance\Expenses\ExpenseView;
use Flexipos\Finance\Expenses\ExpenseWriter;
use Flexipos\Finance\Expenses\PaymentDraft;
use Flexipos\Finance\Journal\LedgerReads;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Support\Authorize;
use Flexipos\Finance\Support\TenantConnection;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;

/**
 * Pay an approved expense from a financial account (T-046 plan Ruling 9, AC-32
 * to AC-47, AC-60, AC-62 to AC-64, D-9 to D-12, D-14).
 *
 * **The fixed order**: `finance.expenses.pay` first, before the body is read; the
 * actor folded to upper case; the pure checks of {@see ExpenseInput::forPay()}.
 * Then, **outside any transaction**, the replay look-up (a payment already stored
 * is answered without any state check, so it still succeeds after the period
 * closed or the account was deactivated, AC-39), and two peeks: the financial
 * account's ledger account, and the expense joined to its category (id, code and
 * the category's account), to know which accounts to lock.
 *
 * **Inside the transaction, the lock order of Ruling 11**: the ledger account and
 * the category's account shared, ascending, judging nothing (L1); the financial
 * account `FOR UPDATE` (L2); the expense `FOR UPDATE`, only when the peek found
 * it (L3). Then the payment looked up **again, as a plain read, which is the
 * first consistent read of the transaction** and so sees every winner that
 * committed while this request waited: a request that lost a same-id race is
 * answered there, as the replay or the conflict, before any state or balance
 * check (AC-41). Only then the expense's existence and status, the financial
 * account's state, the overdraft rule (a plain read of the balance after the same
 * view), the posting service, the movement, the payment and the expense flip, and
 * the audit row.
 *
 * **A step that adds a plain read before the second look breaks AC-41 and AC-43
 * silently**: `QaExpenseSourceRulesTest` and the construction test guard it.
 *
 * **A peek that missed a row** (the expense or the financial account was created
 * between the peek and the lock): the transaction cannot lock what it did not
 * know to lock without breaking the order, so `pay()` answers null having written
 * nothing, and `handle()` peeks again and runs the transaction once more. No lock
 * is ever taken over a row that did not exist at the peek. A second miss is a
 * `RuntimeException`: a locked expense whose category differs from the peek is
 * corrupt data too (the category's account cannot change while an expense names
 * it, AC-6).
 *
 * **The races** (Ruling 9 items 7 and 9). Same payment id: the loser waits at the
 * financial account's lock and answers from the second look. Same id, both looks
 * missed: the posting service answers a replay or `idempotency_conflict` for the
 * key and {@see self::lostRace()} judges it against the winner's row, read under a
 * lock. An entry under the key with no payment under the id is corrupt data: a
 * `RuntimeException`, never a replay or a refusal (AC-42). A unique-key collision
 * of the payment row (the payment id, the expense, the movement) rolls the
 * transaction back and {@see self::handle()} answers from the winner's row or, when
 * the expense is no longer approved, as `invalid_expense_status`; a duplicate-key
 * error never reaches the caller (AC-37, AC-41).
 *
 * The entry carries no caller free text: its description is the fixed words and
 * the category's code ({@see ExpenseText}); the caller's reference lives on the
 * payment and the movement only (D-18).
 *
 * Opens its own transaction, with one retry for an engine deadlock
 * (`attempts: 2`). Every refusal of the posting service, the period gate and the
 * chart passes through unchanged and leaves nothing written (AC-38).
 */
final class PayExpenseHandler
{
    public const ACTION = 'expense_paid';

    public function __construct(
        private readonly TenantConnection $tenant,
        private readonly Authorize $authorize,
        private readonly FinancialAccountRows $accounts,
        private readonly AccountRows $ledgerAccounts,
        private readonly ExpenseRows $expenses,
        private readonly ExpensePaymentRows $payments,
        private readonly ExpensePaymentWriter $paymentWriter,
        private readonly ExpenseWriter $expenseWriter,
        private readonly BankTransactionWriter $movementWriter,
        private readonly ExpenseReads $reads,
        private readonly LedgerReads $ledger,
        private readonly PostingService $posting,
        private readonly RunnerClock $clock,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * @throws FinanceRefused
     * @throws PostingRefused
     */
    public function handle(PayExpense $command): ExpenseView
    {
        $this->authorize->require($command->actorId, FinancePermissions::EXPENSES_PAY);

        $actorId = strtoupper($command->actorId ?? throw new LogicException('Authorization passed for a null actor.'));

        $draft = ExpenseInput::forPay($command->body);

        $stored = $this->payments->byIdUnlocked($draft->paymentId);

        if ($stored !== null) {
            return $this->answer($stored, $draft);
        }

        try {
            // Each attempt peeks afresh, outside its transaction. A peek that missed a row the locked read then finds cannot be
            // repaired inside the transaction (that row's accounts were not locked first), so `pay()` writes nothing and answers
            // null: one more attempt, then corrupt data (Ruling 9 item 6).
            $attempt = function () use ($draft, $actorId): ?ExpenseView {
                $ledgerOf = $this->accounts->ledgerAccountsUnlocked([$draft->financialAccountId]);
                $peek = $this->expenses->payPeekUnlocked($draft->expenseId);

                return $this->tenant->get()->transaction(fn (): ?ExpenseView => $this->pay($draft, $ledgerOf, $peek, $actorId), 2);
            };

            $view = $attempt();
            $view ??= $attempt();

            return $view ?? throw new RuntimeException('A row of expense payment ['.$draft->paymentId.'] was missed by two peeks although it exists.');
        } catch (UniqueConstraintViolationException $collision) {
            $winner = $this->payments->byIdUnlocked($draft->paymentId);

            if ($winner !== null) {
                return $this->answer($winner, $draft);
            }

            $expense = $this->expenses->byIdUnlocked($draft->expenseId);

            if ($expense !== null && ExpenseStatus::from((string) $expense->status) !== ExpenseStatus::Approved) {
                throw ExpenseRefusals::invalidStatus(ExpenseStatus::from((string) $expense->status), [ExpenseStatus::Approved]);
            }

            throw $collision;
        }
    }

    /**
     * @param  array<string, string>  $ledgerOf  the peeked ledger account of the financial account
     * @param  ?object  $peek  the peeked `{category_id, category_code, account_id}`, or null when the expense was not there
     * @return ?ExpenseView null only when a peek missed a row the locked read finds: nothing has been written, and the caller
     *                      peeks again
     */
    private function pay(PaymentDraft $draft, array $ledgerOf, ?object $peek, string $actorId): ?ExpenseView
    {
        $peekedLedger = $ledgerOf[$draft->financialAccountId] ?? null;
        $peekedCategoryAccount = $peek === null ? null : (string) $peek->account_id;

        // L1: the financial account's ledger account and the category's account, shared, ascending, judging nothing. Both
        // come before the financial account's row so every Finance path is "accounts, then financial accounts"; a peek that
        // found nothing has nothing to lock.
        $accountIds = array_values(array_unique(array_filter([$peekedLedger, $peekedCategoryAccount])));

        sort($accountIds, SORT_STRING);

        foreach ($accountIds as $accountId) {
            $this->ledgerAccounts->anySharedLock($accountId);
        }

        // L2: the financial account, for update.
        $account = $this->accounts->anyForUpdate($draft->financialAccountId);

        // L3: the expense, for update, only when the peek found it: a locking read of a row that was not there takes a gap lock
        // and protects nothing (lesson 6).
        $locked = $peek === null ? null : $this->expenses->byIdForUpdate($draft->expenseId);

        // The second look: a plain read, the first consistent read of this transaction, made after every lock was granted. A
        // winner that committed while this request waited is seen here and answers before any state or balance check.
        $winner = $this->payments->byIdUnlocked($draft->paymentId);

        if ($winner !== null) {
            return $this->answer($winner, $draft);
        }

        if ($peek === null) {
            if ($this->expenses->byIdUnlocked($draft->expenseId) === null) {
                throw ExpenseRefusals::notFound($draft->expenseId);
            }

            // The expense was created between the peek and the lock: its category's account was not locked first. Retry.
            return null;
        }

        if ($locked === null) {
            return null;
        }

        if (strtoupper((string) $locked->category_id) !== strtoupper((string) $peek->category_id)) {
            throw new RuntimeException('The category of expense ['.$draft->expenseId.'] changed under its own lock.');
        }

        $status = ExpenseStatus::from((string) $locked->status);

        if ($status !== ExpenseStatus::Approved) {
            throw ExpenseRefusals::invalidStatus($status, [ExpenseStatus::Approved]);
        }

        $account = FinancialAccountRefusals::usable($account, $draft->financialAccountId, 'financial_account_id');

        if ($peekedLedger !== (string) $account->account_id) {
            // The peek found no account and the lock did: a creation committed between them. Nothing was written; retry.
            if ($peekedLedger === null) {
                return null;
            }

            throw new LogicException('A financial account\'s ledger account changed under its own lock.');
        }

        $amount = Money::stored($locked->amount);

        if (! (bool) $account->allow_negative) {
            $balance = $this->ledger->balanceUnlocked((string) $account->account_id);

            if (BigDecimal::of($amount)->compareTo(BigDecimal::of($balance)) > 0) {
                throw FinanceRefused::because(
                    FinanceRefusal::InsufficientBalance,
                    'The amount is more than the balance of the financial account.',
                    'financial_account_id',
                    ['balance' => $balance, 'amount' => $amount],
                );
            }
        }

        $code = (string) $peek->category_code;

        try {
            $posted = $this->posting->post($this->entry($draft, $locked, $account, (string) $peek->account_id, $code, $amount, $actorId));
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
        $movementId = strtoupper((string) Str::ulid());

        // In foreign-key order: the movement, then the payment that names it and the entry, then the expense flip.
        $this->movementWriter->insertTransaction([
            'id' => $movementId,
            'financial_account_id' => $draft->financialAccountId,
            'type' => BankTransactionType::ExpensePayment->value,
            'transaction_date' => $draft->paymentDate,
            'amount' => '-'.$amount,
            'reference' => $draft->reference,
            'contra_financial_account_id' => null,
            'description' => ExpenseText::paymentEntry($code),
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

        $this->paymentWriter->insert([
            'id' => $draft->paymentId,
            'expense_id' => $draft->expenseId,
            'financial_account_id' => $draft->financialAccountId,
            'payment_date' => $draft->paymentDate,
            'amount' => $amount,
            'reference' => $draft->reference,
            'status' => ExpensePaymentStatus::Paid->value,
            'bank_transaction_id' => $movementId,
            'journal_entry_id' => $posted->id,
            'created_by' => $actorId,
            'reversal_entry_id' => null,
            'reversal_date' => null,
            'reversal_reason' => null,
            'reversed_at' => null,
            'reversed_by' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $changed = $this->expenseWriter->markPaid($draft->expenseId, $now);

        if ($changed !== 1) {
            throw new RuntimeException("Paying expense [{$draft->expenseId}] changed {$changed} rows instead of 1.");
        }

        // No description and no bank detail in the audit row (AC-62).
        $this->audit->record(
            FinancePermissions::MODULE,
            $actorId,
            self::ACTION,
            'expense',
            $draft->expenseId,
            null,
            [
                'expense_payment_id' => $draft->paymentId,
                'financial_account_id' => $draft->financialAccountId,
                'payment_date' => $draft->paymentDate,
                'amount' => $amount,
                'reference' => $draft->reference,
                'journal_entry_id' => $posted->id,
                'journal_entry_number' => $posted->number,
                'bank_transaction_id' => $movementId,
            ],
        );

        return $this->reads->viewUnlocked($draft->expenseId, false);
    }

    /**
     * Line 1 debits the category's expense account with the expense's branch,
     * line 2 credits the financial account's ledger account with that account's
     * branch, if any (AC-36, D-10): the line shape of a money-out, so the
     * movement's counter account reads back from line 1.
     */
    private function entry(PaymentDraft $draft, object $expense, object $account, string $categoryAccount, string $code, string $amount, string $actorId): PostingRequest
    {
        return new PostingRequest(
            'expense_payment',
            $draft->paymentId,
            'payment',
            $draft->paymentDate,
            ExpenseText::paymentEntry($code),
            null,
            [
                new PostingLine($categoryAccount, $amount, '0', null, ['branch_id' => (string) $expense->branch_id]),
                new PostingLine((string) $account->account_id, '0', $amount, null, $account->branch_id === null ? [] : ['branch_id' => (string) $account->branch_id]),
            ],
            $actorId,
        );
    }

    /**
     * The request came second: judge it against the winner's payment, read under
     * a lock (AC-41). An entry under the key with no payment is a broken
     * invariant (AC-42), whatever the service answered about the key.
     */
    private function lostRace(PaymentDraft $draft): ExpenseView
    {
        $stored = $this->payments->byIdForUpdate($draft->paymentId);

        if ($stored === null) {
            throw new RuntimeException('A journal entry exists under the expense payment key but no payment carries the id.');
        }

        return $this->answer($stored, $draft);
    }

    /**
     * A stored payment answers a request with the same payload as a replay, and
     * any other as `idempotency_conflict` (AC-39). The view is the expense's
     * present state, so a reversed payment answers as `cancelled` (AC-40). The
     * view raises the corruption error when the movement is missing or the entry
     * is not its two lines (AC-42). Actor and clock are not compared.
     */
    private function answer(object $stored, PaymentDraft $draft): ExpenseView
    {
        if (! ExpenseRecord::paymentMatches($stored, $draft)) {
            throw FinanceRefused::because(
                FinanceRefusal::IdempotencyConflict,
                'The expense payment id was used before with a different request.',
                'expense_payment_id',
                ['expense_payment_id' => $draft->paymentId],
            );
        }

        return $this->reads->viewUnlocked((string) $stored->expense_id, true);
    }
}
