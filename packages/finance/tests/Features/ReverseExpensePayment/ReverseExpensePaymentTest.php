<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Features\ReverseExpensePayment;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Contracts\Finance\AccountRefusal;
use Flexipos\Contracts\Finance\AccountRefused;
use Flexipos\Contracts\Finance\FinancialAccounts;
use Flexipos\Contracts\Finance\PeriodRefusal;
use Flexipos\Contracts\Finance\PostingRefusal;
use Flexipos\Contracts\Finance\PostingRefused;
use Flexipos\Contracts\Finance\PostingService;
use Flexipos\Contracts\Finance\ReversalRequest;
use Flexipos\Finance\Cash\BankTransactionWriter;
use Flexipos\Finance\Cash\FinancialAccountRows;
use Flexipos\Finance\Cash\Money;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Expenses\ExpensePaymentRows;
use Flexipos\Finance\Expenses\ExpensePaymentWriter;
use Flexipos\Finance\Expenses\ExpenseView;
use Flexipos\Finance\Expenses\ExpenseWriter;
use Flexipos\Finance\Features\PayExpense\PayExpense;
use Flexipos\Finance\Features\PayExpense\PayExpenseHandler;
use Flexipos\Finance\Features\ReverseExpensePayment\ReverseExpensePayment;
use Flexipos\Finance\Features\ReverseExpensePayment\ReverseExpensePaymentHandler;
use Flexipos\Finance\Journal\JournalRows;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Support\TenantConnection;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\ExpenseSeed;
use Flexipos\Finance\Tests\Support\FinanceRefusals;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;
use RuntimeException;
use Tests\TestCase;
use Throwable;

/*
|--------------------------------------------------------------------------
| T-046 plan step H1 - ReverseExpensePayment (AC-48 to AC-53 except
| [ENGINE], AC-60, AC-62 to AC-64, and the construction of plan Rulings 10
| and 11 on the stand-in)
|--------------------------------------------------------------------------
|
| The handler owns the transaction: every call is made outside one. The bank
| account holds 100.0000 on January 10th and one approved expense of 25.0000 is
| paid from it on March 15th by the real pay handler, so a reversal is judged
| against what that handler writes; the raw cases (a reconciled movement, a
| deactivated account, a shortened entry) are made by rewriting stored rows.
| `expWorld()` is called once per test through `rexWorld()`. The race half of
| AC-53 is `[ENGINE]`.
*/

uses(TestCase::class);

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

const REX_EXPENSE = '01HZ0000000000000000000E31';
const REX_PAYMENT = '01HZ0000000000000000000P31';

/** The lowest and highest ULIDs the framework accepts: any generated account id sorts between them. */
const REX_LOW = '00000000000000000000000001';
const REX_HIGH = '7ZZZZZZZZZZZZZZZZZZZZZZZZZ';

/** A reason of more than 15 characters with a slash and a quote, never to be found anywhere it must not be. */
const REX_SENTINEL = "SENTINEL-REASON/0046'q";

/**
 * @param  array<array-key, mixed>  $body
 */
function rexReverse(?string $actor, array $body): ExpenseView
{
    return app(ReverseExpensePaymentHandler::class)->handle(new ReverseExpensePayment($body, $actor));
}

/**
 * The bank account (100.0000, company-wide) and the till (50.0000, one branch), a RENT category, one expense of 25.0000 paid
 * from the bank account by the real pay handler on March 15th, and the callers.
 *
 * @param  array{expenseAccountId?: string, account?: string}  $options
 * @return array<string, mixed>
 */
function rexWorld(array $options = []): array
{
    $w = expWorld();

    CashSeed::entry($w['periods'][1], '2026-01-10', [[$w['bank'], '100.0000', '0.0000'], [$w['equity'], '0.0000', '100.0000']]);
    CashSeed::entry($w['periods'][1], '2026-01-10', [[$w['cash'], '50.0000', '0.0000'], [$w['equity'], '0.0000', '50.0000']]);

    $expenseAccount = isset($options['expenseAccountId'])
        ? FinanceSeed::account('6150', ['id' => $options['expenseAccountId'], 'type' => 'expense', 'normal_balance' => 'debit', 'subtype' => 'operating_expense'])
        : $w['operating'];
    $category = ExpenseSeed::category($expenseAccount, ['code' => 'RENT']);
    $expense = ExpenseSeed::expense($category, $w['branch'], $w['recorder'], [
        'id' => REX_EXPENSE, 'status' => 'approved', 'amount' => '25.0000', 'approved_by' => $w['approver'], 'approved_at' => FinanceSeed::NOW,
    ]);
    $bank = CashSeed::financialAccount($w['bank'], ['code' => 'BANK', 'type' => 'bank']);
    $till = CashSeed::financialAccount($w['cash'], ['code' => 'TILL', 'branch_id' => $w['branch']]);

    $paid = app(PayExpenseHandler::class)->handle(new PayExpense([
        'expense_payment_id' => REX_PAYMENT, 'expense_id' => $expense, 'financial_account_id' => $bank, 'payment_date' => '2026-03-15', 'reference' => 'BILL-77',
    ], $w['payer']));

    return [
        'w' => $w,
        'id' => $expense,
        'category' => $category,
        'expenseAccount' => $expenseAccount,
        'bank' => $bank,
        'till' => $till,
        'movement' => (string) $paid->bankTransactionId,
        'entry' => (string) $paid->journalEntryId,
        'actor' => $w['reverser'],
        'periodAdjuster' => strtoupper(FinanceSeed::actor('rex-period', FinancePermissions::EXPENSES_REVERSE, FinancePermissions::PERIODS_POST_ADJUSTMENT)),
    ];
}

/**
 * A valid reversal of the world's payment, with `$over` merged on top.
 *
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function rexBody(array $over = []): array
{
    return array_merge(['expense_payment_id' => REX_PAYMENT, 'reversal_date' => '2026-03-20', 'reason' => 'Paid twice'], $over);
}

/**
 * @param  array<array-key, mixed>  $body
 */
function rexRefusal(?string $actor, array $body): FinanceRefused|PostingRefused|AccountRefused
{
    return cashRefusal(fn () => rexReverse($actor, $body));
}

function rexBalance(string $financialAccountId): string
{
    return app(FinancialAccounts::class)->balance($financialAccountId);
}

/**
 * @param  list<string>  $statements
 * @return list<string>
 */
function rexFinanceStatements(array $statements): array
{
    $tables = ['accounts', 'financial_accounts', 'expenses', 'expense_payments', 'expense_categories', 'bank_transactions', 'journal_entries', 'journal_lines', 'number_sequences', 'fiscal_periods'];

    return array_values(array_filter($statements, static function (string $sql) use ($tables): bool {
        foreach ($tables as $table) {
            if (preg_match('/\b'.$table.'\b/i', $sql) === 1) {
                return true;
            }
        }

        return false;
    }));
}

/**
 * Each statement as `verb table`.
 *
 * @param  list<string>  $statements
 * @return list<string>
 */
function rexKinds(array $statements): array
{
    return array_map(static function (string $sql): string {
        $verb = strtolower(strtok(ltrim($sql), ' ') ?: '');
        preg_match('/\b(?:from|into|update)\s+"(\w+)"/i', $sql, $match);

        return $verb.' '.($match[1] ?? '?');
    }, $statements);
}

/**
 * @return list<array<string, mixed>>
 */
function rexAuditRows(): array
{
    return FinanceSeed::connection()->table('audit_logs')->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all();
}

/**
 * What a reversal must leave as it was, row by row: the payment, the movement, the expense, every entry and its lines.
 *
 * @param  array<string, mixed>  $x
 * @return array<string, mixed>
 */
function rexSnapshot(array $x): array
{
    $connection = FinanceSeed::connection();

    return [
        'state' => expState(),
        'rows' => expRows(),
        'movements' => $connection->table('bank_transactions')->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all(),
        'entries' => $connection->table('journal_entries')->orderBy('number')->get()->map(static fn (object $row): array => (array) $row)->all(),
    ];
}

/**
 * The columns that differ between two rows, key-sorted.
 *
 * @param  array<string, mixed>  $before
 * @param  array<string, mixed>  $after
 * @return array<string, mixed>
 */
function rexDiff(array $before, array $after): array
{
    $changed = array_diff_assoc($after, $before);
    ksort($changed);

    return $changed;
}

// ------------------------------------------------------------------ AC-49: the reversal

it('reverses the payment: the entry with the sides swapped and the fixed text, the original reversed, the payment and the movement cancelled with the reversal record, the expense reversed, the balance restored (AC-49)', function () {
    $x = rexWorld();
    $connection = FinanceSeed::connection();
    $before = [
        'payment' => ExpenseSeed::row('expense_payments', REX_PAYMENT),
        'movement' => (array) $connection->table('bank_transactions')->where('id', $x['movement'])->first(),
        'expense' => ExpenseSeed::row('expenses', REX_EXPENSE),
        'movements' => $connection->table('bank_transactions')->count(),
        'audit' => count(rexAuditRows()),
    ];

    expect(rexBalance($x['bank']))->toBe('75.0000');

    $view = rexReverse($x['actor'], rexBody(['reason' => '  Paid twice  ']));

    $reversal = (array) $connection->table('journal_entries')->where('reversal_of_id', $x['entry'])->first();
    $lines = $connection->table('journal_lines')->where('entry_id', $reversal['id'])->orderBy('line_no')->get()->map(static fn (object $row): array => (array) $row)->all();
    $original = (array) $connection->table('journal_entries')->where('id', $x['entry'])->first();

    expect($reversal)->toMatchArray([
        'source_type' => 'reversal', 'source_id' => $x['entry'], 'entry_date' => '2026-03-20', 'description' => 'Reversal of expense payment RENT',
        'posted_by' => $x['actor'], 'status' => 'posted',
    ])->and($original['status'])->toBe('reversed')
        ->and($original['reversed_by_id'])->toBe($reversal['id'])
        ->and([strtoupper((string) $lines[0]['account_id']), Money::stored($lines[0]['debit']), Money::stored($lines[0]['credit'])])->toBe([strtoupper($x['expenseAccount']), '0.0000', '25.0000'])
        ->and([strtoupper((string) $lines[1]['account_id']), Money::stored($lines[1]['debit']), Money::stored($lines[1]['credit'])])->toBe([strtoupper($x['w']['bank']), '25.0000', '0.0000'])
        ->and(rexDiff($before['payment'] ?? [], (array) ExpenseSeed::row('expense_payments', REX_PAYMENT)))->toBe([
            'reversal_date' => '2026-03-20', 'reversal_entry_id' => $reversal['id'], 'reversal_reason' => 'Paid twice', 'reversed_at' => '2026-11-10 10:00:00.000',
            'reversed_by' => $x['actor'], 'status' => 'cancelled',
        ])
        ->and(rexDiff($before['movement'], (array) $connection->table('bank_transactions')->where('id', $x['movement'])->first()))->toBe([
            'reversal_date' => '2026-03-20', 'reversal_entry_id' => $reversal['id'], 'reversal_reason' => 'Paid twice', 'reversed_at' => '2026-11-10 10:00:00.000',
            'reversed_by' => $x['actor'], 'status' => 'cancelled',
        ])
        ->and(rexDiff($before['expense'] ?? [], (array) ExpenseSeed::row('expenses', REX_EXPENSE)))->toBe(['status' => 'reversed'])
        ->and($connection->table('bank_transactions')->count())->toBe($before['movements'])
        ->and(rexBalance($x['bank']))->toBe('100.0000');

    expect([$view->status, $view->paymentStatus, $view->reversalDate, $view->reversalReason, $view->reversalEntryId, $view->reversedBy, $view->replayed])
        ->toBe(['reversed', 'cancelled', '2026-03-20', 'Paid twice', $reversal['id'], $x['actor'], false])
        ->and($view->reversalEntryNumber)->toBe($reversal['number'])
        ->and($view->journalEntryNumber)->toBe($original['number']);

    $audit = array_slice(rexAuditRows(), $before['audit']);

    expect($audit)->toHaveCount(2)
        ->and($audit[0]['action'])->toBe('journal_entry_reversed')
        ->and($audit[1]['action'])->toBe('expense_payment_reversed')
        ->and($audit[1]['subject_type'])->toBe('expense')
        ->and($audit[1]['subject_id'])->toBe(REX_EXPENSE)
        ->and($audit[1]['actor_id'])->toBe($x['actor'])
        ->and(json_decode((string) $audit[1]['after'], true))->toBe([
            'expense_payment_id' => REX_PAYMENT, 'financial_account_id' => $x['bank'], 'amount' => '25.0000', 'reversal_date' => '2026-03-20',
            'reason' => 'Paid twice', 'journal_entry_id' => $x['entry'], 'journal_entry_number' => $original['number'], 'reversal_entry_id' => $reversal['id'],
            'reversal_entry_number' => $reversal['number'], 'bank_transaction_id' => $x['movement'],
        ]);
});

it('keeps the expense in the list, never deletes it, and reverses into an account that holds less than the amount: no overdraft rule on a reversal (AC-49, D-15)', function () {
    $x = rexWorld();

    // Drain the bank account to nothing after the payment; the reversal puts money in, so nothing is checked.
    CashSeed::entry($x['w']['periods'][2], '2026-02-10', [[$x['w']['equity'], '75.0000', '0.0000'], [$x['w']['bank'], '0.0000', '75.0000']]);

    expect(rexBalance($x['bank']))->toBe('0.0000');

    [$statements, $thrown] = cashStatements(fn () => rexReverse($x['actor'], rexBody()));

    expect($thrown)->toBeNull()
        ->and(array_values(array_filter(cashStatementsOn($statements, 'journal_lines'), static fn (string $sql): bool => preg_match('/\bsum\(/i', $sql) === 1)))->toBe([])
        ->and(rexBalance($x['bank']))->toBe('25.0000')
        ->and(FinanceSeed::connection()->table('expenses')->where('id', REX_EXPENSE)->count())->toBe(1);
});

it('carries no caller text into either entry: the reason only on the payment, the movement and the audit row (AC-49, D-18)', function () {
    $x = rexWorld();
    $lines = [];

    app('events')->listen(MessageLogged::class, static function (MessageLogged $event) use (&$lines): void {
        $lines[] = $event->message.' '.json_encode($event->context);
    });

    rexReverse($x['actor'], rexBody(['reason' => REX_SENTINEL]));

    $connection = FinanceSeed::connection();

    foreach (['journal_entries', 'journal_lines'] as $table) {
        foreach ($connection->table($table)->get() as $row) {
            Assert::assertStringNotContainsString('SENTINEL', json_encode((array) $row) ?: '', "caller text reached {$table}");
        }
    }

    expect($connection->table('expense_payments')->value('reversal_reason'))->toBe(REX_SENTINEL)
        ->and($connection->table('bank_transactions')->where('id', $x['movement'])->value('reversal_reason'))->toBe(REX_SENTINEL);

    Assert::assertStringNotContainsString('SENTINEL', implode("\n", $lines));
});

it('does not look at an inactive category or an inactive branch, and reverses a cleared movement (AC-49, AC-51, lesson 8)', function () {
    $x = rexWorld();
    $connection = FinanceSeed::connection();

    $connection->table('expense_categories')->where('id', $x['category'])->update(['is_active' => false]);
    $connection->table('branches')->where('id', $x['w']['branch'])->update(['is_active' => false]);
    $connection->table('bank_transactions')->where('id', $x['movement'])->update(['status' => 'cleared']);

    expect(rexReverse($x['actor'], rexBody())->status)->toBe('reversed');
});

// ------------------------------------------------------------------ AC-50: not found, replay, already reversed

it('refuses an unknown or malformed payment id and replays the identical request, refusing any other as already_reversed, never as a conflict (AC-48, AC-50)', function () {
    $x = rexWorld();

    $unknown = FinanceRefusals::expect(FinanceRefusal::ExpensePaymentNotFound, fn () => rexReverse($x['actor'], rexBody(['expense_payment_id' => strtoupper((string) Str::ulid())])));

    expect($unknown->field)->toBe('expense_payment_id')
        ->and(FinanceRefusals::capture(fn () => rexReverse($x['actor'], rexBody(['expense_payment_id' => 'nope'])))->reason)->toBe(FinanceRefusal::InvalidExpensePaymentId);

    $first = rexReverse($x['actor'], rexBody());
    $snapshot = rexSnapshot($x);
    $began = 0;

    FinanceSeed::connection()->getEventDispatcher()?->listen(TransactionBeginning::class, static function () use (&$began): void {
        $began++;
    });

    [$statements, $thrown] = cashStatements(fn () => rexReverse($x['periodAdjuster'], rexBody(['reason' => '  Paid twice ', 'expense_payment_id' => strtolower(REX_PAYMENT)])));

    expect($thrown)->toBeNull()
        ->and($began)->toBe(0)
        ->and(array_values(array_filter($statements, static fn (string $sql): bool => preg_match('/^\s*(insert|update|delete)\b/i', $sql) === 1)))->toBe([])
        ->and(rexSnapshot($x))->toBe($snapshot);

    $replay = rexReverse($x['actor'], rexBody());

    expect($replay->replayed)->toBeTrue()
        ->and(array_merge($replay->toArray(), ['replayed' => false]))->toEqual($first->toArray());

    foreach ([['reversal_date' => '2026-03-21'], ['reason' => 'Another reason']] as $change) {
        $refused = FinanceRefusals::expect(FinanceRefusal::AlreadyReversed, fn () => rexReverse($x['actor'], rexBody($change)));

        expect($refused->field)->toBe('expense_payment_id')->and($refused->context)->toBe(['expense_payment_id' => REX_PAYMENT]);
    }

    expect(rexSnapshot($x))->toBe($snapshot);
});

// ------------------------------------------------------------------ AC-51: the account and the reconciled movement

it('refuses an inactive or deleted financial account naming expense_payment_id with the account id, and writes nothing (AC-51)', function (string $change, FinanceRefusal $reason) {
    $x = rexWorld();
    FinanceSeed::connection()->table('financial_accounts')->where('id', $x['bank'])->update($change === 'inactive' ? ['is_active' => false] : ['deleted_at' => FinanceSeed::NOW]);
    $snapshot = rexSnapshot($x);

    $refused = FinanceRefusals::expect($reason, fn () => rexReverse($x['actor'], rexBody()));

    expect($refused->field)->toBe('expense_payment_id')
        ->and($refused->context)->toBe(['financial_account_id' => $x['bank']])
        ->and(rexSnapshot($x))->toBe($snapshot);
})->with([
    'inactive' => ['inactive', FinanceRefusal::FinancialAccountInactive],
    'deleted' => ['deleted', FinanceRefusal::FinancialAccountNotLive],
]);

/** The real rows, except that the locked read of the financial account finds nothing: an account the foreign key makes impossible. */
final class RexMissingAccount extends FinancialAccountRows
{
    public function anyForUpdate(string $id): ?object
    {
        return null;
    }
}

it('refuses a financial account the locked read does not find as financial_account_not_found, naming expense_payment_id (AC-51)', function () {
    $x = rexWorld();
    app()->singleton(FinancialAccountRows::class, fn () => new RexMissingAccount(app(TenantConnection::class)));
    $snapshot = rexSnapshot($x);

    $refused = FinanceRefusals::expect(FinanceRefusal::FinancialAccountNotFound, fn () => rexReverse($x['actor'], rexBody()));

    expect($refused->field)->toBe('expense_payment_id')->and($refused->context)->toBe(['financial_account_id' => $x['bank']])
        ->and(rexSnapshot($x))->toBe($snapshot);
});

it('refuses a reconciled movement as transaction_reconciled naming expense_payment_id, and nothing is written (AC-51)', function () {
    $x = rexWorld();
    FinanceSeed::connection()->table('bank_transactions')->where('id', $x['movement'])->update(['status' => 'reconciled']);
    $snapshot = rexSnapshot($x);

    $refused = FinanceRefusals::expect(FinanceRefusal::TransactionReconciled, fn () => rexReverse($x['actor'], rexBody()));

    expect($refused->field)->toBe('expense_payment_id')->and($refused->context)->toBe(['financial_account_id' => $x['bank']])
        ->and(rexSnapshot($x))->toBe($snapshot);
});

it('returns the chart refusal unchanged when the expense account was deactivated since, and refuses an expense that is not paid (AC-51, AC-48)', function () {
    $x = rexWorld();
    $connection = FinanceSeed::connection();
    $connection->table('accounts')->where('id', $x['expenseAccount'])->update(['is_active' => false]);
    $snapshot = rexSnapshot($x);

    $refused = rexRefusal($x['actor'], rexBody());

    expect($refused)->toBeInstanceOf(PostingRefused::class)
        ->and($refused->reason)->toBe(AccountRefusal::AccountInactive)
        ->and(rexSnapshot($x))->toBe($snapshot);

    $connection->table('accounts')->where('id', $x['expenseAccount'])->update(['is_active' => true]);
    $connection->table('expenses')->where('id', REX_EXPENSE)->update(['status' => 'approved']);
    $snapshot = rexSnapshot($x);

    $status = FinanceRefusals::expect(FinanceRefusal::InvalidExpenseStatus, fn () => rexReverse($x['actor'], rexBody()));

    expect($status->field)->toBe('expense_id')->and($status->context)->toBe(['status' => 'approved', 'allowed' => ['paid']])
        ->and(rexSnapshot($x))->toBe($snapshot);
});

// ------------------------------------------------------------------ AC-52: an entry already reversed through the contract

/**
 * A direct reversal of the payment's entry through the published contract, as a module would make it.
 *
 * @param  array<string, mixed>  $x
 */
function rexContractReversal(array $x, string $date, string $text): void
{
    FinanceSeed::connection()->transaction(fn () => app(PostingService::class)->reverse(new ReversalRequest($x['entry'], $date, $text, $x['w']['actor'])));
}

it('catches the payment, the movement and the expense up with an entry already reversed through the contract with the same date and the fixed text: one audit row, no second entry (AC-52)', function () {
    $x = rexWorld();
    rexContractReversal($x, '2026-03-20', 'Reversal of expense payment RENT');
    $entries = FinanceSeed::connection()->table('journal_entries')->count();
    $audit = count(rexAuditRows());

    $view = rexReverse($x['actor'], rexBody(['reason' => 'Caught up']));

    $reversal = (array) FinanceSeed::connection()->table('journal_entries')->where('reversal_of_id', $x['entry'])->first();

    expect($view->status)->toBe('reversed')
        ->and($view->paymentStatus)->toBe('cancelled')
        ->and($view->reversalReason)->toBe('Caught up')
        ->and($view->reversalEntryId)->toBe($reversal['id'])
        ->and($view->replayed)->toBeFalse()
        ->and(FinanceSeed::connection()->table('journal_entries')->count())->toBe($entries)
        ->and(FinanceSeed::connection()->table('bank_transactions')->where('id', $x['movement'])->value('status'))->toBe('cancelled')
        ->and(array_column(array_slice(rexAuditRows(), $audit), 'action'))->toBe(['expense_payment_reversed']);
});

it('leaves everything as it was when the entry was reversed through the contract with another date or another text: already_reversed from the service, unchanged (AC-52, D-40)', function (string $date, string $text) {
    $x = rexWorld();
    rexContractReversal($x, $date, $text);
    $snapshot = rexSnapshot($x);

    $refused = rexRefusal($x['actor'], rexBody());

    expect($refused)->toBeInstanceOf(PostingRefused::class)
        ->and($refused->reason)->toBe(PostingRefusal::AlreadyReversed)
        ->and(rexSnapshot($x))->toBe($snapshot)
        ->and(ExpenseSeed::row('expenses', REX_EXPENSE)['status'] ?? null)->toBe('paid');
})->with([
    'another date' => ['2026-03-21', 'Reversal of expense payment RENT'],
    'another text' => ['2026-03-20', 'Mistake'],
]);

/**
 * The real rows, except that a reversal through the contract commits between the handler's look-up and its lock on the entry:
 * the first locked read of the entry first performs it, then answers. The stand-in has no second connection to race with.
 */
final class RexRacingEntries extends JournalRows
{
    public int $locks = 0;

    /** @var array<string, mixed> */
    public array $x = [];

    public function entryForUpdate(string $id): ?object
    {
        $this->locks++;

        if ($this->locks === 1) {
            rexContractReversal($this->x, '2026-03-20', 'Reversal of expense payment RENT');
        }

        return parent::entryForUpdate($id);
    }
}

it('decides "already reversed" on the entry as locked, not as peeked: a contract reversal that commits between the look-up and the lock is caught up, never misjudged (AC-52, W-1)', function () {
    $x = rexWorld();
    $rows = new RexRacingEntries(app(TenantConnection::class));
    $rows->x = $x;
    app()->singleton(JournalRows::class, fn () => $rows);
    $entries = FinanceSeed::connection()->table('journal_entries')->count();

    $view = rexReverse($x['actor'], rexBody());

    expect($rows->locks)->toBeGreaterThanOrEqual(1)
        ->and($view->status)->toBe('reversed')
        ->and($view->paymentStatus)->toBe('cancelled')
        ->and(FinanceSeed::connection()->table('journal_entries')->count())->toBe($entries + 1)
        ->and(FinanceSeed::connection()->table('journal_entries')->where('reversal_of_id', $x['entry'])->count())->toBe(1);
});

// ------------------------------------------------------------------ AC-53: the period gate and the posting service

it('returns the period gate and the posting service refusals unchanged, keeping their field paths, with the expense still paid (AC-53)', function () {
    $x = rexWorld();
    $connection = FinanceSeed::connection();
    $connection->table('fiscal_periods')->where('id', $x['w']['periods'][3])->update(['status' => 'closed']);
    $connection->table('fiscal_periods')->where('id', $x['w']['periods'][4])->update(['status' => 'soft_closed']);
    $snapshot = rexSnapshot($x);

    foreach ([
        'closed, plain' => ['2026-03-25', PeriodRefusal::PeriodClosed, $x['actor']],
        'closed, with post_adjustment' => ['2026-03-25', PeriodRefusal::PeriodClosed, $x['periodAdjuster']],
        'soft closed, plain' => ['2026-04-15', PeriodRefusal::PeriodSoftClosed, $x['actor']],
        'no period' => ['2027-06-01', PeriodRefusal::NoFiscalPeriod, $x['actor']],
        'before the original' => ['2026-03-14', PostingRefusal::ReversalBeforeOriginal, $x['actor']],
    ] as $label => [$date, $reason, $actor]) {
        $refused = rexRefusal($actor, rexBody(['reversal_date' => $date]));

        expect($refused)->toBeInstanceOf(PostingRefused::class, $label)
            ->and($refused->reason)->toBe($reason, $label)
            ->and(rexSnapshot($x))->toBe($snapshot)
            ->and(ExpenseSeed::row('expenses', REX_EXPENSE)['status'] ?? null)->toBe('paid')
            ->and($connection->transactionLevel())->toBe(0);
    }

    // The key to post an adjustment into a soft-closed period decides it; the expense key alone does not.
    $view = rexReverse($x['periodAdjuster'], rexBody(['reversal_date' => '2026-04-15']));

    expect($view->reversalDate)->toBe('2026-04-15')->and($view->status)->toBe('reversed');
});

// ------------------------------------------------------------------ seams, forced failures, corrupt data

/** The real rows, except that the locked read answers the payment as already cancelled by a competing reversal. */
final class RexLostRacePayments extends ExpensePaymentRows
{
    public function byIdForUpdate(string $id): ?object
    {
        $row = parent::byIdForUpdate($id);

        return $row === null ? null : (object) array_merge((array) $row, ['status' => 'cancelled', 'reversal_date' => '2026-03-20', 'reversal_reason' => 'Paid twice']);
    }
}

it('re-judges the payment under its lock: a reversal that lost the race answers the winner as a replay or already_reversed (AC-48, AC-53)', function (array $change, bool $replay) {
    $x = rexWorld();
    app()->singleton(ExpensePaymentRows::class, fn () => new RexLostRacePayments(app(TenantConnection::class)));
    $snapshot = rexSnapshot($x);

    if ($replay) {
        $view = rexReverse($x['actor'], rexBody($change));

        expect($view->replayed)->toBeTrue();
    } else {
        FinanceRefusals::expect(FinanceRefusal::AlreadyReversed, fn () => rexReverse($x['actor'], rexBody($change)));
    }

    expect(rexSnapshot($x))->toBe($snapshot);
})->with([
    'the same date and reason' => [[], true],
    'another date' => [['reversal_date' => '2026-03-21'], false],
    'another reason' => [['reason' => 'Another'], false],
]);

it('rolls the reversal entry back when a flip changes no row or fails, and when the audit write fails, writing nothing (AC-49)', function (string $failing) {
    $x = rexWorld();
    $snapshot = rexSnapshot($x);

    if ($failing === 'movement') {
        app()->bind(BankTransactionWriter::class, fn () => new class(app(TenantConnection::class)) extends BankTransactionWriter
        {
            public function markTransactionReversed(string $id, string $reversalEntryId, string $reversalDate, string $reason, string $actorId, string $now): int
            {
                return 0;
            }
        });
    } elseif ($failing === 'payment') {
        app()->bind(ExpensePaymentWriter::class, fn () => new class(app(TenantConnection::class)) extends ExpensePaymentWriter
        {
            public function markReversed(string $id, string $reversalEntryId, string $reversalDate, string $reason, string $actorId, string $now): int
            {
                return 0;
            }
        });
    } elseif ($failing === 'expense') {
        app()->bind(ExpenseWriter::class, fn () => new class(app(TenantConnection::class)) extends ExpenseWriter
        {
            public function markReversed(string $id, string $now): int
            {
                return 0;
            }
        });
    } else {
        $real = app(AuditTrail::class);

        app()->instance(AuditTrail::class, new class($real) implements AuditTrail
        {
            public function __construct(private readonly AuditTrail $inner) {}

            public function record(string $module, ?string $actorId, string $action, string $subjectType, string $subjectId, ?array $before, ?array $after, ?string $branchId = null): void
            {
                if ($action === 'expense_payment_reversed') {
                    throw new RuntimeException('forced failure on the audit write');
                }

                $this->inner->record($module, $actorId, $action, $subjectType, $subjectId, $before, $after, $branchId);
            }
        });
    }

    expect(fn () => rexReverse($x['actor'], rexBody()))->toThrow(RuntimeException::class)
        ->and(rexSnapshot($x))->toBe($snapshot)
        ->and(FinanceSeed::connection()->transactionLevel())->toBe(0);
})->with(['movement', 'payment', 'expense', 'audit']);

it('keeps the caller\'s reason out of the failure of each of its three flips, out of the log and out of every previous exception, and writes nothing (AC-64, D-18)', function (string $table) {
    $x = rexWorld();
    $connection = FinanceSeed::connection();
    $connection->unprepared('CREATE TRIGGER rex_forced_failure BEFORE UPDATE ON '.$table.' BEGIN SELECT RAISE(ABORT, \'forced\'); END');
    $snapshot = rexSnapshot($x);
    $lines = [];

    app('events')->listen(MessageLogged::class, static function (MessageLogged $event) use (&$lines): void {
        $lines[] = $event->message.' '.json_encode($event->context);
    });

    $thrown = null;

    try {
        rexReverse($x['actor'], rexBody(['reason' => REX_SENTINEL]));
    } catch (Throwable $caught) {
        $thrown = $caught;
    }

    expect($thrown)->toBeInstanceOf(Throwable::class);

    for ($error = $thrown; $error !== null; $error = $error->getPrevious()) {
        Assert::assertStringNotContainsString(REX_SENTINEL, $error->getMessage().$error->getTraceAsString().(string) $error);
    }

    expect($thrown?->getPrevious())->toBeNull();

    Assert::assertStringNotContainsString(REX_SENTINEL, implode("\n", $lines));

    $connection->unprepared('DROP TRIGGER rex_forced_failure');

    expect(rexSnapshot($x))->toBe($snapshot)->and($connection->transactionLevel())->toBe(0);
})->with(['bank_transactions', 'expense_payments', 'expenses']);

it('treats a payment whose entry is not its two lines, or that has no movement, as corrupt data, never a refusal (AC-42)', function () {
    $x = rexWorld();
    $connection = FinanceSeed::connection();

    $connection->table('expense_payments')->where('id', REX_PAYMENT)->update(['bank_transaction_id' => null]);

    expect(fn () => rexReverse($x['actor'], rexBody()))->toThrow(RuntimeException::class);

    $connection->table('expense_payments')->where('id', REX_PAYMENT)->update(['bank_transaction_id' => $x['movement']]);
    $connection->table('journal_lines')->where('entry_id', $x['entry'])->where('line_no', 2)->delete();

    expect(fn () => rexReverse($x['actor'], rexBody()))->toThrow(RuntimeException::class);
});

// ------------------------------------------------------------------ AC-59 to AC-61: the key first, key separation

it('refuses a caller without finance.expenses.reverse before the body is read, whatever the body, with no Finance statement (AC-60, lesson 5)', function () {
    $x = rexWorld();
    $snapshot = rexSnapshot($x);
    $others = FinanceSeed::actor('rex-others', FinancePermissions::CASH_REVERSE, FinancePermissions::JOURNAL_REVERSE, FinancePermissions::EXPENSES_PAY);

    foreach ([
        [],
        ['nonsense' => 1],
        rexBody(['expense_payment_id' => 'nope']),
        rexBody(['reversal_date' => '2026-02-30']),
        rexBody(['reason' => '']),
        rexBody(['amount' => 12.5]),
        rexBody(),
    ] as $index => $body) {
        foreach ([$others, null, 'not-an-id'] as $actor) {
            [$statements, $thrown] = cashStatements(fn () => rexReverse($actor, $body));

            expect($thrown)->toBeInstanceOf(FinanceRefused::class, (string) $index)
                ->and($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::NotPermitted, (string) $index)
                ->and(rexFinanceStatements($statements))->toBe([], (string) $index);
        }
    }

    expect(rexSnapshot($x))->toBe($snapshot);
});

it('does not let any other key reverse, and lets a holder of exactly the reverse key reverse (AC-60, D-7)', function () {
    $x = rexWorld();
    $snapshot = rexSnapshot($x);

    foreach (FinancePermissions::KEYS as $key) {
        if ($key === FinancePermissions::EXPENSES_REVERSE) {
            continue;
        }

        $actor = FinanceSeed::actor('rex-key-'.str_replace('.', '-', $key), $key);

        expect(FinanceRefusals::capture(fn () => rexReverse($actor, rexBody()))->reason)->toBe(FinanceRefusal::NotPermitted, $key);
    }

    expect(rexSnapshot($x))->toBe($snapshot)
        ->and(rexReverse($x['actor'], rexBody())->reversedBy)->toBe($x['actor']);
});

it('refuses unknown keys, then the id, then the date, then the reason, before any Finance statement (AC-48)', function () {
    $x = rexWorld();

    [$statements, $thrown] = cashStatements(fn () => rexReverse($x['actor'], rexBody(['amount' => '1', 'method' => 'x'])));

    expect($thrown)->toBeInstanceOf(FinanceRefused::class)
        ->and($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::UnknownField)
        ->and(rexFinanceStatements($statements))->toBe([]);

    $everythingWrong = ['expense_payment_id' => 'x', 'reversal_date' => 'x', 'reason' => str_repeat('r', 501)];
    $order = [
        'expense_payment_id' => [FinanceRefusal::InvalidExpensePaymentId, REX_PAYMENT],
        'reversal_date' => [FinanceRefusal::InvalidDate, '2026-03-20'],
        'reason' => [FinanceRefusal::InvalidReason, 'Paid twice'],
    ];

    foreach ($order as $field => [$reason, $good]) {
        $refused = FinanceRefusals::capture(fn () => rexReverse($x['actor'], $everythingWrong));

        expect($refused->reason)->toBe($reason, $field)->and($refused->field)->toBe($field);

        $everythingWrong[$field] = $good;
    }

    expect(FinanceRefusals::capture(fn () => rexReverse($x['actor'], rexBody(['reason' => '  '])))->reason)->toBe(FinanceRefusal::ReasonRequired);
});

// ------------------------------------------------------------------ plan Rulings 10 and 11: the construction on the stand-in

it('looks the payment up and peeks the entry\'s lines and the ledger account before the transaction, then locks the two accounts ascending, the financial account, the expense, the payment, the movement and the entry, with no plain read before the last, then reverses and writes (both id orders)', function (string $expenseAccountId) {
    $x = rexWorld(['expenseAccountId' => $expenseAccountId]);
    $ledger = strtoupper($x['w']['bank']);

    [$before, $after, $thrown, $bindings] = cashStatementsAroundTransaction(fn () => rexReverse($x['actor'], rexBody()));

    expect($thrown)->toBeNull();

    $kinds = rexKinds($after);

    expect(rexKinds(rexFinanceStatements($before)))->toBe(['select expense_payments', 'select journal_lines', 'select financial_accounts'])
        ->and(array_slice($kinds, 0, 7))->toBe([
            'select accounts', 'select accounts', 'select financial_accounts', 'select expenses', 'select expense_payments', 'select bank_transactions', 'select journal_entries',
        ]);

    $first = strtoupper((string) $bindings[0][0]);
    $second = strtoupper((string) $bindings[1][0]);

    expect($first < $second)->toBeTrue('the two accounts are locked in ascending id order')
        ->and([$first, $second])->toEqualCanonicalizing([strtoupper($expenseAccountId), $ledger])
        ->and(strtoupper($expenseAccountId) < $ledger)->toBe($expenseAccountId === REX_LOW);

    $entry = array_search('insert journal_entries', $kinds, true);
    $movement = array_search('update bank_transactions', $kinds, true);
    $payment = array_search('update expense_payments', $kinds, true);
    $flip = array_search('update expenses', $kinds, true);

    expect($entry)->toBeInt()->and($movement)->toBeInt()->and($payment)->toBeInt()->and($flip)->toBeInt()
        ->and($entry > 6)->toBeTrue('the reversal entry is posted after the last lock')
        ->and($entry < $movement)->toBeTrue()
        ->and($movement < $payment)->toBeTrue()
        ->and($payment < $flip)->toBeTrue();

    expect(array_search('select journal_lines', array_slice($kinds, 0, 7), true))->toBeFalse();
})->with([
    'the expense account below the ledger account' => [REX_LOW],
    'the expense account above the ledger account' => [REX_HIGH],
]);

it('begins no transaction for an unknown id, a replay or an unauthorised call (construction)', function () {
    $x = rexWorld();
    rexReverse($x['actor'], rexBody());
    $began = 0;

    FinanceSeed::connection()->getEventDispatcher()?->listen(TransactionBeginning::class, static function () use (&$began): void {
        $began++;
    });

    rexReverse($x['actor'], rexBody());
    rexRefusal($x['actor'], rexBody(['expense_payment_id' => strtoupper((string) Str::ulid())]));
    rexRefusal(null, rexBody());

    expect($began)->toBe(0);
});
