<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Features\PayExpense;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Contracts\Finance\AccountRefusal;
use Flexipos\Contracts\Finance\AccountRefused;
use Flexipos\Contracts\Finance\FinancialAccounts;
use Flexipos\Contracts\Finance\PeriodRefusal;
use Flexipos\Contracts\Finance\PostingRefused;
use Flexipos\Finance\Cash\BankTransactionWriter;
use Flexipos\Finance\Cash\FinancialAccountRows;
use Flexipos\Finance\Cash\Money;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Expenses\ExpensePaymentRows;
use Flexipos\Finance\Expenses\ExpensePaymentWriter;
use Flexipos\Finance\Expenses\ExpenseRows;
use Flexipos\Finance\Expenses\ExpenseView;
use Flexipos\Finance\Expenses\ExpenseWriter;
use Flexipos\Finance\Features\DeleteFinancialAccount\DeleteFinancialAccount;
use Flexipos\Finance\Features\DeleteFinancialAccount\DeleteFinancialAccountHandler;
use Flexipos\Finance\Features\PayExpense\PayExpense;
use Flexipos\Finance\Features\PayExpense\PayExpenseHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Support\TenantConnection;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\ExpenseSeed;
use Flexipos\Finance\Tests\Support\FinanceRefusals;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;
use RuntimeException;
use Tests\TestCase;
use Throwable;

/*
|--------------------------------------------------------------------------
| T-046 plan step G1 - PayExpense (AC-32 to AC-47 except [ENGINE], AC-60,
| AC-62 to AC-64, and the construction of plan Rulings 9 and 11 on the
| stand-in)
|--------------------------------------------------------------------------
|
| The handler owns the transaction: every call is made outside one. The bank
| account holds 100.0000 in the ledger before each test on January 10th, the
| till 50.0000 and the petty cash box 30.0000; the expense is approved, 25.0000,
| on the RENT category. `expWorld()` is called once per test through
| `pexWorld()`. The engine half of AC-41, AC-44 and AC-45 is `[ENGINE]`; the
| stand-in proves the order of the statements and, by seams over the rows
| classes, the answers a lost race gives.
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

const PEX_EXPENSE = '01HZ0000000000000000000E21';
const PEX_EXPENSE_2 = '01HZ0000000000000000000E22';
const PEX_PAYMENT = '01HZ0000000000000000000P21';
const PEX_PAYMENT_2 = '01HZ0000000000000000000P22';

/** The lowest and highest ULIDs the framework accepts: any generated account id sorts between them. */
const PEX_LOW = '00000000000000000000000001';
const PEX_HIGH = '7ZZZZZZZZZZZZZZZZZZZZZZZZZ';

/** A reference of more than 15 characters with a slash and a quote, never to be found anywhere it must not be. */
const PEX_SENTINEL = "SENTINEL-BILL/0046'q";

/**
 * @param  array<array-key, mixed>  $body
 */
function pexPay(?string $actor, array $body): ExpenseView
{
    return app(PayExpenseHandler::class)->handle(new PayExpense($body, $actor));
}

/**
 * The bank account (100.0000, company-wide), the till (50.0000, one branch), the petty cash box (30.0000), a RENT category on
 * an operating expense account, one approved expense of `$amount` on the first branch, and the callers.
 *
 * @param  array{amount?: string, status?: string, expenseAccountId?: string}  $options
 * @return array<string, mixed>
 */
function pexWorld(array $options = []): array
{
    $w = expWorld();

    CashSeed::entry($w['periods'][1], '2026-01-10', [[$w['bank'], '100.0000', '0.0000'], [$w['equity'], '0.0000', '100.0000']]);
    CashSeed::entry($w['periods'][1], '2026-01-10', [[$w['cash'], '50.0000', '0.0000'], [$w['equity'], '0.0000', '50.0000']]);
    CashSeed::entry($w['periods'][1], '2026-01-10', [[$w['till'], '30.0000', '0.0000'], [$w['equity'], '0.0000', '30.0000']]);

    $expenseAccount = isset($options['expenseAccountId'])
        ? FinanceSeed::account('6150', ['id' => $options['expenseAccountId'], 'type' => 'expense', 'normal_balance' => 'debit', 'subtype' => 'operating_expense'])
        : $w['operating'];
    $category = ExpenseSeed::category($expenseAccount, ['code' => 'RENT']);
    $expense = ExpenseSeed::expense($category, $w['branch'], $w['recorder'], [
        'id' => PEX_EXPENSE, 'status' => $options['status'] ?? 'approved', 'amount' => $options['amount'] ?? '25.0000',
        'approved_by' => $w['approver'], 'approved_at' => FinanceSeed::NOW, 'description' => 'SENTINEL description of the rent',
    ]);

    return [
        'w' => $w,
        'id' => $expense,
        'category' => $category,
        'expenseAccount' => $expenseAccount,
        'bank' => CashSeed::financialAccount($w['bank'], ['code' => 'BANK', 'type' => 'bank']),
        'till' => CashSeed::financialAccount($w['cash'], ['code' => 'TILL', 'branch_id' => $w['branch']]),
        'petty' => CashSeed::financialAccount($w['till'], ['code' => 'PETTY', 'type' => 'petty_cash']),
        // The ledger account each of the three financial accounts maps, named for the account that maps it.
        'bankLedger' => $w['bank'],
        'tillLedger' => $w['cash'],
        'pettyLedger' => $w['till'],
        'actor' => $w['payer'],
        'periodAdjuster' => strtoupper(FinanceSeed::actor('pex-period', FinancePermissions::EXPENSES_PAY, FinancePermissions::PERIODS_POST_ADJUSTMENT)),
    ];
}

/**
 * A valid pay request of the world's expense from the bank account, with `$over` merged on top.
 *
 * @param  array<string, mixed>  $x
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function pexBody(array $x, array $over = []): array
{
    return array_merge([
        'expense_payment_id' => PEX_PAYMENT,
        'expense_id' => $x['id'],
        'financial_account_id' => $x['bank'],
        'payment_date' => '2026-03-15',
        'reference' => 'BILL-77',
    ], $over);
}

/**
 * @param  array<array-key, mixed>  $body
 */
function pexRefusal(?string $actor, array $body): FinanceRefused|PostingRefused|AccountRefused
{
    return cashRefusal(fn () => pexPay($actor, $body));
}

function pexBalance(string $financialAccountId): string
{
    return app(FinancialAccounts::class)->balance($financialAccountId);
}

/**
 * @param  list<string>  $statements
 * @return list<string>
 */
function pexFinanceStatements(array $statements): array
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
 * @return list<array<string, mixed>>
 */
function pexAuditRows(): array
{
    return FinanceSeed::connection()->table('audit_logs')->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all();
}

/**
 * The statements after a BEGIN, each as `verb table`.
 *
 * @param  list<string>  $after
 * @return list<string>
 */
function pexKinds(array $after): array
{
    return array_map(static function (string $sql): string {
        $verb = strtolower(strtok(ltrim($sql), ' ') ?: '');
        preg_match('/\b(?:from|into|update)\s+"(\w+)"/i', $sql, $match);

        return $verb.' '.($match[1] ?? '?');
    }, $after);
}

// ------------------------------------------------------------------ AC-36, AC-37: the payment, whole

it('pays from a bank account, a till and a petty cash box, writing the entry, its two lines, the movement, the payment and the expense flip, each compared whole (AC-36, AC-37, AC-46)', function (string $source, string $ledgerKey, ?string $branchKey) {
    $x = pexWorld();
    $w = $x['w'];
    $account = $x[$source];
    $ledger = $x[$ledgerKey];
    $branch = $branchKey === null ? null : $w[$branchKey];
    $before = pexBalance($account);

    $view = pexPay($x['actor'], pexBody($x, ['financial_account_id' => $account]));

    $connection = FinanceSeed::connection();
    $entry = (array) $connection->table('journal_entries')->where('source_type', 'expense_payment')->where('source_id', PEX_PAYMENT)->first();
    $lines = $connection->table('journal_lines')->where('entry_id', $entry['id'])->orderBy('line_no')->get()->map(static fn (object $row): array => (array) $row)->all();
    $movement = (array) $connection->table('bank_transactions')->where('financial_account_id', $account)->where('type', 'expense_payment')->first();
    $payment = ExpenseSeed::row('expense_payments', PEX_PAYMENT);
    $expense = ExpenseSeed::row('expenses', PEX_EXPENSE);

    expect($entry)->toMatchArray([
        'source_type' => 'expense_payment', 'source_id' => PEX_PAYMENT, 'source_purpose' => 'payment', 'entry_date' => '2026-03-15', 'branch_id' => null,
        'description' => 'Expense payment RENT', 'posted_by' => $x['actor'], 'status' => 'posted', 'is_auto' => 0,
    ])->and(Money::stored($entry['total_debit']))->toBe('25.0000')
        ->and(Money::stored($entry['total_credit']))->toBe('25.0000')
        ->and($lines)->toHaveCount(2)
        ->and([$lines[0]['line_no'], strtoupper((string) $lines[0]['account_id']), Money::stored($lines[0]['debit']), Money::stored($lines[0]['credit']), $lines[0]['branch_id']])
        ->toBe([1, $x['expenseAccount'], '25.0000', '0.0000', $w['branch']])
        ->and([$lines[1]['line_no'], strtoupper((string) $lines[1]['account_id']), Money::stored($lines[1]['debit']), Money::stored($lines[1]['credit']), $lines[1]['branch_id']])
        ->toBe([2, strtoupper($ledger), '0.0000', '25.0000', $branch])
        ->and(Money::stored($movement['amount']))->toBe('-25.0000')
        ->and(array_diff_key($movement, ['id' => 1, 'amount' => 1]))->toBe([
            'financial_account_id' => $account, 'type' => 'expense_payment', 'transaction_date' => '2026-03-15', 'reference' => 'BILL-77',
            'contra_financial_account_id' => null, 'description' => 'Expense payment RENT', 'status' => 'pending', 'journal_entry_id' => $entry['id'],
            'transfer_id' => null, 'reversal_entry_id' => null, 'reversal_date' => null, 'reversal_reason' => null, 'reversed_at' => null, 'reversed_by' => null,
            'created_by' => $x['actor'], 'created_at' => '2026-11-10 10:00:00.000', 'updated_at' => '2026-11-10 10:00:00.000',
        ])
        ->and($payment)->not->toBeNull()
        ->and(array_diff_key((array) $payment, ['amount' => 1]))->toBe([
            'id' => PEX_PAYMENT, 'expense_id' => PEX_EXPENSE, 'financial_account_id' => $account, 'payment_date' => '2026-03-15', 'reference' => 'BILL-77',
            'status' => 'paid', 'bank_transaction_id' => $movement['id'], 'journal_entry_id' => $entry['id'], 'created_by' => $x['actor'],
            'reversal_entry_id' => null, 'reversal_date' => null, 'reversal_reason' => null, 'reversed_at' => null, 'reversed_by' => null,
            'created_at' => '2026-11-10 10:00:00.000', 'updated_at' => '2026-11-10 10:00:00.000',
        ])
        ->and(Money::stored($payment['amount'] ?? 0))->toBe('25.0000')
        ->and($expense['status'] ?? null)->toBe('paid')
        ->and($expense['posted_at'] ?? null)->toBe('2026-11-10 10:00:00.000')
        ->and($expense['updated_at'] ?? null)->toBe('2026-11-10 10:00:00.000')
        ->and(pexBalance($account))->toBe(bcsub($before, '25.0000', 4));

    expect(array_keys($view->toArray()))->toBe([
        'expense_id', 'category_id', 'category_code', 'branch_id', 'expense_date', 'amount', 'reference', 'description', 'status', 'recorded_by',
        'recorded_at', 'approved_by', 'approved_at', 'rejected_by', 'rejected_at', 'rejected_reason', 'cancelled_by', 'cancelled_at', 'cancel_reason',
        'paid_at', 'expense_payment_id', 'financial_account_id', 'payment_date', 'payment_reference', 'payment_status', 'bank_transaction_id',
        'journal_entry_id', 'journal_entry_number', 'paid_by', 'reversal_date', 'reversal_reason', 'reversal_entry_id', 'reversal_entry_number',
        'reversed_at', 'reversed_by', 'replayed',
    ])->and([$view->status, $view->amount, $view->expensePaymentId, $view->financialAccountId, $view->paymentDate, $view->paymentReference, $view->paymentStatus, $view->bankTransactionId, $view->journalEntryId, $view->journalEntryNumber, $view->paidBy, $view->replayed])
        ->toBe(['paid', '25.0000', PEX_PAYMENT, $account, '2026-03-15', 'BILL-77', 'paid', $movement['id'], $entry['id'], 'JE-000001', $x['actor'], false]);
})->with([
    'a bank account, company-wide' => ['bank', 'bankLedger', null],
    'a till, in a branch' => ['till', 'tillLedger', 'branch'],
    'a petty cash box' => ['petty', 'pettyLedger', null],
]);

it('writes exactly two audit rows, the journal\'s and the expense\'s, the second with the exact after and no description (AC-62)', function () {
    $x = pexWorld();
    $before = count(pexAuditRows());

    $view = pexPay($x['actor'], pexBody($x));
    $rows = array_slice(pexAuditRows(), $before);

    expect($rows)->toHaveCount(2)
        ->and($rows[0]['action'])->toBe('journal_entry_posted')
        ->and($rows[1]['module'])->toBe('finance')
        ->and($rows[1]['action'])->toBe('expense_paid')
        ->and($rows[1]['subject_type'])->toBe('expense')
        ->and($rows[1]['subject_id'])->toBe(PEX_EXPENSE)
        ->and($rows[1]['actor_id'])->toBe($x['actor'])
        ->and(json_decode((string) $rows[1]['before'], true))->toBeNull()
        ->and(json_decode((string) $rows[1]['after'], true))->toBe([
            'expense_payment_id' => PEX_PAYMENT, 'financial_account_id' => $x['bank'], 'payment_date' => '2026-03-15', 'amount' => '25.0000',
            'reference' => 'BILL-77', 'journal_entry_id' => $view->journalEntryId, 'journal_entry_number' => $view->journalEntryNumber,
            'bank_transaction_id' => $view->bankTransactionId,
        ]);
});

it('carries no caller text into an entry, a movement description, an audit row, a log line or a refusal: the reference only on the payment and the movement (AC-36, AC-62, D-18)', function () {
    $x = pexWorld();
    $lines = [];

    app('events')->listen(MessageLogged::class, static function (MessageLogged $event) use (&$lines): void {
        $lines[] = $event->message.' '.json_encode($event->context);
    });

    pexPay($x['actor'], pexBody($x, ['reference' => PEX_SENTINEL]));

    $refusal = pexRefusal($x['actor'], pexBody($x, ['expense_payment_id' => PEX_PAYMENT_2, 'reference' => PEX_SENTINEL]));
    $connection = FinanceSeed::connection();

    foreach (['journal_entries', 'journal_lines'] as $table) {
        foreach ($connection->table($table)->get() as $row) {
            Assert::assertStringNotContainsString('SENTINEL', json_encode((array) $row) ?: '', "caller text reached {$table}");
        }
    }

    foreach (['audit_logs', 'bank_transactions', 'expense_payments'] as $table) {
        foreach ($connection->table($table)->get() as $row) {
            Assert::assertStringNotContainsString('SENTINEL description', json_encode((array) $row) ?: '', "the description reached {$table}");
        }
    }

    Assert::assertStringNotContainsString('SENTINEL', $refusal->getMessage().json_encode($refusal instanceof FinanceRefused ? $refusal->context : []));
    Assert::assertStringNotContainsString('SENTINEL', implode("\n", $lines));

    $movement = (array) $connection->table('bank_transactions')->where('type', 'expense_payment')->first();

    expect($movement['reference'])->toBe(PEX_SENTINEL)->and($movement['description'])->toBe('Expense payment RENT');
});

// ------------------------------------------------------------------ AC-34, AC-35: the expense and the account

it('refuses an expense that is not approved as invalid_expense_status naming expense_id, with the status and the allowed list, and writes nothing (AC-34)', function (string $status) {
    $x = pexWorld(['status' => $status]);
    $state = expState();
    $rows = expRows();

    $refused = FinanceRefusals::expect(FinanceRefusal::InvalidExpenseStatus, fn () => pexPay($x['actor'], pexBody($x)));

    expect($refused->field)->toBe('expense_id')
        ->and($refused->context)->toBe(['status' => $status, 'allowed' => ['approved']])
        ->and(expState())->toBe($state)
        ->and(expRows())->toBe($rows);
})->with(['submitted', 'rejected', 'cancelled', 'reversed', 'paid']);

it('refuses a paid expense under a different payment id, and an unknown or malformed expense (AC-33, AC-34)', function () {
    $x = pexWorld();
    pexPay($x['actor'], pexBody($x));
    $state = expState();

    $refused = FinanceRefusals::expect(FinanceRefusal::InvalidExpenseStatus, fn () => pexPay($x['actor'], pexBody($x, ['expense_payment_id' => PEX_PAYMENT_2])));

    expect($refused->context)->toBe(['status' => 'paid', 'allowed' => ['approved']]);

    $unknown = FinanceRefusals::expect(FinanceRefusal::ExpenseNotFound, fn () => pexPay($x['actor'], pexBody($x, ['expense_payment_id' => PEX_PAYMENT_2, 'expense_id' => PEX_EXPENSE_2])));

    expect($unknown->field)->toBe('expense_id')->and($unknown->context)->toBe(['expense_id' => PEX_EXPENSE_2])
        ->and(FinanceRefusals::capture(fn () => pexPay($x['actor'], pexBody($x, ['expense_id' => 'nope'])))->reason)->toBe(FinanceRefusal::InvalidExpenseId)
        ->and(expState())->toBe($state);
});

it('refuses an unknown, deleted or inactive financial account naming financial_account_id with the id, after the expense status (AC-35)', function () {
    $x = pexWorld();
    $off = CashSeed::financialAccount(FinanceSeed::account('1013', ['subtype' => 'bank']), ['code' => 'OFF', 'type' => 'bank', 'is_active' => false]);
    $gone = CashSeed::financialAccount(FinanceSeed::account('1014', ['subtype' => 'bank']), ['code' => 'GONE', 'type' => 'bank', 'deleted_at' => FinanceSeed::NOW]);
    $state = expState();

    foreach ([
        'unknown' => [strtoupper((string) Str::ulid()), FinanceRefusal::FinancialAccountNotFound],
        'inactive' => [$off, FinanceRefusal::FinancialAccountInactive],
        'deleted' => [$gone, FinanceRefusal::FinancialAccountNotLive],
    ] as $label => [$account, $reason]) {
        $refused = FinanceRefusals::expect($reason, fn () => pexPay($x['actor'], pexBody($x, ['financial_account_id' => $account])), $label);

        expect($refused->field)->toBe('financial_account_id', $label)->and($refused->context)->toBe(['financial_account_id' => $account], $label);
    }

    expect(expState())->toBe($state);

    // The status is judged before the account: an unapproved expense on an unknown account is the status refusal.
    ExpenseSeed::expense($x['category'], $x['w']['branch'], $x['w']['recorder'], ['id' => PEX_EXPENSE_2, 'status' => 'submitted']);

    FinanceRefusals::expect(FinanceRefusal::InvalidExpenseStatus, fn () => pexPay($x['actor'], pexBody($x, ['expense_id' => PEX_EXPENSE_2, 'financial_account_id' => strtoupper((string) Str::ulid())])));
});

it('returns the chart refusal unchanged when the ledger account or the category\'s account was made unusable since (AC-35)', function () {
    $x = pexWorld();
    $connection = FinanceSeed::connection();
    $state = expState();

    $connection->table('accounts')->where('id', $x['w']['bank'])->update(['is_active' => false]);

    $refused = pexRefusal($x['actor'], pexBody($x));

    expect($refused)->toBeInstanceOf(PostingRefused::class)->and($refused->reason)->toBe(AccountRefusal::AccountInactive)
        ->and(expState())->toBe($state);

    $connection->table('accounts')->where('id', $x['w']['bank'])->update(['is_active' => true]);
    $connection->table('accounts')->where('id', $x['expenseAccount'])->update(['is_active' => false]);

    $other = pexRefusal($x['actor'], pexBody($x));

    expect($other)->toBeInstanceOf(PostingRefused::class)->and($other->reason)->toBe(AccountRefusal::AccountInactive)
        ->and(expState())->toBe($state);
});

it('accepts a company-wide account for any branch\'s expense and a branch\'s account for another branch\'s, and does not look at an inactive category or branch (AC-35, lesson 8)', function () {
    $x = pexWorld();
    $connection = FinanceSeed::connection();

    // The till belongs to the first branch; this expense belongs to the second.
    $second = ExpenseSeed::expense($x['category'], $x['w']['branch2'], $x['w']['recorder'], ['id' => PEX_EXPENSE_2, 'status' => 'approved', 'approved_by' => $x['w']['approver']]);
    $connection->table('expense_categories')->where('id', $x['category'])->update(['is_active' => false]);
    $connection->table('branches')->where('id', $x['w']['branch'])->update(['is_active' => false]);

    $first = pexPay($x['actor'], pexBody($x));
    $crossBranch = pexPay($x['actor'], pexBody($x, ['expense_payment_id' => PEX_PAYMENT_2, 'expense_id' => $second, 'financial_account_id' => $x['till']]));

    expect($first->status)->toBe('paid')->and($crossBranch->status)->toBe('paid');

    $lines = $connection->table('journal_lines')->whereIn('entry_id', $connection->table('journal_entries')->where('source_id', PEX_PAYMENT_2)->pluck('id')->all())->orderBy('line_no')->get();

    expect($lines[0]->branch_id)->toBe($x['w']['branch2'])->and($lines[1]->branch_id)->toBe($x['w']['branch']);
});

// ------------------------------------------------------------------ AC-38: the period gate

it('returns the period gate and the posting service refusals unchanged, keeping their field paths, with the expense still approved (AC-38)', function () {
    $x = pexWorld();
    $connection = FinanceSeed::connection();
    $connection->table('fiscal_periods')->where('id', $x['w']['periods'][3])->update(['status' => 'closed']);
    $connection->table('fiscal_periods')->where('id', $x['w']['periods'][4])->update(['status' => 'soft_closed']);
    $state = expState();

    foreach ([
        'closed, plain' => ['2026-03-15', PeriodRefusal::PeriodClosed, $x['actor']],
        'closed, with post_adjustment' => ['2026-03-15', PeriodRefusal::PeriodClosed, $x['periodAdjuster']],
        'soft closed, plain' => ['2026-04-15', PeriodRefusal::PeriodSoftClosed, $x['actor']],
        'no period' => ['2027-06-01', PeriodRefusal::NoFiscalPeriod, $x['actor']],
    ] as $label => [$date, $reason, $actor]) {
        $refused = pexRefusal($actor, pexBody($x, ['payment_date' => $date]));

        expect($refused)->toBeInstanceOf(PostingRefused::class, $label)
            ->and($refused->reason)->toBe($reason, $label)
            ->and($refused->field)->toBe('entry_date', $label)
            ->and(expState())->toBe($state)
            ->and(ExpenseSeed::row('expenses', PEX_EXPENSE)['status'] ?? null)->toBe('approved')
            ->and($connection->transactionLevel())->toBe(0);
    }

    // The key to post an adjustment into a soft-closed period decides it; the expense key alone does not.
    $view = pexPay($x['periodAdjuster'], pexBody($x, ['payment_date' => '2026-04-15']));

    expect($view->paymentDate)->toBe('2026-04-15')->and($view->status)->toBe('paid');
});

// ------------------------------------------------------------------ AC-39, AC-40: replay and conflict

it('replays the same payload after the period closed and the account was deactivated, with the first answer, no transaction, no row and no audit row (AC-39)', function () {
    $x = pexWorld();
    $body = pexBody($x);
    $first = pexPay($x['actor'], $body);
    $connection = FinanceSeed::connection();

    $connection->table('fiscal_periods')->where('id', $x['w']['periods'][3])->update(['status' => 'closed']);
    $connection->table('financial_accounts')->where('id', $x['bank'])->update(['is_active' => false]);
    $state = expState();

    // "BILL-77" and " BILL-77 " are one reference; another holder of the key may repeat it.
    $again = array_merge($body, ['reference' => ' BILL-77 ']);

    [$before, $after, $thrown] = cashStatementsAroundTransaction(fn () => pexPay($x['periodAdjuster'], $again));

    expect($thrown)->toBeNull()
        ->and($after)->toBe([])
        ->and(array_values(array_filter($before, static fn (string $sql): bool => preg_match('/^\s*(insert|update|delete)\b/i', $sql) === 1)))->toBe([])
        ->and(expState())->toBe($state);

    $replay = pexPay($x['actor'], $again);

    expect($replay->replayed)->toBeTrue()
        ->and(array_merge($replay->toArray(), ['replayed' => false]))->toEqual($first->toArray());
});

it('answers the replay of a payment that has since been reversed with status cancelled and replayed true, moving no money (AC-40)', function () {
    $x = pexWorld();
    $body = pexBody($x);
    pexPay($x['actor'], $body);
    $connection = FinanceSeed::connection();

    $connection->table('expense_payments')->where('id', PEX_PAYMENT)->update(['status' => 'cancelled', 'reversal_date' => '2026-03-20', 'reversal_reason' => 'Paid twice']);
    $connection->table('expenses')->where('id', PEX_EXPENSE)->update(['status' => 'reversed']);
    $state = expState();

    $replay = pexPay($x['actor'], $body);

    expect($replay->replayed)->toBeTrue()
        ->and($replay->paymentStatus)->toBe('cancelled')
        ->and($replay->status)->toBe('reversed')
        ->and(expState())->toBe($state);
});

it('refuses the same payment id with any single difference as idempotency_conflict, and an id never replays for another expense (AC-39)', function (array $change) {
    $x = pexWorld();
    pexPay($x['actor'], pexBody($x));
    ExpenseSeed::expense($x['category'], $x['w']['branch'], $x['w']['recorder'], ['id' => PEX_EXPENSE_2, 'status' => 'approved', 'approved_by' => $x['w']['approver']]);
    $state = expState();
    $rows = expRows();

    $override = $change === ['expense_id' => 'OTHER'] ? ['expense_id' => PEX_EXPENSE_2] : ($change === ['financial_account_id' => 'OTHER'] ? ['financial_account_id' => $x['till']] : $change);

    $refused = FinanceRefusals::expect(FinanceRefusal::IdempotencyConflict, fn () => pexPay($x['actor'], pexBody($x, $override)));

    expect($refused->field)->toBe('expense_payment_id')
        ->and($refused->context)->toBe(['expense_payment_id' => PEX_PAYMENT])
        ->and(expState())->toBe($state)
        ->and(expRows())->toBe($rows);
})->with([
    'expense' => [['expense_id' => 'OTHER']],
    'financial account' => [['financial_account_id' => 'OTHER']],
    'payment date' => [['payment_date' => '2026-03-16']],
    'reference' => [['reference' => 'BILL-78']],
    'reference removed' => [['reference' => null]],
]);

// ------------------------------------------------------------------ AC-41: races and the stand-in seams

/**
 * The real rows, except that the first `$blind` calls of `byIdUnlocked` answer "no such payment": the look-ups that were made
 * before a competing commit was visible. The stand-in has no second connection to race with.
 */
final class PexBlindPayments extends ExpensePaymentRows
{
    public int $lookups = 0;

    public function __construct(TenantConnection $tenant, private readonly int $blind)
    {
        parent::__construct($tenant);
    }

    public function byIdUnlocked(string $id): ?object
    {
        $this->lookups++;

        return $this->lookups <= $this->blind ? null : parent::byIdUnlocked($id);
    }
}

function pexBlind(int $calls): PexBlindPayments
{
    $rows = new PexBlindPayments(app(TenantConnection::class), $calls);
    app()->singleton(ExpensePaymentRows::class, fn () => $rows);

    return $rows;
}

it('answers a same-id race lost for the whole balance from the second look, never as insufficient_balance, even after the expense left approved (AC-41)', function (bool $samePayload) {
    $x = pexWorld(['amount' => '100.0000']);
    $body = pexBody($x);
    pexPay($x['actor'], $body);

    expect(pexBalance($x['bank']))->toBe('0.0000')
        ->and(ExpenseSeed::row('expenses', PEX_EXPENSE)['status'] ?? null)->toBe('paid');

    // The first look-up (before the transaction) did not see the winner; the second look, after the locks, does.
    $rows = pexBlind(1);
    $state = expState();

    if ($samePayload) {
        $view = pexPay($x['actor'], $body);

        expect($view->replayed)->toBeTrue()->and($view->amount)->toBe('100.0000')->and($rows->lookups)->toBe(2);
    } else {
        FinanceRefusals::expect(FinanceRefusal::IdempotencyConflict, fn () => pexPay($x['actor'], array_merge($body, ['reference' => 'BILL-78'])));
    }

    expect(expState())->toBe($state);
})->with(['the same payload' => [true], 'a different payload' => [false]]);

it('with no winner under the id, a payment that would overdraw is still refused for the balance, with the blind look-up (AC-41, AC-43)', function () {
    $x = pexWorld(['amount' => '100.0001']);
    pexBlind(1);

    $refused = FinanceRefusals::expect(FinanceRefusal::InsufficientBalance, fn () => pexPay($x['actor'], pexBody($x)));

    expect($refused->field)->toBe('financial_account_id')->and($refused->context)->toBe(['balance' => '100.0000', 'amount' => '100.0001']);
});

/** The real rows, except that the locked read shows the expense as it was before the winner paid it: approved. */
final class PexStaleApprovedExpenses extends ExpenseRows
{
    public function byIdForUpdate(string $id): ?object
    {
        $row = parent::byIdForUpdate($id);

        return $row === null ? null : (object) array_merge((array) $row, ['status' => 'approved']);
    }
}

it('lets the posting service answer a race both looks missed, and judges that answer against the winner\'s row (AC-41)', function (bool $samePayload) {
    $x = pexWorld();
    $body = pexBody($x);
    pexPay($x['actor'], $body);
    pexBlind(2);
    app()->singleton(ExpenseRows::class, fn () => new PexStaleApprovedExpenses(app(TenantConnection::class)));
    $state = expState();

    if ($samePayload) {
        $view = pexPay($x['actor'], $body);

        expect($view->replayed)->toBeTrue()->and($view->amount)->toBe('25.0000');
    } else {
        FinanceRefusals::expect(FinanceRefusal::IdempotencyConflict, fn () => pexPay($x['actor'], array_merge($body, ['reference' => 'BILL-78'])));
    }

    expect(expState())->toBe($state);
})->with(['the same payload' => [true], 'a different payload' => [false]]);

it('answers a winner whose entry the key does not name from the primary key: the insert collides, the transaction is rolled back and the winner answers, no database error (AC-37, AC-41)', function () {
    $x = pexWorld();
    $connection = FinanceSeed::connection();

    // A stored payment under the id whose entry is keyed to another source: the posting service finds the key free.
    $winner = ExpenseSeed::paid($x['w']['periods'][3], $x['bank'], $x['expenseAccount'], $x['w']['branch'], $x['w']['recorder'], [
        'expense' => ['id' => PEX_EXPENSE_2, 'status' => 'approved'], 'payment' => ['id' => PEX_PAYMENT, 'reference' => 'BILL-77'],
    ]);
    $connection->table('journal_entries')->where('id', $winner['entry'])->update(['source_id' => strtoupper((string) Str::ulid())]);
    pexBlind(2);
    $state = expState();

    $view = pexPay($x['actor'], pexBody($x, ['expense_id' => PEX_EXPENSE_2]));

    expect($view->replayed)->toBeTrue()
        ->and($view->expensePaymentId)->toBe(PEX_PAYMENT)
        ->and(expState())->toBe($state)
        ->and($connection->transactionLevel())->toBe(0);
});

it('rethrows a unique violation when no payment carries the id and the expense is still approved, and names the status when it is not (AC-37)', function () {
    $x = pexWorld();
    $connection = FinanceSeed::connection();

    // A payment of this expense under another id, whose expense row still reads approved: `unique (expense_id)` fires.
    ExpenseSeed::paid($x['w']['periods'][3], $x['bank'], $x['expenseAccount'], $x['w']['branch'], $x['w']['recorder'], [
        'expense' => ['id' => PEX_EXPENSE_2, 'status' => 'approved'], 'payment' => ['id' => PEX_PAYMENT_2],
    ]);
    $state = expState();

    expect(fn () => pexPay($x['actor'], pexBody($x, ['expense_id' => PEX_EXPENSE_2])))->toThrow(UniqueConstraintViolationException::class)
        ->and(expState())->toBe($state)
        ->and($connection->transactionLevel())->toBe(0);

    // The same collision when the locked read was stale and the expense has meanwhile been paid: the status answers.
    $connection->table('expenses')->where('id', PEX_EXPENSE_2)->update(['status' => 'paid']);
    app()->singleton(ExpenseRows::class, fn () => new PexStaleApprovedExpenses(app(TenantConnection::class)));

    $refused = FinanceRefusals::expect(FinanceRefusal::InvalidExpenseStatus, fn () => pexPay($x['actor'], pexBody($x, ['expense_id' => PEX_EXPENSE_2])));

    expect($refused->context)->toBe(['status' => 'paid', 'allowed' => ['approved']])
        ->and(expState())->toBe($state);
});

// ------------------------------------------------------------------ AC-42: corrupt data

it('throws a RuntimeException, never a refusal, when an entry exists under the key and no payment carries the id, for both answers of the service, and writes nothing (AC-42)', function (bool $samePayload) {
    $x = pexWorld();
    CashSeed::entry($x['w']['periods'][3], '2026-03-15', [[$x['expenseAccount'], '25.0000', '0.0000'], [$x['w']['bank'], '0.0000', '25.0000']], 'posted', [
        'source_type' => 'expense_payment', 'source_id' => PEX_PAYMENT, 'source_purpose' => 'payment', 'description' => $samePayload ? 'Expense payment RENT' : 'Something else',
    ]);
    $state = expState();
    $rows = expRows();

    expect(fn () => pexPay($x['actor'], pexBody($x, ['expense_id' => $x['id']])))->toThrow(RuntimeException::class, 'no payment carries the id')
        ->and(expState())->toBe($state)
        ->and(expRows())->toBe($rows)
        ->and(FinanceSeed::connection()->transactionLevel())->toBe(0);
})->with(['an identical entry (the service answers a replay)' => [true], 'a different entry (the service answers a conflict)' => [false]]);

it('treats a stored payment whose movement was deleted, or whose entry is not two lines, as corrupt on every replay (AC-42)', function () {
    $x = pexWorld();
    $view = pexPay($x['actor'], pexBody($x));
    $connection = FinanceSeed::connection();

    $connection->table('journal_lines')->where('entry_id', $view->journalEntryId)->where('line_no', 2)->delete();

    expect(fn () => pexPay($x['actor'], pexBody($x)))->toThrow(RuntimeException::class);

    $connection->table('expense_payments')->where('id', PEX_PAYMENT)->update(['bank_transaction_id' => null]);

    expect(fn () => pexPay($x['actor'], pexBody($x)))->toThrow(RuntimeException::class);
});

// ------------------------------------------------------------------ AC-43, AC-46: the overdraft rule and the balance

it('lets an amount equal to the balance through, leaving 0.0000 (AC-43)', function (string $source, string $balance) {
    $x = pexWorld(['amount' => $balance]);

    $view = pexPay($x['actor'], pexBody($x, ['financial_account_id' => $x[$source]]));

    expect($view->status)->toBe('paid')->and(pexBalance($x[$source]))->toBe('0.0000');
})->with([
    'a bank account' => ['bank', '100.0000'],
    'a till' => ['till', '50.0000'],
    'a petty cash box' => ['petty', '30.0000'],
]);

it('refuses 0.0001 more than the balance with both figures and writes nothing (AC-43)', function (string $source, string $balance, string $over) {
    $x = pexWorld(['amount' => $over]);
    $state = expState();

    $refused = FinanceRefusals::expect(FinanceRefusal::InsufficientBalance, fn () => pexPay($x['actor'], pexBody($x, ['financial_account_id' => $x[$source]])));

    expect($refused->field)->toBe('financial_account_id')
        ->and($refused->context)->toBe(['balance' => $balance, 'amount' => $over])
        ->and(expState())->toBe($state);
})->with([
    'a bank account' => ['bank', '100.0000', '100.0001'],
    'a till' => ['till', '50.0000', '50.0001'],
    'a petty cash box' => ['petty', '30.0000', '30.0001'],
]);

it('lets an account with allow_negative go below zero and never reads the balance for it (AC-43)', function () {
    $x = pexWorld(['amount' => '150.0000']);
    FinanceSeed::connection()->table('financial_accounts')->where('id', $x['bank'])->update(['allow_negative' => true]);

    [$statements, $thrown] = cashStatements(fn () => pexPay($x['actor'], pexBody($x)));

    expect($thrown)->toBeNull()
        ->and(array_values(array_filter(cashStatementsOn($statements, 'journal_lines'), static fn (string $sql): bool => preg_match('/\bsum\(/i', $sql) === 1)))->toBe([])
        ->and(pexBalance($x['bank']))->toBe('-50.0000');
});

it('checks a future-dated payment against today\'s all-dates balance, and the balance counts it at once (AC-43, AC-46)', function () {
    $x = pexWorld(['amount' => '100.0000']);

    pexPay($x['actor'], pexBody($x, ['payment_date' => '2026-12-20']));

    expect(pexBalance($x['bank']))->toBe('0.0000');
});

it('makes the financial account undeletable after a payment (has_movements) (AC-46)', function () {
    $x = pexWorld();
    pexPay($x['actor'], pexBody($x, ['financial_account_id' => $x['petty']]));

    $refused = FinanceRefusals::capture(fn () => app(DeleteFinancialAccountHandler::class)->handle(new DeleteFinancialAccount($x['petty'], $x['w']['actor'])));

    expect($refused->reason)->toBe(FinanceRefusal::HasMovements);
});

// ------------------------------------------------------------------ AC-37: forced failures leave nothing

it('leaves no entry, no row, no audit row and the same next number when the movement insert, the payment insert, the expense flip (also losing its compare-and-set) or the audit write fails (AC-37)', function (string $failing) {
    $x = pexWorld();
    $state = expState();
    $rows = expRows();

    if ($failing === 'movement') {
        app()->bind(BankTransactionWriter::class, fn () => new class(app(TenantConnection::class)) extends BankTransactionWriter
        {
            public function insertTransaction(array $row): void
            {
                throw new RuntimeException('forced failure on the movement insert');
            }
        });
    } elseif ($failing === 'payment') {
        app()->bind(ExpensePaymentWriter::class, fn () => new class(app(TenantConnection::class)) extends ExpensePaymentWriter
        {
            public function insert(array $row): void
            {
                throw new RuntimeException('forced failure on the payment insert');
            }
        });
    } elseif ($failing === 'flip') {
        app()->bind(ExpenseWriter::class, fn () => new class(app(TenantConnection::class)) extends ExpenseWriter
        {
            public function markPaid(string $id, string $now): int
            {
                throw new RuntimeException('forced failure on the expense flip');
            }
        });
    } elseif ($failing === 'flip lost') {
        app()->bind(ExpenseWriter::class, fn () => new class(app(TenantConnection::class)) extends ExpenseWriter
        {
            public function markPaid(string $id, string $now): int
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
                if ($action === 'expense_paid') {
                    throw new RuntimeException('forced failure on the audit write');
                }

                $this->inner->record($module, $actorId, $action, $subjectType, $subjectId, $before, $after, $branchId);
            }
        });
    }

    expect(fn () => pexPay($x['actor'], pexBody($x)))->toThrow(RuntimeException::class)
        ->and(expState())->toBe($state)
        ->and(expRows())->toBe($rows)
        ->and(FinanceSeed::connection()->transactionLevel())->toBe(0);
})->with(['movement', 'payment', 'flip', 'flip lost', 'audit']);

it('keeps the caller\'s reference out of the failure of each of its three writes, out of the log and out of every previous exception, and writes nothing (AC-64, D-18)', function (string $table, string $verb) {
    $x = pexWorld();
    $connection = FinanceSeed::connection();
    $connection->unprepared('CREATE TRIGGER pex_forced_failure BEFORE '.$verb.' ON '.$table.' BEGIN SELECT RAISE(ABORT, \'forced\'); END');
    $state = expState();
    $lines = [];

    app('events')->listen(MessageLogged::class, static function (MessageLogged $event) use (&$lines): void {
        $lines[] = $event->message.' '.json_encode($event->context);
    });

    $thrown = null;

    try {
        pexPay($x['actor'], pexBody($x, ['reference' => PEX_SENTINEL]));
    } catch (Throwable $caught) {
        $thrown = $caught;
    }

    expect($thrown)->toBeInstanceOf(Throwable::class);

    for ($error = $thrown; $error !== null; $error = $error->getPrevious()) {
        Assert::assertStringNotContainsString(PEX_SENTINEL, $error->getMessage().$error->getTraceAsString().(string) $error);
    }

    expect($thrown?->getPrevious())->toBeNull();

    Assert::assertStringNotContainsString(PEX_SENTINEL, implode("\n", $lines));

    $connection->unprepared('DROP TRIGGER pex_forced_failure');

    expect(expState())->toBe($state)->and($connection->transactionLevel())->toBe(0);
})->with([
    'the movement insert' => ['bank_transactions', 'INSERT'],
    'the payment insert' => ['expense_payments', 'INSERT'],
    'the expense flip' => ['expenses', 'UPDATE'],
]);

// ------------------------------------------------------------------ AC-44: a peek that missed a row (lesson 6)

/**
 * The real rows, except that the first `$blind` calls of `payPeekUnlocked` answer "no such expense", as a recording that
 * committed between the peek and the lock would leave it.
 */
final class PexMissedExpensePeek extends ExpenseRows
{
    public int $peeks = 0;

    public function __construct(TenantConnection $tenant, private readonly int $blind)
    {
        parent::__construct($tenant);
    }

    public function payPeekUnlocked(string $id): ?object
    {
        $this->peeks++;

        return $this->peeks <= $this->blind ? null : parent::payPeekUnlocked($id);
    }
}

/** The real rows, except that the first `$blind` locked reads answer "no such expense". */
final class PexMissedExpenseLock extends ExpenseRows
{
    public int $locks = 0;

    public function __construct(TenantConnection $tenant, private readonly int $blind)
    {
        parent::__construct($tenant);
    }

    public function byIdForUpdate(string $id): ?object
    {
        $this->locks++;

        return $this->locks <= $this->blind ? null : parent::byIdForUpdate($id);
    }
}

/** The real rows, except that the peek names another category: a locked expense whose category differs from the one looked at. */
final class PexOtherCategoryPeek extends ExpenseRows
{
    public function __construct(TenantConnection $tenant, private readonly string $category)
    {
        parent::__construct($tenant);
    }

    public function payPeekUnlocked(string $id): ?object
    {
        $peek = parent::payPeekUnlocked($id);

        return $peek === null ? null : (object) array_merge((array) $peek, ['category_id' => $this->category]);
    }
}

/** The real rows, except that the first `$blind` peeks answer "no such financial account". */
final class PexMissedAccountPeek extends FinancialAccountRows
{
    public int $peeks = 0;

    public function __construct(TenantConnection $tenant, private readonly int $blind)
    {
        parent::__construct($tenant);
    }

    public function ledgerAccountsUnlocked(array $ids): array
    {
        $this->peeks++;

        return $this->peeks <= $this->blind ? [] : parent::ledgerAccountsUnlocked($ids);
    }
}

it('retries once with fresh peeks when the expense, its lock or the financial account was missed, and pays (AC-44, lesson 6)', function (string $missed) {
    $x = pexWorld();
    $tenant = app(TenantConnection::class);

    if ($missed === 'expense peek') {
        $rows = new PexMissedExpensePeek($tenant, 1);
        app()->singleton(ExpenseRows::class, fn () => $rows);
        $reads = static fn (): int => $rows->peeks;
    } elseif ($missed === 'expense lock') {
        $rows = new PexMissedExpenseLock($tenant, 1);
        app()->singleton(ExpenseRows::class, fn () => $rows);
        $reads = static fn (): int => $rows->locks;
    } else {
        $rows = new PexMissedAccountPeek($tenant, 1);
        app()->singleton(FinancialAccountRows::class, fn () => $rows);
        $reads = static fn (): int => $rows->peeks;
    }

    $view = pexPay($x['actor'], pexBody($x));

    expect($view->replayed)->toBeFalse()
        ->and($view->status)->toBe('paid')
        ->and($reads())->toBe(2)
        ->and(pexBalance($x['bank']))->toBe('75.0000')
        ->and(FinanceSeed::connection()->table('journal_entries')->where('source_id', PEX_PAYMENT)->count())->toBe(1)
        ->and(FinanceSeed::connection()->table('bank_transactions')->where('type', 'expense_payment')->count())->toBe(1)
        ->and(FinanceSeed::connection()->transactionLevel())->toBe(0);
})->with(['expense peek', 'expense lock', 'financial account peek']);

it('retries only once: a miss that repeats ends in a RuntimeException and leaves nothing written (AC-44)', function (string $missed) {
    $x = pexWorld();
    $state = expState();
    $tenant = app(TenantConnection::class);

    if ($missed === 'expense peek') {
        app()->singleton(ExpenseRows::class, fn () => new PexMissedExpensePeek($tenant, 99));
    } elseif ($missed === 'expense lock') {
        app()->singleton(ExpenseRows::class, fn () => new PexMissedExpenseLock($tenant, 99));
    } else {
        app()->singleton(FinancialAccountRows::class, fn () => new PexMissedAccountPeek($tenant, 99));
    }

    expect(fn () => pexPay($x['actor'], pexBody($x)))->toThrow(RuntimeException::class, 'missed by two peeks')
        ->and(expState())->toBe($state)
        ->and(FinanceSeed::connection()->transactionLevel())->toBe(0);
})->with(['expense peek', 'expense lock', 'financial account peek']);

it('raises corrupt data when the locked expense\'s category differs from the one the peek named (AC-44)', function () {
    $x = pexWorld();
    $other = ExpenseSeed::category($x['w']['other'], ['code' => 'OTHER']);
    app()->singleton(ExpenseRows::class, fn () => new PexOtherCategoryPeek(app(TenantConnection::class), $other));
    $state = expState();

    expect(fn () => pexPay($x['actor'], pexBody($x)))->toThrow(RuntimeException::class, 'changed under its own lock')
        ->and(expState())->toBe($state);
});

// ------------------------------------------------------------------ AC-59 to AC-61: the key first, key separation

it('refuses a caller without finance.expenses.pay before the body is read, whatever the body, with no Finance statement (AC-60, lesson 5)', function () {
    $x = pexWorld();
    $state = expState();
    $nobody = FinanceSeed::actor('pex-nobody', FinancePermissions::CASH_VIEW);

    foreach ([
        [],
        ['nonsense' => 1],
        pexBody($x, ['expense_payment_id' => 'nope']),
        pexBody($x, ['expense_id' => 'nope']),
        pexBody($x, ['financial_account_id' => 'nope']),
        pexBody($x, ['payment_date' => '2026-02-30']),
        pexBody($x, ['amount' => 12.5, 'method' => 'cash', 'description' => 'x', 'branch_id' => 'x']),
        pexBody($x),
    ] as $index => $body) {
        foreach ([$nobody, null, 'not-an-id'] as $actor) {
            [$statements, $thrown] = cashStatements(fn () => pexPay($actor, $body));

            expect($thrown)->toBeInstanceOf(FinanceRefused::class, (string) $index)
                ->and($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::NotPermitted, (string) $index)
                ->and(pexFinanceStatements($statements))->toBe([], (string) $index);
        }
    }

    expect(expState())->toBe($state);
});

it('does not let any other key pay, and lets a holder of exactly the pay key pay, the recorder and the approver included (AC-60, D-6, D-7)', function () {
    $x = pexWorld();
    $state = expState();

    foreach (FinancePermissions::KEYS as $key) {
        if ($key === FinancePermissions::EXPENSES_PAY) {
            continue;
        }

        $actor = FinanceSeed::actor('pex-key-'.str_replace('.', '-', $key), $key);

        expect(FinanceRefusals::capture(fn () => pexPay($actor, pexBody($x)))->reason)->toBe(FinanceRefusal::NotPermitted, $key);
    }

    expect(expState())->toBe($state);

    $recorderAndPayer = strtoupper(FinanceSeed::actor('pex-both', FinancePermissions::EXPENSES_RECORD, FinancePermissions::EXPENSES_PAY));
    $own = ExpenseSeed::expense($x['category'], $x['w']['branch'], $recorderAndPayer, ['id' => PEX_EXPENSE_2, 'status' => 'approved', 'approved_by' => $x['w']['approver']]);
    $approverAndPayer = strtoupper(FinanceSeed::actor('pex-approver-pay', FinancePermissions::EXPENSES_APPROVE, FinancePermissions::EXPENSES_PAY));

    expect(pexPay($recorderAndPayer, pexBody($x, ['expense_payment_id' => PEX_PAYMENT_2, 'expense_id' => $own]))->paidBy)->toBe($recorderAndPayer)
        ->and(pexPay($approverAndPayer, pexBody($x))->paidBy)->toBe($approverAndPayer);
});

it('refuses unknown keys naming the offender and checks the fields in the fixed order, before any Finance statement (AC-32, AC-33)', function () {
    $x = pexWorld();

    foreach (['amount', 'method', 'description', 'branch_id', 'notes'] as $key) {
        [$statements, $thrown] = cashStatements(fn () => pexPay($x['actor'], pexBody($x, [$key => 'x'])));

        expect($thrown)->toBeInstanceOf(FinanceRefused::class, $key)
            ->and($thrown instanceof FinanceRefused ? [$thrown->reason, $thrown->field] : null)->toBe([FinanceRefusal::UnknownField, $key])
            ->and(pexFinanceStatements($statements))->toBe([], $key);
    }

    $everythingWrong = ['expense_payment_id' => 'x', 'expense_id' => 'x', 'financial_account_id' => 'x', 'payment_date' => 'x', 'reference' => str_repeat('r', 101)];
    $order = [
        'expense_payment_id' => FinanceRefusal::InvalidExpensePaymentId,
        'expense_id' => FinanceRefusal::InvalidExpenseId,
        'financial_account_id' => FinanceRefusal::Validation,
        'payment_date' => FinanceRefusal::InvalidDate,
        'reference' => FinanceRefusal::Validation,
    ];
    $good = ['expense_payment_id' => PEX_PAYMENT, 'expense_id' => $x['id'], 'financial_account_id' => $x['bank'], 'payment_date' => '2026-03-15'];

    // One row per adjacent pair: while the earlier fields are wrong the earliest is the one reported, and mending it moves to the next.
    foreach ($order as $field => $reason) {
        $refused = FinanceRefusals::capture(fn () => pexPay($x['actor'], $everythingWrong));

        expect($refused->reason)->toBe($reason, $field)->and($refused->field)->toBe($field);

        $everythingWrong[$field] = $good[$field] ?? 'fine';
    }
});

// ------------------------------------------------------------------ plan Rulings 9 and 11: the construction on the stand-in

it('looks the payment up and peeks the financial account and the expense before the transaction, then locks the two accounts ascending, the financial account, the expense, reads the payment, then the balance, then posts and writes (both id orders)', function (string $categoryAccountId) {
    $x = pexWorld(['expenseAccountId' => $categoryAccountId]);
    $ledger = strtoupper($x['w']['bank']);

    [$before, $after, $thrown, $bindings] = cashStatementsAroundTransaction(fn () => pexPay($x['actor'], pexBody($x)));

    expect($thrown)->toBeNull();

    $outside = pexKinds(pexFinanceStatements($before));
    $kinds = pexKinds($after);

    expect($outside)->toBe(['select expense_payments', 'select financial_accounts', 'select expenses'])
        ->and(array_slice($kinds, 0, 6))->toBe([
            'select accounts', 'select accounts', 'select financial_accounts', 'select expenses', 'select expense_payments', 'select journal_lines',
        ]);

    $first = strtoupper((string) $bindings[0][0]);
    $second = strtoupper((string) $bindings[1][0]);

    expect($first < $second)->toBeTrue('the two accounts are locked in ascending id order')
        ->and([$first, $second])->toEqualCanonicalizing([strtoupper($categoryAccountId), $ledger])
        ->and(strtoupper($categoryAccountId) < $ledger)->toBe($categoryAccountId === PEX_LOW);

    $entry = array_search('insert journal_entries', $kinds, true);
    $movement = array_search('insert bank_transactions', $kinds, true);
    $payment = array_search('insert expense_payments', $kinds, true);
    $flip = array_search('update expenses', $kinds, true);

    expect($entry)->toBeInt()->and($movement)->toBeInt()->and($payment)->toBeInt()->and($flip)->toBeInt()
        ->and($entry < $movement)->toBeTrue('the entry is posted before the movement')
        ->and($movement < $payment)->toBeTrue('the movement is written before the payment that names it')
        ->and($payment < $flip)->toBeTrue('the expense flips last');
})->with([
    'the category account below the ledger account' => [PEX_LOW],
    'the category account above the ledger account' => [PEX_HIGH],
]);

it('makes no balance read for an account that may go negative, and still takes every lock first (construction)', function () {
    $x = pexWorld();
    FinanceSeed::connection()->table('financial_accounts')->where('id', $x['bank'])->update(['allow_negative' => true]);

    [, $after, $thrown] = cashStatementsAroundTransaction(fn () => pexPay($x['actor'], pexBody($x)));

    expect($thrown)->toBeNull()
        ->and(array_slice(pexKinds($after), 0, 5))->toBe(['select accounts', 'select accounts', 'select financial_accounts', 'select expenses', 'select expense_payments'])
        ->and(pexKinds($after)[5])->not->toBe('select journal_lines');
});

it('begins no transaction for a replay, a refusal before the transaction or an unauthorised call (construction)', function () {
    $x = pexWorld();
    pexPay($x['actor'], pexBody($x));
    $began = 0;

    FinanceSeed::connection()->getEventDispatcher()?->listen(TransactionBeginning::class, static function () use (&$began): void {
        $began++;
    });

    pexPay($x['actor'], pexBody($x));
    pexRefusal($x['actor'], pexBody($x, ['payment_date' => 'nope']));
    pexRefusal(null, pexBody($x));

    expect($began)->toBe(0);
});
