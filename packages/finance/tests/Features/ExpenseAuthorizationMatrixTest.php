<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Features;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Finance\AccountRefused;
use Flexipos\Contracts\Finance\FinancialAccounts;
use Flexipos\Contracts\Finance\PostingRefused;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Features\ApproveExpense\ApproveExpense;
use Flexipos\Finance\Features\ApproveExpense\ApproveExpenseHandler;
use Flexipos\Finance\Features\CancelExpense\CancelExpense;
use Flexipos\Finance\Features\CancelExpense\CancelExpenseHandler;
use Flexipos\Finance\Features\CreateExpenseCategory\CreateExpenseCategory;
use Flexipos\Finance\Features\CreateExpenseCategory\CreateExpenseCategoryHandler;
use Flexipos\Finance\Features\DeactivateExpenseCategory\DeactivateExpenseCategory;
use Flexipos\Finance\Features\DeactivateExpenseCategory\DeactivateExpenseCategoryHandler;
use Flexipos\Finance\Features\DeleteExpenseCategory\DeleteExpenseCategory;
use Flexipos\Finance\Features\DeleteExpenseCategory\DeleteExpenseCategoryHandler;
use Flexipos\Finance\Features\GetExpense\GetExpense;
use Flexipos\Finance\Features\GetExpense\GetExpenseHandler;
use Flexipos\Finance\Features\GetExpenseCategory\GetExpenseCategory;
use Flexipos\Finance\Features\GetExpenseCategory\GetExpenseCategoryHandler;
use Flexipos\Finance\Features\ListExpenseCategories\ListExpenseCategories;
use Flexipos\Finance\Features\ListExpenseCategories\ListExpenseCategoriesHandler;
use Flexipos\Finance\Features\ListExpenses\ListExpenses;
use Flexipos\Finance\Features\ListExpenses\ListExpensesHandler;
use Flexipos\Finance\Features\PayExpense\PayExpense;
use Flexipos\Finance\Features\PayExpense\PayExpenseHandler;
use Flexipos\Finance\Features\PostBankTransaction\PostBankTransaction;
use Flexipos\Finance\Features\PostBankTransaction\PostBankTransactionHandler;
use Flexipos\Finance\Features\PostManualJournalEntry\PostManualJournalEntry;
use Flexipos\Finance\Features\PostManualJournalEntry\PostManualJournalEntryHandler;
use Flexipos\Finance\Features\ReactivateExpenseCategory\ReactivateExpenseCategory;
use Flexipos\Finance\Features\ReactivateExpenseCategory\ReactivateExpenseCategoryHandler;
use Flexipos\Finance\Features\RecordExpense\RecordExpense;
use Flexipos\Finance\Features\RecordExpense\RecordExpenseHandler;
use Flexipos\Finance\Features\RejectExpense\RejectExpense;
use Flexipos\Finance\Features\RejectExpense\RejectExpenseHandler;
use Flexipos\Finance\Features\ReverseBankTransaction\ReverseBankTransaction;
use Flexipos\Finance\Features\ReverseBankTransaction\ReverseBankTransactionHandler;
use Flexipos\Finance\Features\ReverseExpensePayment\ReverseExpensePayment;
use Flexipos\Finance\Features\ReverseExpensePayment\ReverseExpensePaymentHandler;
use Flexipos\Finance\Features\ReverseJournalEntry\ReverseJournalEntry;
use Flexipos\Finance\Features\ReverseJournalEntry\ReverseJournalEntryHandler;
use Flexipos\Finance\Features\UpdateExpenseCategory\UpdateExpenseCategory;
use Flexipos\Finance\Features\UpdateExpenseCategory\UpdateExpenseCategoryHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Support\Authorize;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\ExpenseSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-046 plan step I1 - the authorization matrix over the fifteen expense
| slices (AC-59 to AC-61, AC-63), key separation, and two tenants (AC-71)
|--------------------------------------------------------------------------
|
| Each slice needs exactly one key, so the matrix is the `BankTransaction
| AuthorizationMatrixTest` shape with one key per row. For each slice and each
| kind of caller without its key:
|
|   - the call is refused `not_permitted`, naming that key and nothing finer;
|   - **no statement on an expense, cash, journal, account or period table ran**
|     and **no transaction began** (an `Authorize` placed after the body is read
|     or the transaction opens is red), both proven by listeners on the tenant
|     connection;
|   - nothing was written;
|   - the holder of exactly the needed key is NOT refused `not_permitted` (the
|     control: the cases above would pass against a handler that refuses
|     everyone).
|
| Key separation is proved over every Finance key, read dynamically from
| `FinancePermissions::KEYS`, so a key added later is judged without an edit.
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/expense-fixture.php';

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

/**
 * The world every call below names a real target in: a funded bank account, a category, a submitted, an approved and a paid
 * expense (the last with its payment, movement and entry), and the ids of each.
 *
 * @return array<string, mixed>
 */
function emxWorld(): array
{
    $w = expWorld();
    CashSeed::entry($w['periods'][1], '2026-01-10', [[$w['bank'], '100.0000', '0.0000'], [$w['equity'], '0.0000', '100.0000']]);

    $bank = CashSeed::financialAccount($w['bank'], ['code' => 'BANK', 'type' => 'bank']);
    $category = ExpenseSeed::category($w['operating'], ['code' => 'RENT']);
    $submitted = ExpenseSeed::expense($category, $w['branch'], $w['recorder'], ['status' => 'submitted']);
    $approved = ExpenseSeed::expense($category, $w['branch'], $w['recorder'], ['status' => 'approved', 'approved_by' => $w['approver'], 'approved_at' => FinanceSeed::NOW]);
    $paid = ExpenseSeed::paid($w['periods'][3], $bank, $w['operating'], $w['branch'], $w['recorder']);

    return ['w' => $w, 'bank' => $bank, 'category' => $category, 'submitted' => $submitted, 'approved' => $approved, 'paid' => $paid];
}

/**
 * Every slice: the one key it needs and a call that names a real target.
 *
 * @return array<string, array{0: string, 1: callable(?string, array<string, mixed>): mixed}>
 */
function emxSlices(): array
{
    return [
        'CreateExpenseCategory' => [FinancePermissions::EXPENSES_CATEGORIES, fn (?string $actor, array $x) => app(CreateExpenseCategoryHandler::class)->handle(new CreateExpenseCategory([
            'code' => 'FUEL', 'name' => 'Fuel', 'account_id' => $x['w']['other'],
        ], $actor))],
        'UpdateExpenseCategory' => [FinancePermissions::EXPENSES_CATEGORIES, fn (?string $actor, array $x) => app(UpdateExpenseCategoryHandler::class)->handle(new UpdateExpenseCategory($x['category'], ['name' => 'Renamed'], $actor))],
        'DeactivateExpenseCategory' => [FinancePermissions::EXPENSES_CATEGORIES, fn (?string $actor, array $x) => app(DeactivateExpenseCategoryHandler::class)->handle(new DeactivateExpenseCategory($x['category'], $actor))],
        'ReactivateExpenseCategory' => [FinancePermissions::EXPENSES_CATEGORIES, fn (?string $actor, array $x) => app(ReactivateExpenseCategoryHandler::class)->handle(new ReactivateExpenseCategory($x['category'], $actor))],
        'DeleteExpenseCategory' => [FinancePermissions::EXPENSES_CATEGORIES, fn (?string $actor, array $x) => app(DeleteExpenseCategoryHandler::class)->handle(new DeleteExpenseCategory($x['category'], $actor))],
        'RecordExpense' => [FinancePermissions::EXPENSES_RECORD, fn (?string $actor, array $x) => app(RecordExpenseHandler::class)->handle(new RecordExpense([
            'expense_id' => strtoupper((string) Str::ulid()), 'category_id' => $x['category'], 'branch_id' => $x['w']['branch'], 'expense_date' => '2026-03-10',
            'amount' => '12.5', 'description' => 'A bill',
        ], $actor))],
        'ApproveExpense' => [FinancePermissions::EXPENSES_APPROVE, fn (?string $actor, array $x) => app(ApproveExpenseHandler::class)->handle(new ApproveExpense(['expense_id' => $x['submitted']], $actor))],
        'RejectExpense' => [FinancePermissions::EXPENSES_APPROVE, fn (?string $actor, array $x) => app(RejectExpenseHandler::class)->handle(new RejectExpense(['expense_id' => $x['submitted'], 'reason' => 'No'], $actor))],
        'CancelExpense' => [FinancePermissions::EXPENSES_CANCEL, fn (?string $actor, array $x) => app(CancelExpenseHandler::class)->handle(new CancelExpense(['expense_id' => $x['submitted'], 'reason' => 'No'], $actor))],
        'PayExpense' => [FinancePermissions::EXPENSES_PAY, fn (?string $actor, array $x) => app(PayExpenseHandler::class)->handle(new PayExpense([
            'expense_payment_id' => strtoupper((string) Str::ulid()), 'expense_id' => $x['approved'], 'financial_account_id' => $x['bank'], 'payment_date' => '2026-03-16',
        ], $actor))],
        'ReverseExpensePayment' => [FinancePermissions::EXPENSES_REVERSE, fn (?string $actor, array $x) => app(ReverseExpensePaymentHandler::class)->handle(new ReverseExpensePayment([
            'expense_payment_id' => $x['paid']['payment'], 'reversal_date' => '2026-03-20', 'reason' => 'Paid twice',
        ], $actor))],
        'GetExpenseCategory' => [FinancePermissions::EXPENSES_VIEW, fn (?string $actor, array $x) => app(GetExpenseCategoryHandler::class)->handle(new GetExpenseCategory($x['category'], $actor))],
        'ListExpenseCategories' => [FinancePermissions::EXPENSES_VIEW, fn (?string $actor, array $x) => app(ListExpenseCategoriesHandler::class)->handle(new ListExpenseCategories([], null, null, null, $actor))],
        'GetExpense' => [FinancePermissions::EXPENSES_VIEW, fn (?string $actor, array $x) => app(GetExpenseHandler::class)->handle(new GetExpense($x['paid']['expense'], $actor))],
        'ListExpenses' => [FinancePermissions::EXPENSES_VIEW, fn (?string $actor, array $x) => app(ListExpensesHandler::class)->handle(new ListExpenses([], null, null, null, $actor))],
    ];
}

/**
 * @param  callable(?string, array<string, mixed>): mixed  $slice
 * @param  array<string, mixed>  $world
 * @return array{0: FinanceRefused|AccountRefused|PostingRefused|null, 1: list<string>, 2: int}
 */
function emxRunRecorded(callable $slice, ?string $actor, array $world): array
{
    $sql = [];
    $began = 0;

    $connection = FinanceSeed::connection();
    $connection->listen(static function ($query) use (&$sql): void {
        $sql[] = $query->sql;
    });
    $connection->getEventDispatcher()?->listen(TransactionBeginning::class, static function () use (&$began): void {
        $began++;
    });

    $thrown = null;

    try {
        $slice($actor, $world);
    } catch (FinanceRefused|AccountRefused|PostingRefused $caught) {
        $thrown = $caught;
    }

    return [$thrown, $sql, $began];
}

function emxTouchesLedgerOrExpenseTables(string $sql): bool
{
    return preg_match('/\b(expense_categories|expenses|expense_payments|financial_accounts|bank_transactions|journal_entries|journal_lines|accounts|fiscal_years|fiscal_periods|number_sequences|branches)\b/i', $sql) === 1;
}

/**
 * The callers that lack the key.
 *
 * @return array<string, ?string>
 */
function emxCallers(string $key): array
{
    $ghost = FinanceSeed::actor('ghost', $key);
    FinanceSeed::connection()->table('employees')->where('id', $ghost)->update(['deleted_at' => FinanceSeed::NOW]);

    return [
        'no key' => FinanceSeed::nobody(),
        'every other key' => FinanceSeed::actor('others', ...array_values(array_diff(FinancePermissions::KEYS, [$key]))),
        'null actor' => null,
        'a non-id actor' => 'not-an-id',
        'deleted holder' => $ghost,
    ];
}

it('refuses a caller without the key before any expense, cash, ledger or period statement runs or a transaction begins, for every slice (AC-59 to AC-61, AC-63)', function (string $name, string $callerKind) {
    [$key, $slice] = emxSlices()[$name];

    $world = emxWorld();
    $actor = emxCallers($key)[$callerKind];
    $before = expState();
    $rows = expRows();

    [$thrown, $sql, $began] = emxRunRecorded($slice, $actor, $world);

    if (! $thrown instanceof FinanceRefused) {
        Assert::fail('A FinanceRefused was expected.');
    }

    expect($thrown->reason)->toBe(FinanceRefusal::NotPermitted)
        ->and($thrown->context)->toBe(['permission' => $key])
        ->and(array_values(array_filter($sql, emxTouchesLedgerOrExpenseTables(...))))->toBe([])
        ->and($began)->toBe(0)
        ->and(expState())->toBe($before)
        ->and(expRows())->toBe($rows);
})->with(function () {
    foreach (array_keys(emxSlices()) as $name) {
        foreach (['no key', 'every other key', 'null actor', 'a non-id actor', 'deleted holder'] as $kind) {
            yield "{$name} / {$kind}" => [$name, $kind];
        }
    }
});

it('refuses a malformed body from a caller without the key as not_permitted, never as a validation failure (AC-60, lesson 5)', function () {
    $world = emxWorld();
    $nobody = FinanceSeed::nobody();

    foreach ([
        new PayExpense(['expense_payment_id' => 'x', 'amount' => 1.5, 'method' => 'cash'], $nobody),
        new ReverseExpensePayment(['expense_payment_id' => 'x', 'reversal_date' => 'x', 'reason' => str_repeat('r', 600), 'x' => 1], $nobody),
        new RecordExpense(['amount' => 'x', 'attachments' => []], $nobody),
        new ApproveExpense(['expense_id' => 'x', 'threshold' => 1], $nobody),
        new CancelExpense(['reason' => ''], $nobody),
        new CreateExpenseCategory(['code' => '', 'parent_id' => 'x'], $nobody),
    ] as $command) {
        $handler = match ($command::class) {
            PayExpense::class => PayExpenseHandler::class,
            ReverseExpensePayment::class => ReverseExpensePaymentHandler::class,
            RecordExpense::class => RecordExpenseHandler::class,
            ApproveExpense::class => ApproveExpenseHandler::class,
            CancelExpense::class => CancelExpenseHandler::class,
            default => CreateExpenseCategoryHandler::class,
        };

        $reason = null;

        try {
            app($handler)->handle($command);
        } catch (FinanceRefused $refused) {
            $reason = $refused->reason;
        }

        expect($reason)->toBe(FinanceRefusal::NotPermitted, $command::class);
    }

    expect($world)->not->toBeEmpty();
});

it('lets the holder of exactly the needed key past authorization, for every slice (the control)', function (string $name) {
    [$key, $slice] = emxSlices()[$name];

    $world = emxWorld();
    $actor = FinanceSeed::actor('holder', $key);

    [$thrown, $sql, $began] = emxRunRecorded($slice, $actor, $world);

    $reason = $thrown instanceof FinanceRefused ? $thrown->reason : null;

    expect($reason)->not->toBe(FinanceRefusal::NotPermitted)
        ->and(array_values(array_filter($sql, emxTouchesLedgerOrExpenseTables(...))) !== [] || $began > 0)->toBeTrue();
})->with(array_keys(emxSlices()));

it('keeps the keys apart: no Finance key opens a slice that needs another one (AC-59, AC-60)', function () {
    $world = emxWorld();
    $actors = [];

    foreach (FinancePermissions::KEYS as $key) {
        $actors[$key] = FinanceSeed::actor('x-'.md5($key), $key);
    }

    foreach (emxSlices() as $name => [$needed, $slice]) {
        foreach (FinancePermissions::KEYS as $other) {
            if ($other === $needed) {
                continue;
            }

            [$thrown] = emxRunRecorded($slice, $actors[$other], $world);

            expect($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::NotPermitted, "{$other} must not open {$name}");
        }
    }
});

it('does not grant a journal, period or cash key to the expense keys, nor the reverse (AC-60)', function () {
    $world = emxWorld();
    $entry = (string) $world['paid']['entry'];

    $expenseKeys = array_values(array_filter(FinancePermissions::KEYS, static fn (string $key): bool => str_starts_with($key, 'finance.expenses.')));
    $others = array_values(array_filter(FinancePermissions::KEYS, static fn (string $key): bool => ! str_starts_with($key, 'finance.expenses.')));
    $expense = FinanceSeed::actor('expense-all', ...$expenseKeys);
    $rest = FinanceSeed::actor('rest-all', ...$others);

    $notPermitted = static function (callable $call): ?FinanceRefusal {
        try {
            $call();
        } catch (FinanceRefused $refused) {
            return $refused->reason;
        }

        return null;
    };

    expect($expenseKeys)->toHaveCount(7)
        ->and($notPermitted(fn () => app(PostManualJournalEntryHandler::class)->handle(new PostManualJournalEntry([], $expense))))->toBe(FinanceRefusal::NotPermitted)
        ->and($notPermitted(fn () => app(ReverseJournalEntryHandler::class)->handle(new ReverseJournalEntry($entry, '2026-03-20', 'x', $expense))))->toBe(FinanceRefusal::NotPermitted)
        ->and($notPermitted(fn () => app(PostBankTransactionHandler::class)->handle(new PostBankTransaction([], $expense))))->toBe(FinanceRefusal::NotPermitted)
        ->and($notPermitted(fn () => app(ReverseBankTransactionHandler::class)->handle(new ReverseBankTransaction([], $expense))))->toBe(FinanceRefusal::NotPermitted);

    // And every other Finance key together opens no expense slice.
    foreach (emxSlices() as $name => [, $slice]) {
        [$thrown] = emxRunRecorded($slice, $rest, $world);

        expect($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::NotPermitted, "the other Finance keys must not open {$name}");
    }
});

it('says each expense key allows exactly itself: the holder of one key is allowed that key and no other (AC-59)', function () {
    emxWorld();
    $authorize = app(Authorize::class);

    foreach (FinancePermissions::KEYS as $key) {
        $actor = FinanceSeed::actor('only-'.md5($key), $key);

        foreach (FinancePermissions::KEYS as $other) {
            if (! str_starts_with($key, 'finance.expenses.') && ! str_starts_with($other, 'finance.expenses.')) {
                continue;
            }

            expect($authorize->allows($actor, $other))->toBe($other === $key, "{$key} alone, asked for {$other}");
        }
    }
});

it('keeps two tenants apart: a category created, an expense recorded, approved, paid and reversed in one leaves the other untouched (AC-71)', function () {
    $a = emxWorld();
    $stateA = expState();
    $rowsA = expRows();
    $balanceA = app(FinancialAccounts::class)->balance($a['bank']);

    AccessTenantFixture::switchTo('tenant-b');
    FinanceSeed::clearSeed();

    $b = expWorld();
    CashSeed::entry($b['periods'][1], '2026-01-10', [[$b['bank'], '40.0000', '0.0000'], [$b['equity'], '0.0000', '40.0000']]);
    $bank = CashSeed::financialAccount($b['bank'], ['code' => 'BANK', 'type' => 'bank']);

    expect(expState())->toBe(['categories' => 0, 'expenses' => 0, 'payments' => 0, 'accounts' => 1, 'legs' => 0, 'entries' => 1, 'lines' => 2, 'audit' => 0, 'next' => 1]);

    $category = app(CreateExpenseCategoryHandler::class)->handle(new CreateExpenseCategory(['code' => 'RENT', 'name' => 'Rent', 'account_id' => $b['operating']], $b['manager']));
    $expenseId = strtoupper((string) Str::ulid());
    $recorded = app(RecordExpenseHandler::class)->handle(new RecordExpense([
        'expense_id' => $expenseId, 'category_id' => $category->categoryId, 'branch_id' => $b['branch'], 'expense_date' => '2026-03-10', 'amount' => '15', 'description' => 'B bill',
    ], $b['recorder']));
    $approved = app(ApproveExpenseHandler::class)->handle(new ApproveExpense(['expense_id' => $expenseId], $b['approver']));
    $paymentId = strtoupper((string) Str::ulid());
    $paid = app(PayExpenseHandler::class)->handle(new PayExpense([
        'expense_payment_id' => $paymentId, 'expense_id' => $expenseId, 'financial_account_id' => $bank, 'payment_date' => '2026-03-15',
    ], $b['payer']));

    expect([$recorded->status, $approved->status, $paid->status])->toBe(['submitted', 'approved', 'paid'])
        ->and($paid->journalEntryNumber)->toBe('JE-000001')
        ->and(app(FinancialAccounts::class)->balance($bank))->toBe('25.0000');

    // Tenant A's expense is unknown here, and this tenant's is read by its own caller.
    $unknown = null;

    try {
        app(GetExpenseHandler::class)->handle(new GetExpense($a['paid']['expense'], $b['viewer']));
    } catch (FinanceRefused $refused) {
        $unknown = $refused->reason;
    }

    expect($unknown)->toBe(FinanceRefusal::ExpenseNotFound)
        ->and(app(GetExpenseHandler::class)->handle(new GetExpense($expenseId, $b['viewer']))->amount)->toBe('15.0000');

    $reversed = app(ReverseExpensePaymentHandler::class)->handle(new ReverseExpensePayment(['expense_payment_id' => $paymentId, 'reversal_date' => '2026-03-20', 'reason' => 'Mistake'], $b['reverser']));

    expect($reversed->status)->toBe('reversed')
        ->and(app(FinancialAccounts::class)->balance($bank))->toBe('40.0000')
        ->and(expState())->toMatchArray(['categories' => 1, 'expenses' => 1, 'payments' => 1, 'legs' => 1, 'entries' => 3, 'next' => 3]);

    AccessTenantFixture::switchTo('tenant-a');

    expect(expState())->toBe($stateA)
        ->and(expRows())->toBe($rowsA)
        ->and(app(FinancialAccounts::class)->balance($a['bank']))->toBe($balanceA);

    foreach (['expense_categories', 'expenses', 'expense_payments'] as $table) {
        $columns = FinanceSeed::connection()->getSchemaBuilder()->getColumnListing($table);

        expect(array_filter($columns, static fn (string $column): bool => str_contains($column, 'tenant')))->toBe([], $table);
    }
});
