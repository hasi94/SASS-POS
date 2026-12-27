<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Features\ReverseBankTransaction;

use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Finance\AccountRefusal;
use Flexipos\Contracts\Finance\AccountRefused;
use Flexipos\Contracts\Finance\FinancialAccounts;
use Flexipos\Contracts\Finance\PeriodRefusal;
use Flexipos\Contracts\Finance\PostingRefusal;
use Flexipos\Contracts\Finance\PostingRefused;
use Flexipos\Contracts\Finance\PostingService;
use Flexipos\Contracts\Finance\ReversalRequest;
use Flexipos\Finance\Cash\BankTransactionRows;
use Flexipos\Finance\Cash\BankTransactionView;
use Flexipos\Finance\Cash\BankTransactionWriter;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Features\PostBankTransaction\PostBankTransaction;
use Flexipos\Finance\Features\PostBankTransaction\PostBankTransactionHandler;
use Flexipos\Finance\Features\PostTransfer\PostTransfer;
use Flexipos\Finance\Features\PostTransfer\PostTransferHandler;
use Flexipos\Finance\Features\ReverseBankTransaction\ReverseBankTransaction;
use Flexipos\Finance\Features\ReverseBankTransaction\ReverseBankTransactionHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Support\TenantConnection;
use Flexipos\Finance\Tests\Support\BankTransactionSeed;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\ExpenseSeed;
use Flexipos\Finance\Tests\Support\FinanceRefusals;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-043 plan step D1 - ReverseBankTransaction (AC-39 to AC-48 except
| [ENGINE], AC-57, AC-59, and the construction of plan Ruling 7 on the
| stand-in)
|--------------------------------------------------------------------------
|
| The handler owns the transaction: every call is made outside one. The bank
| account holds 100.0000 in the ledger before each test on January 10th and the
| till holds 50.0000. Transactions are posted by the real post handler, so a
| reversal is judged against what that handler writes; `reconciled`, `cleared`
| and the raw cases are made by rewriting a stored row. `cashWorld()` is called
| once per test.
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/cash-fixture.php';
require_once __DIR__.'/../../Support/expense-fixture.php';

beforeEach(function () {
    AccessTenantFixture::boot();
    financeEnterTenant();
    app()->instance(RunnerClock::class, RunnerClock::fixedAt('2026-11-10 10:00:00.000'));
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/** The lowest and highest ULIDs the framework accepts: any generated account id sorts between them. */
const RBT_LOW = '00000000000000000000000001';
const RBT_HIGH = '7ZZZZZZZZZZZZZZZZZZZZZZZZZ';

/**
 * @param  array<array-key, mixed>  $body
 */
function rbtReverse(?string $actor, array $body): BankTransactionView
{
    return app(ReverseBankTransactionHandler::class)->handle(new ReverseBankTransaction($body, $actor));
}

/**
 * @param  array<array-key, mixed>  $body
 */
function rbtPost(?string $actor, array $body): BankTransactionView
{
    return app(PostBankTransactionHandler::class)->handle(new PostBankTransaction($body, $actor));
}

/**
 * The bank account (100.0000, company-wide), the till (50.0000, branch-scoped), the counter ledger accounts of every kind
 * and the callers.
 *
 * @return array<string, mixed>
 */
function rbtWorld(): array
{
    $w = cashWorld();
    $branch = strtoupper(AccessSeed::branch());

    CashSeed::entry($w['periods'][1], '2026-01-10', [[$w['bank'], '100.0000', '0.0000'], [$w['equity'], '0.0000', '100.0000']]);
    CashSeed::entry($w['periods'][1], '2026-01-10', [[$w['cash'], '50.0000', '0.0000'], [$w['equity'], '0.0000', '50.0000']]);

    return [
        'w' => $w,
        'branch' => $branch,
        'bank' => CashSeed::financialAccount($w['bank'], ['code' => 'BANK', 'type' => 'bank']),
        'till' => CashSeed::financialAccount($w['cash'], ['code' => 'TILL', 'branch_id' => $branch]),
        'capital' => $w['equity'],
        'loan' => FinanceSeed::account('2500', ['type' => 'liability', 'normal_balance' => 'credit', 'subtype' => 'long_term_liability']),
        'income' => FinanceSeed::account('4100', ['type' => 'revenue', 'normal_balance' => 'credit', 'subtype' => 'other_income']),
        'expense' => FinanceSeed::account('6100', ['type' => 'expense', 'normal_balance' => 'debit', 'subtype' => 'operating_expense']),
        'poster' => FinanceSeed::actor('rbt-poster', FinancePermissions::CASH_TRANSACT, FinancePermissions::CASH_ADJUST),
        'actor' => FinanceSeed::actor('rbt-reverser', FinancePermissions::CASH_REVERSE),
        'periodAdjuster' => FinanceSeed::actor('rbt-period', FinancePermissions::CASH_REVERSE, FinancePermissions::PERIODS_POST_ADJUSTMENT),
    ];
}

/**
 * Post a deposit on the bank account by the real handler (or what `$over` makes it) and return the request body.
 *
 * @param  array<string, mixed>  $x
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function rbtPosted(array $x, array $over = []): array
{
    $body = array_merge([
        'bank_transaction_id' => strtoupper((string) Str::ulid()),
        'financial_account_id' => $x['bank'],
        'type' => 'deposit',
        'amount' => '30',
        'transaction_date' => '2026-03-15',
        'counter_account_id' => $x['capital'],
    ], $over);

    rbtPost($x['poster'], $body);

    return $body;
}

/**
 * @param  array<string, mixed>  $body  a posted transaction's request
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function rbtRequest(array $body, array $over = []): array
{
    return array_merge(['bank_transaction_id' => $body['bank_transaction_id'], 'reversal_date' => '2026-03-20', 'reason' => 'Entered twice'], $over);
}

/**
 * @param  array<array-key, mixed>  $body
 */
function rbtRefusal(?string $actor, array $body): FinanceRefused|PostingRefused|AccountRefused
{
    return cashRefusal(fn () => rbtReverse($actor, $body));
}

function rbtBalance(string $financialAccountId): string
{
    return app(FinancialAccounts::class)->balance($financialAccountId);
}

/**
 * @return array<string, mixed>
 */
function rbtRow(string $id): array
{
    return (array) BankTransactionSeed::row($id);
}

/**
 * @return list<array<string, mixed>>
 */
function rbtAudit(): array
{
    return FinanceSeed::connection()->table('audit_logs')->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all();
}

/**
 * Account id to `[debit, credit]` of an entry's lines.
 *
 * @return array<string, array{0: float, 1: float}>
 */
function rbtLinesByAccount(string $entryId): array
{
    $byAccount = [];

    foreach (FinanceSeed::connection()->table('journal_lines')->where('entry_id', $entryId)->orderBy('line_no')->get() as $line) {
        $byAccount[strtoupper((string) $line->account_id)] = [(float) $line->debit, (float) $line->credit];
    }

    return $byAccount;
}

// ------------------------------------------------------------------ AC-40: what a reversal does

it('reverses a transaction of each type: one reversal entry with the sides swapped, the movement cancelled, no new movement, the balance restored (AC-40, AC-59)', function (string $type, ?string $direction, string $account, string $counter, string $amount) {
    $x = rbtWorld();
    $body = rbtPosted($x, [
        'type' => $type, 'financial_account_id' => $x[$account], 'counter_account_id' => $x[$counter], 'amount' => $amount,
        'reference' => 'REF-1', 'description' => 'Reason text',
    ] + ($direction === null ? [] : ['direction' => $direction]));
    $id = $body['bank_transaction_id'];

    $before = rbtRow($id);
    $balance = rbtBalance($x[$account]);
    $original = (array) FinanceSeed::connection()->table('journal_entries')->where('source_id', $id)->first();
    $movements = FinanceSeed::connection()->table('bank_transactions')->count();

    $view = rbtReverse($x['actor'], rbtRequest($body));

    $after = rbtRow($id);
    $reversal = (array) FinanceSeed::connection()->table('journal_entries')->where('reversal_of_id', $original['id'])->first();
    $now = '2026-11-10 10:00:00.000';

    // The movement: only the status and the reversal record changed.
    expect(array_diff_assoc($after, $before))->toEqual([
        'status' => 'cancelled', 'reversal_entry_id' => $reversal['id'], 'reversal_date' => '2026-03-20', 'reversal_reason' => 'Entered twice',
        'reversed_at' => $now, 'reversed_by' => $x['actor'],
    ])->and(FinanceSeed::connection()->table('bank_transactions')->count())->toBe($movements);

    // The ledger: the original is reversed, one reversal entry exists, its lines are the original's with debit and credit swapped.
    $swapped = array_map(static fn (array $pair): array => [$pair[1], $pair[0]], rbtLinesByAccount((string) $original['id']));

    expect(FinanceSeed::connection()->table('journal_entries')->where('id', $original['id'])->value('status'))->toBe('reversed')
        ->and(FinanceSeed::connection()->table('journal_entries')->where('reversal_of_id', $original['id'])->count())->toBe(1)
        ->and($reversal['entry_date'])->toBe('2026-03-20')
        ->and(rbtLinesByAccount((string) $reversal['id']))->toBe($swapped)
        ->and(rbtBalance($x[$account]))->not->toBe($balance);

    // The answer, and exactly one audit row of this task with the exact after.
    expect($view->status)->toBe('cancelled')
        ->and($view->replayed)->toBeFalse()
        ->and($view->reversalEntryId)->toBe($reversal['id'])
        ->and($view->reversalEntryNumber)->toBe('JE-000002')
        ->and($view->reversalDate)->toBe('2026-03-20')
        ->and($view->reversalReason)->toBe('Entered twice')
        ->and($view->reversedBy)->toBe($x['actor'])
        ->and($view->journalEntryNumber)->toBe('JE-000001');

    $audit = rbtAudit();

    expect(array_column($audit, 'action'))->toBe(['journal_entry_posted', 'bank_transaction_posted', 'journal_entry_reversed', 'bank_transaction_reversed'])
        ->and($audit[3])->toMatchArray(['module' => 'finance', 'subject_type' => 'bank_transaction', 'subject_id' => $id, 'actor_id' => $x['actor']])
        ->and(json_decode((string) $audit[3]['after'], true))->toBe([
            'financial_account_id' => $x[$account],
            'type' => $type,
            'amount' => (string) $before['amount'] === '' ? '' : number_format((float) $before['amount'], 4, '.', ''),
            'transaction_date' => '2026-03-15',
            'counter_account_id' => strtoupper($x[$counter]),
            'reference' => 'REF-1',
            'journal_entry_id' => $original['id'],
            'journal_entry_number' => 'JE-000001',
            'reversal_date' => '2026-03-20',
            'reason' => 'Entered twice',
            'reversal_entry_id' => $reversal['id'],
            'reversal_entry_number' => 'JE-000002',
        ]);

    // No description anywhere in the audit rows of this task.
    foreach ($audit as $row) {
        expect(implode("\n", array_map(static fn (mixed $value): string => (string) $value, $row)))->not->toContain('Reason text');
    }
})->with([
    'deposit' => ['deposit', null, 'bank', 'capital', '12.5'],
    'withdrawal' => ['withdrawal', null, 'bank', 'loan', '20'],
    'bank_charge' => ['bank_charge', null, 'bank', 'expense', '3.25'],
    'interest' => ['interest', null, 'bank', 'income', '0.0001'],
    'adjustment in' => ['adjustment', 'in', 'bank', 'income', '7'],
    'adjustment out' => ['adjustment', 'out', 'till', 'expense', '5'],
    'cash_in' => ['cash_in', null, 'till', 'capital', '10'],
    'cash_out' => ['cash_out', null, 'till', 'loan', '15'],
]);

it('restores the balance a transaction moved, to the cent (AC-40)', function () {
    $x = rbtWorld();
    $body = rbtPosted($x, ['type' => 'withdrawal', 'counter_account_id' => $x['loan'], 'amount' => '33.3333']);

    expect(rbtBalance($x['bank']))->toBe('66.6667');

    rbtReverse($x['actor'], rbtRequest($body));

    expect(rbtBalance($x['bank']))->toBe('100.0000');
});

it('needs only finance.cash.reverse to reverse an adjustment (AC-57)', function () {
    $x = rbtWorld();
    $body = rbtPosted($x, ['type' => 'adjustment', 'direction' => 'out', 'counter_account_id' => $x['expense'], 'description' => 'Count', 'amount' => '4']);

    expect(rbtReverse($x['actor'], rbtRequest($body))->status)->toBe('cancelled');
});

// ------------------------------------------------------------------ AC-41, AC-42: not found, replay, the transfer's own

it('answers an unknown id as bank_transaction_not_found, and a malformed one as invalid_bank_transaction_id (AC-7, AC-41)', function () {
    $x = rbtWorld();
    $state = cashState();

    $unknown = FinanceRefusals::expect(FinanceRefusal::BankTransactionNotFound, fn () => rbtReverse($x['actor'], rbtRequest(['bank_transaction_id' => strtoupper((string) Str::ulid())])));

    expect($unknown->field)->toBe('bank_transaction_id');

    foreach ([null, '', 'nope', strtoupper((string) Str::ulid())."\n"] as $bad) {
        FinanceRefusals::expect(FinanceRefusal::InvalidBankTransactionId, fn () => rbtReverse($x['actor'], rbtRequest(['bank_transaction_id' => $bad])));
    }

    expect(cashState())->toBe($state);
});

it('replays the identical request with no write and no transaction, and refuses another date or reason as already_reversed, never idempotency_conflict (AC-41)', function () {
    $x = rbtWorld();
    $body = rbtPosted($x);
    $first = rbtReverse($x['actor'], rbtRequest($body));
    $state = cashState();

    [$before, $after, $thrown] = cashStatementsAroundTransaction(fn () => rbtReverse($x['actor'], rbtRequest($body, ['reason' => '  Entered twice '])));

    expect($thrown)->toBeNull()
        ->and($after)->toBe([])
        ->and(array_values(array_filter($before, static fn (string $sql): bool => preg_match('/^\s*(insert|update|delete)\b/i', $sql) === 1)))->toBe([])
        ->and(cashState())->toBe($state);

    $replay = rbtReverse($x['actor'], rbtRequest($body));

    expect($replay->replayed)->toBeTrue()
        ->and(array_merge($replay->toArray(), ['replayed' => false]))->toEqual($first->toArray());

    foreach ([['reversal_date' => '2026-03-21'], ['reason' => 'Another reason']] as $change) {
        $refused = FinanceRefusals::expect(FinanceRefusal::AlreadyReversed, fn () => rbtReverse($x['actor'], rbtRequest($body, $change)));

        expect($refused->field)->toBe('bank_transaction_id')->and($refused->context)->toBe(['bank_transaction_id' => $body['bank_transaction_id']]);
    }

    expect(cashState())->toBe($state);
});

it('refuses either leg of a transfer as reversal_owned_by_source, cancelled or not, and writes nothing (AC-42)', function () {
    $x = rbtWorld();
    $transferId = strtoupper((string) Str::ulid());

    app(PostTransferHandler::class)->handle(new PostTransfer([
        'transfer_id' => $transferId, 'from_financial_account_id' => $x['till'], 'to_financial_account_id' => $x['bank'], 'amount' => '10', 'transfer_date' => '2026-03-15',
    ], FinanceSeed::actor('rbt-xfer', FinancePermissions::CASH_TRANSFER)));

    $legs = FinanceSeed::connection()->table('bank_transactions')->where('transfer_id', $transferId)->pluck('id')->all();
    $state = cashState();

    foreach ([false, true] as $cancelled) {
        if ($cancelled) {
            FinanceSeed::connection()->table('bank_transactions')->where('transfer_id', $transferId)->update(['status' => 'cancelled', 'reversal_date' => '2026-03-20', 'reversal_reason' => 'Entered twice']);
        }

        foreach ($legs as $leg) {
            $refused = FinanceRefusals::expect(FinanceRefusal::ReversalOwnedBySource, fn () => rbtReverse($x['actor'], rbtRequest(['bank_transaction_id' => (string) $leg])));

            expect($refused->field)->toBe('bank_transaction_id')->and($refused->context)->toBe(['transfer_id' => $transferId]);
        }
    }

    expect(cashState())->toBe($state);

    $statuses = FinanceSeed::connection()->table('journal_entries')->where('source_id', $transferId)->value('status');

    expect($statuses)->toBe('posted');
});

it('refuses an expense payment\'s movement as reversal_owned_by_source naming the payment, cancelled or not, even for the identical request of a cancelled one, before any transaction (T-046 AC-69)', function () {
    $x = rbtWorld();
    $paid = ExpenseSeed::paid($x['w']['periods'][3], $x['bank'], $x['expense'], $x['branch'], $x['poster']);
    $state = cashState();
    $rows = expRows();

    foreach ([false, true] as $cancelled) {
        if ($cancelled) {
            FinanceSeed::connection()->table('bank_transactions')->where('id', $paid['movement'])->update(['status' => 'cancelled', 'reversal_date' => '2026-03-20', 'reversal_reason' => 'Entered twice']);
        }

        foreach ([rbtRequest(['bank_transaction_id' => $paid['movement']]), rbtRequest(['bank_transaction_id' => strtolower($paid['movement'])], ['reversal_date' => '2026-04-01', 'reason' => 'Another reason'])] as $request) {
            [$before, $after, $thrown] = cashStatementsAroundTransaction(fn () => rbtReverse($x['actor'], $request));

            expect($thrown)->toBeInstanceOf(FinanceRefused::class)
                ->and($thrown instanceof FinanceRefused ? [$thrown->reason, $thrown->field, $thrown->context] : null)
                ->toBe([FinanceRefusal::ReversalOwnedBySource, 'bank_transaction_id', ['expense_payment_id' => $paid['payment']]])
                ->and($after)->toBe([])
                ->and(cashStatementsOn($before, 'journal_lines'))->toBe([]);
        }
    }

    expect(cashState())->toBe($state)
        ->and(expRows())->toBe($rows)
        ->and(FinanceSeed::connection()->table('journal_entries')->where('id', $paid['entry'])->value('status'))->toBe('posted');
});

// ------------------------------------------------------------------ AC-43, AC-44: the gate and the account

it('returns the period gate and the posting service refusals unchanged and leaves the transaction pending (AC-43)', function () {
    $x = rbtWorld();
    $body = rbtPosted($x);
    $connection = FinanceSeed::connection();
    $connection->table('fiscal_periods')->where('id', $x['w']['periods'][4])->update(['status' => 'soft_closed']);
    $connection->table('fiscal_periods')->where('id', $x['w']['periods'][5])->update(['status' => 'closed']);
    $state = cashState();

    foreach ([
        'soft closed, plain' => ['2026-04-15', PeriodRefusal::PeriodSoftClosed, $x['actor']],
        'closed' => ['2026-05-15', PeriodRefusal::PeriodClosed, $x['actor']],
        'closed, with post_adjustment' => ['2026-05-15', PeriodRefusal::PeriodClosed, $x['periodAdjuster']],
        'no period' => ['2027-06-01', PeriodRefusal::NoFiscalPeriod, $x['actor']],
    ] as $label => [$date, $reason, $actor]) {
        $refused = rbtRefusal($actor, rbtRequest($body, ['reversal_date' => $date]));

        expect($refused)->toBeInstanceOf(PostingRefused::class, $label)
            ->and($refused->reason)->toBe($reason, $label)
            ->and(cashState())->toBe($state)
            ->and(rbtRow($body['bank_transaction_id'])['status'])->toBe('pending');
    }

    $before = rbtRefusal($x['actor'], rbtRequest($body, ['reversal_date' => '2026-03-14']));

    expect($before)->toBeInstanceOf(PostingRefused::class)
        ->and($before->reason)->toBe(PostingRefusal::ReversalBeforeOriginal)
        ->and(cashState())->toBe($state);

    // The permission to post into a soft-closed period decides that one, and only that.
    expect(rbtReverse($x['periodAdjuster'], rbtRequest($body, ['reversal_date' => '2026-04-15']))->reversalDate)->toBe('2026-04-15');
});

it('refuses an inactive, a deleted and a missing financial account, naming bank_transaction_id with the account in the context (AC-44)', function () {
    $x = rbtWorld();
    $connection = FinanceSeed::connection();

    foreach ([
        'inactive' => [['is_active' => false], FinanceRefusal::FinancialAccountInactive],
        'deleted' => [['deleted_at' => FinanceSeed::NOW], FinanceRefusal::FinancialAccountNotLive],
    ] as $label => [$change, $reason]) {
        $body = rbtPosted($x);
        $connection->table('financial_accounts')->where('id', $x['bank'])->update($change);
        $state = cashState();

        $refused = FinanceRefusals::expect($reason, fn () => rbtReverse($x['actor'], rbtRequest($body)), $label);

        expect($refused->field)->toBe('bank_transaction_id')
            ->and($refused->context)->toBe(['financial_account_id' => $x['bank']])
            ->and(cashState())->toBe($state);

        $connection->table('financial_accounts')->where('id', $x['bank'])->update(['is_active' => true, 'deleted_at' => null]);
    }

    // A missing account is only reachable by a raw row (the foreign key forbids deleting one): the movement moves to a ghost id.
    $body = rbtPosted($x, ['financial_account_id' => $x['till'], 'type' => 'cash_in', 'amount' => '1']);
    $connection->table('financial_accounts')->where('id', $x['till'])->update(['deleted_at' => FinanceSeed::NOW]);

    FinanceRefusals::expect(FinanceRefusal::FinancialAccountNotLive, fn () => rbtReverse($x['actor'], rbtRequest($body)));
});

it('returns the posting service\'s account refusal unchanged when the counter account was deactivated since (AC-44)', function () {
    $x = rbtWorld();
    $body = rbtPosted($x);
    FinanceSeed::connection()->table('accounts')->where('id', $x['capital'])->update(['is_active' => false]);
    $state = cashState();

    $refused = rbtRefusal($x['actor'], rbtRequest($body));

    expect($refused)->toBeInstanceOf(PostingRefused::class)
        ->and($refused->reason)->toBe(AccountRefusal::AccountInactive)
        ->and(cashState())->toBe($state);
});

// ------------------------------------------------------------------ AC-45: the overdraft rule

it('refuses the reversal of a deposit that has been spent, carrying both figures, and allows it when the account may go negative (AC-45)', function () {
    $x = rbtWorld();
    $deposit = rbtPosted($x, ['amount' => '30']);
    rbtPosted($x, ['type' => 'withdrawal', 'counter_account_id' => $x['loan'], 'amount' => '120']);

    expect(rbtBalance($x['bank']))->toBe('10.0000');

    $state = cashState();
    $refused = FinanceRefusals::expect(FinanceRefusal::InsufficientBalance, fn () => rbtReverse($x['actor'], rbtRequest($deposit)));

    expect($refused->field)->toBe('bank_transaction_id')
        ->and($refused->context)->toBe(['balance' => '10.0000', 'amount' => '30.0000', 'financial_account_id' => $x['bank']])
        ->and(cashState())->toBe($state)
        ->and(rbtRow($deposit['bank_transaction_id'])['status'])->toBe('pending');

    FinanceSeed::connection()->table('financial_accounts')->where('id', $x['bank'])->update(['allow_negative' => true]);

    rbtReverse($x['actor'], rbtRequest($deposit));

    expect(rbtBalance($x['bank']))->toBe('-20.0000');
});

it('reverses a withdrawal on an empty account, and lets an amount equal to the balance through (AC-45)', function () {
    $x = rbtWorld();
    $withdrawal = rbtPosted($x, ['type' => 'withdrawal', 'counter_account_id' => $x['loan'], 'amount' => '100']);

    expect(rbtBalance($x['bank']))->toBe('0.0000');

    rbtReverse($x['actor'], rbtRequest($withdrawal));

    expect(rbtBalance($x['bank']))->toBe('100.0000');

    // A deposit of 30 whose reversal needs exactly what is left: accepted, leaving nothing.
    $exact = rbtPosted($x, ['amount' => '30']);
    rbtPosted($x, ['type' => 'withdrawal', 'counter_account_id' => $x['loan'], 'amount' => '100']);

    expect(rbtBalance($x['bank']))->toBe('30.0000');

    rbtReverse($x['actor'], rbtRequest($exact));

    expect(rbtBalance($x['bank']))->toBe('0.0000');

    // One cent short is refused.
    $short = rbtPosted($x, ['amount' => '30']);
    rbtPosted($x, ['type' => 'withdrawal', 'counter_account_id' => $x['loan'], 'amount' => '0.01']);

    FinanceRefusals::expect(FinanceRefusal::InsufficientBalance, fn () => rbtReverse($x['actor'], rbtRequest($short)));
});

// ------------------------------------------------------------------ AC-46: reconciled and cleared

it('refuses a reconciled movement as transaction_reconciled and reverses a cleared one (AC-46)', function () {
    $x = rbtWorld();
    $reconciled = rbtPosted($x);
    $cleared = rbtPosted($x);
    FinanceSeed::connection()->table('bank_transactions')->where('id', $reconciled['bank_transaction_id'])->update(['status' => 'reconciled']);
    FinanceSeed::connection()->table('bank_transactions')->where('id', $cleared['bank_transaction_id'])->update(['status' => 'cleared']);
    $state = cashState();

    $refused = FinanceRefusals::expect(FinanceRefusal::TransactionReconciled, fn () => rbtReverse($x['actor'], rbtRequest($reconciled)));

    expect($refused->field)->toBe('bank_transaction_id')
        ->and($refused->context)->toBe(['financial_account_id' => $x['bank']])
        ->and(cashState())->toBe($state);

    $view = rbtReverse($x['actor'], rbtRequest($cleared));

    expect($view->status)->toBe('cancelled');
});

// ------------------------------------------------------------------ AC-47: already reversed through the contract

it('catches the movement up with the ledger when the entry was reversed through the contract, with no second entry and no balance read, even below the amount (AC-47, D-37)', function () {
    $x = rbtWorld();
    $deposit = rbtPosted($x, ['amount' => '30']);
    rbtPosted($x, ['type' => 'withdrawal', 'counter_account_id' => $x['loan'], 'amount' => '125']);
    $entryId = (string) FinanceSeed::connection()->table('journal_entries')->where('source_id', $deposit['bank_transaction_id'])->value('id');

    // The published contract reverses the entry directly: the ledger moves, the movement stays pending.
    FinanceSeed::connection()->transaction(fn () => app(PostingService::class)->reverse(new ReversalRequest($entryId, '2026-03-20', 'Entered twice', $x['actor'])));

    expect(rbtRow($deposit['bank_transaction_id'])['status'])->toBe('pending')
        ->and(rbtBalance($x['bank']))->toBe('-25.0000');

    FinanceSeed::connection()->table('financial_accounts')->where('id', $x['bank'])->update(['allow_negative' => false]);
    $entries = FinanceSeed::connection()->table('journal_entries')->count();

    [, $after, $thrown] = cashStatementsAroundTransaction(fn () => rbtReverse($x['actor'], rbtRequest($deposit)));

    $balanceReads = array_filter($after, static fn (string $sql): bool => preg_match('/\bsum\s*\(/i', $sql) === 1);
    $view = rbtReverse($x['actor'], rbtRequest($deposit));

    expect($thrown)->toBeNull()
        ->and($balanceReads)->toBe([])
        ->and($view->replayed)->toBeTrue()
        ->and(rbtRow($deposit['bank_transaction_id'])['status'])->toBe('cancelled')
        ->and(FinanceSeed::connection()->table('journal_entries')->count())->toBe($entries)
        ->and(array_count_values(array_column(rbtAudit(), 'action'))['bank_transaction_reversed'] ?? 0)->toBe(1);
});

it('reads the balance for a money-in reversal that is not already reversed, so the catch-up skip is a skip and not an absence (AC-45)', function () {
    $x = rbtWorld();
    $deposit = rbtPosted($x, ['amount' => '30']);

    [, $after] = cashStatementsAroundTransaction(fn () => rbtReverse($x['actor'], rbtRequest($deposit)));

    expect(array_values(array_filter($after, static fn (string $sql): bool => preg_match('/\bsum\s*\(/i', $sql) === 1)))->toHaveCount(1);
});

it('leaves a different date or reason on an entry already reversed to the posting service, which refuses it as already_reversed (AC-47)', function () {
    $x = rbtWorld();
    $deposit = rbtPosted($x, ['amount' => '30']);
    $entryId = (string) FinanceSeed::connection()->table('journal_entries')->where('source_id', $deposit['bank_transaction_id'])->value('id');

    FinanceSeed::connection()->transaction(fn () => app(PostingService::class)->reverse(new ReversalRequest($entryId, '2026-03-20', 'Entered twice', $x['actor'])));
    $state = cashState();

    foreach ([['reason' => 'Another reason'], ['reversal_date' => '2026-03-21']] as $change) {
        $refused = rbtRefusal($x['actor'], rbtRequest($deposit, $change));

        expect($refused)->toBeInstanceOf(PostingRefused::class)
            ->and($refused->reason)->toBe(PostingRefusal::AlreadyReversed)
            ->and(cashState())->toBe($state)
            ->and(rbtRow($deposit['bank_transaction_id'])['status'])->toBe('pending');
    }
});

// ------------------------------------------------------------------ AC-48: seams

/**
 * The real rows, except that the first `byIdForUpdate` first flips the movement to `cancelled`, as a concurrent reversal that
 * won would have: the look-up outside the transaction saw it pending, the lock sees it cancelled.
 */
final class RbtWinnerRows extends BankTransactionRows
{
    private bool $flipped = false;

    public function __construct(TenantConnection $tenant, private readonly string $date, private readonly string $reason)
    {
        parent::__construct($tenant);
    }

    public function byIdForUpdate(string $id): ?object
    {
        if (! $this->flipped) {
            $this->flipped = true;

            FinanceSeed::connection()->table('bank_transactions')->where('id', $id)->update([
                'status' => 'cancelled', 'reversal_date' => $this->date, 'reversal_reason' => $this->reason,
            ]);
        }

        return parent::byIdForUpdate($id);
    }
}

it('re-judges the movement under its lock: a reversal that lost the race answers the winner as a replay or already_reversed (AC-48)', function (string $reason, bool $replayed) {
    $x = rbtWorld();
    $deposit = rbtPosted($x);
    $rows = new RbtWinnerRows(app(TenantConnection::class), '2026-03-20', 'Entered twice');
    app()->singleton(BankTransactionRows::class, fn () => $rows);

    $entries = FinanceSeed::connection()->table('journal_entries')->count();

    if ($replayed) {
        $view = rbtReverse($x['actor'], rbtRequest($deposit, ['reason' => $reason]));

        expect($view->replayed)->toBeTrue()->and($view->status)->toBe('cancelled');
    } else {
        FinanceRefusals::expect(FinanceRefusal::AlreadyReversed, fn () => rbtReverse($x['actor'], rbtRequest($deposit, ['reason' => $reason])));
    }

    expect(FinanceSeed::connection()->table('journal_entries')->count())->toBe($entries)
        ->and(FinanceSeed::connection()->transactionLevel())->toBe(0);
})->with([
    'the winner\'s own request' => ['Entered twice', true],
    'another reason' => ['Another reason', false],
]);

/**
 * The real rows, except that the first `byIdForUpdate` first reverses the movement's entry through the posting contract, as a
 * caller of the contract would between this handler's plain peek of the entry (which saw it `posted`) and its locks: the
 * ledger moves, the movement stays `pending`.
 */
final class RbtLateReversalRows extends BankTransactionRows
{
    private bool $reversed = false;

    public function __construct(TenantConnection $tenant, private readonly string $entryId, private readonly string $actor)
    {
        parent::__construct($tenant);
    }

    public function byIdForUpdate(string $id): ?object
    {
        if (! $this->reversed) {
            $this->reversed = true;

            app(PostingService::class)->reverse(new ReversalRequest($this->entryId, '2026-03-20', 'Entered twice', $this->actor));
        }

        return parent::byIdForUpdate($id);
    }
}

it('decides "already reversed" on the entry as locked, not as peeked: an entry reversed through the contract after the peek catches the movement up without an insufficient_balance refusal on an account that may not go negative (AC-47, W-1)', function () {
    $x = rbtWorld();
    $deposit = rbtPosted($x, ['amount' => '30']);
    rbtPosted($x, ['type' => 'withdrawal', 'counter_account_id' => $x['loan'], 'amount' => '120']);
    $entryId = (string) FinanceSeed::connection()->table('journal_entries')->where('source_id', $deposit['bank_transaction_id'])->value('id');

    expect(rbtBalance($x['bank']))->toBe('10.0000')
        ->and((int) FinanceSeed::connection()->table('financial_accounts')->where('id', $x['bank'])->value('allow_negative'))->toBe(0);

    $entries = FinanceSeed::connection()->table('journal_entries')->count();

    app()->singleton(BankTransactionRows::class, fn () => new RbtLateReversalRows(app(TenantConnection::class), $entryId, $x['actor']));

    $view = rbtReverse($x['actor'], rbtRequest($deposit));

    // The contract's reversal is the one new entry; the handler posted none, and the ledger holds what the contract left.
    // This call did the flip, so it is not a replay; the next identical call is.
    expect($view->replayed)->toBeFalse()
        ->and(rbtReverse($x['actor'], rbtRequest($deposit))->replayed)->toBeTrue()
        ->and($view->status)->toBe('cancelled')
        ->and(rbtRow($deposit['bank_transaction_id'])['status'])->toBe('cancelled')
        ->and(FinanceSeed::connection()->table('journal_entries')->count())->toBe($entries + 1)
        ->and(rbtBalance($x['bank']))->toBe('-20.0000')
        ->and(array_count_values(array_column(rbtAudit(), 'action'))['bank_transaction_reversed'] ?? 0)->toBe(1)
        ->and(FinanceSeed::connection()->transactionLevel())->toBe(0);
});

it('throws a RuntimeException and rolls the reversal entry back when the flip changes no row (AC-48)', function () {
    $x = rbtWorld();
    $deposit = rbtPosted($x);
    $state = cashState();

    app()->bind(BankTransactionWriter::class, fn () => new class(app(TenantConnection::class)) extends BankTransactionWriter
    {
        public function markTransactionReversed(string $id, string $reversalEntryId, string $reversalDate, string $reason, string $actorId, string $now): int
        {
            return 0;
        }
    });

    expect(fn () => rbtReverse($x['actor'], rbtRequest($deposit)))->toThrow(RuntimeException::class, 'changed 0 movements instead of 1')
        ->and(cashState())->toBe($state)
        ->and(rbtRow($deposit['bank_transaction_id'])['status'])->toBe('pending')
        ->and(FinanceSeed::connection()->transactionLevel())->toBe(0);
});

// ------------------------------------------------------------------ AC-57: permission first

/**
 * @param  list<string>  $statements
 * @return list<string>
 */
function rbtFinanceStatements(array $statements): array
{
    return array_values(array_filter($statements, static fn (string $sql): bool => preg_match('/\b(financial_accounts|bank_transactions|journal_entries|journal_lines|accounts|fiscal_years|fiscal_periods|number_sequences)\b/i', $sql) === 1));
}

it('refuses a caller without finance.cash.reverse before the body is read, whatever the body (AC-57)', function () {
    $x = rbtWorld();
    $body = rbtPosted($x);
    $others = FinanceSeed::actor('rbt-others', ...array_values(array_diff(FinancePermissions::KEYS, [FinancePermissions::CASH_REVERSE])));
    $nobody = FinanceSeed::nobody();
    $state = cashState();

    foreach ([
        'unknown keys' => ['id' => 'x', 'status' => 'y'],
        'a bad id' => ['bank_transaction_id' => 'nope'],
        'a bad date' => rbtRequest($body, ['reversal_date' => '2026-02-30']),
        'a missing reason' => ['bank_transaction_id' => $body['bank_transaction_id'], 'reversal_date' => '2026-03-20'],
        'a valid request' => rbtRequest($body),
        'nothing' => [],
    ] as $label => $request) {
        foreach ([$others, $nobody, null, 'not-a-ulid'] as $actor) {
            [$statements, $thrown] = cashStatements(fn () => rbtReverse($actor, $request));

            expect($thrown)->toBeInstanceOf(FinanceRefused::class, $label)
                ->and($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::NotPermitted, $label)
                ->and($thrown instanceof FinanceRefused ? $thrown->context : null)->toBe(['permission' => FinancePermissions::CASH_REVERSE])
                ->and(rbtFinanceStatements($statements))->toBe([], $label);
        }
    }

    expect(cashState())->toBe($state);
});

it('refuses a malformed body from a caller who holds the key without a single Finance statement (AC-39)', function () {
    $x = rbtWorld();
    $body = rbtPosted($x);

    foreach ([
        ['id' => 'x'], rbtRequest($body, ['bank_transaction_id' => 'nope']), rbtRequest($body, ['reversal_date' => '2026-02-30']),
        rbtRequest($body, ['reason' => '   ']), rbtRequest($body, ['reason' => str_repeat('r', 501)]), rbtRequest($body, ['amount' => '1']),
    ] as $request) {
        [$statements, $thrown] = cashStatements(fn () => rbtReverse($x['actor'], $request));

        expect($thrown)->toBeInstanceOf(FinanceRefused::class)
            ->and($thrown instanceof FinanceRefused ? $thrown->reason : null)->not->toBe(FinanceRefusal::NotPermitted)
            ->and(rbtFinanceStatements($statements))->toBe([]);
    }
});

// ------------------------------------------------------------------ plan Ruling 7: the construction on the stand-in

/**
 * Each statement after the BEGIN that reads one of the tables of the lock order, as `[table, first binding]`.
 *
 * @param  list<string>  $after
 * @param  list<list<mixed>>  $bindings
 * @return list<array{0: string, 1: mixed}>
 */
function rbtLockKinds(array $after, array $bindings): array
{
    $kinds = [];

    foreach ($after as $index => $sql) {
        foreach (['accounts', 'financial_accounts', 'bank_transactions', 'journal_lines'] as $table) {
            if (preg_match('/^\s*select\b.*\bfrom\s+"'.$table.'"/is', $sql) === 1) {
                $kinds[] = [$table, $bindings[$index][0] ?? null];

                break;
            }
        }
    }

    return $kinds;
}

it('looks up and peeks before the transaction, then locks the accounts ascending, the financial account, the movement, and reads the balance for money in only (plan Ruling 7, both id orders)', function (string $counterId, bool $moneyIn) {
    $x = rbtWorld();
    $counter = FinanceSeed::account('3100', ['id' => $counterId, 'type' => 'equity', 'normal_balance' => 'credit', 'subtype' => 'capital']);
    $body = rbtPosted($x, ['type' => $moneyIn ? 'deposit' : 'withdrawal', 'amount' => '1', 'counter_account_id' => $counter]);
    $ledger = strtoupper($x['w']['bank']);

    [$before, $after, $thrown, $bindings] = cashStatementsAroundTransaction(fn () => rbtReverse($x['actor'], rbtRequest($body)));

    expect($thrown)->toBeNull()
        ->and(cashStatementsOn($before, 'bank_transactions'))->toHaveCount(1)
        ->and(cashStatementsOn($before, 'financial_accounts'))->toHaveCount(1)
        ->and(cashStatementsOn($before, 'journal_entries'))->not->toBe([])
        ->and(cashStatementsOn($before, 'journal_lines'))->not->toBe([])
        ->and(cashStatementsOn($before, 'accounts'))->toBe([])
        ->and($after[0])->toMatch('/\bfrom\s+"accounts"/i');

    $kinds = rbtLockKinds($after, $bindings);
    $head = array_column(array_slice($kinds, 0, 4), 0);

    // The two accounts, the financial account, the movement for update; the balance read (money in) follows them.
    expect($head)->toBe(['accounts', 'accounts', 'financial_accounts', 'bank_transactions']);

    $first = strtoupper((string) $kinds[0][1]);
    $second = strtoupper((string) $kinds[1][1]);

    expect($first < $second)->toBeTrue('the two accounts are locked in ascending id order')
        ->and([$first, $second])->toEqualCanonicalizing([strtoupper($counter), $ledger]);

    $balanceAt = null;

    foreach ($after as $index => $sql) {
        if (preg_match('/\bsum\s*\(/i', $sql) === 1 && $balanceAt === null) {
            $balanceAt = $index;
        }
    }

    $movementLockAt = array_key_first(array_filter($after, static fn (string $sql): bool => preg_match('/^\s*select\b.*\bfrom\s+"bank_transactions"/is', $sql) === 1));

    expect($balanceAt === null)->toBe(! $moneyIn);

    // The entry is read under its own lock straight after the movement's (W-1): the next statement, before the balance and
    // before the posting service's own plain read of the entry.
    expect($after[$movementLockAt + 1])->toMatch('/^\s*select\b.*\bfrom\s+"journal_entries"/is');

    if ($moneyIn) {
        expect($balanceAt > $movementLockAt + 1)->toBeTrue('the balance is read after the movement and the entry are locked');
    }
})->with([
    'counter below the ledger account, money in' => [RBT_LOW, true],
    'counter above the ledger account, money in' => [RBT_HIGH, true],
    'counter below the ledger account, money out' => [RBT_LOW, false],
    'counter above the ledger account, money out' => [RBT_HIGH, false],
]);
