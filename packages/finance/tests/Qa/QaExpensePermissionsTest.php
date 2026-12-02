<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Exceptions\FinanceRefused;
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
use Flexipos\Finance\Features\PostBankTransaction\PostBankTransaction;
use Flexipos\Finance\Features\PostBankTransaction\PostBankTransactionHandler;
use Flexipos\Finance\Features\ReactivateExpenseCategory\ReactivateExpenseCategory;
use Flexipos\Finance\Features\ReactivateExpenseCategory\ReactivateExpenseCategoryHandler;
use Flexipos\Finance\Features\ReverseBankTransaction\ReverseBankTransaction;
use Flexipos\Finance\Features\ReverseBankTransaction\ReverseBankTransactionHandler;
use Flexipos\Finance\Features\ReverseJournalEntry\ReverseJournalEntry;
use Flexipos\Finance\Features\ReverseJournalEntry\ReverseJournalEntryHandler;
use Flexipos\Finance\Features\UpdateExpenseCategory\UpdateExpenseCategory;
use Flexipos\Finance\Features\UpdateExpenseCategory\UpdateExpenseCategoryHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| QA T-046 - the seven keys and what each allows (AC-59 to AC-61, AC-63),
| written from the spec
|--------------------------------------------------------------------------
|
| Every one of the fifteen operations is called by the holder of exactly one key at
| a time, with a body and ids that are malformed: an operation the key does not own
| answers `not_permitted` and nothing else, and an operation it owns gets past the
| key (it answers some other refusal). Then every other Finance key against every
| expense operation, and the expense keys against the closed cash and journal ones.
| Refusal before any read: the caller without the key leaves not one statement on any
| table of the task.
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/qa-expense-fixture.php';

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
 * The fifteen operations, each as a call by an actor with junk input, keyed by the one key that owns it.
 *
 * @return array<string, array{0: string, 1: callable(?string): mixed}>
 */
function qpmOperations(): array
{
    $junk = 'junk';

    return [
        'CreateExpenseCategory' => [FinancePermissions::EXPENSES_CATEGORIES, fn (?string $a) => qexCreateCategory($a, ['bogus' => 1])],
        'UpdateExpenseCategory' => [FinancePermissions::EXPENSES_CATEGORIES, fn (?string $a) => app(UpdateExpenseCategoryHandler::class)->handle(new UpdateExpenseCategory($junk, ['bogus' => 1], $a))],
        'DeactivateExpenseCategory' => [FinancePermissions::EXPENSES_CATEGORIES, fn (?string $a) => app(DeactivateExpenseCategoryHandler::class)->handle(new DeactivateExpenseCategory($junk, $a))],
        'ReactivateExpenseCategory' => [FinancePermissions::EXPENSES_CATEGORIES, fn (?string $a) => app(ReactivateExpenseCategoryHandler::class)->handle(new ReactivateExpenseCategory($junk, $a))],
        'DeleteExpenseCategory' => [FinancePermissions::EXPENSES_CATEGORIES, fn (?string $a) => app(DeleteExpenseCategoryHandler::class)->handle(new DeleteExpenseCategory($junk, $a))],
        'RecordExpense' => [FinancePermissions::EXPENSES_RECORD, fn (?string $a) => qexRecord($a, ['bogus' => 1])],
        'ApproveExpense' => [FinancePermissions::EXPENSES_APPROVE, fn (?string $a) => qexApprove($a, $junk)],
        'RejectExpense' => [FinancePermissions::EXPENSES_APPROVE, fn (?string $a) => qexReject($a, $junk, null)],
        'CancelExpense' => [FinancePermissions::EXPENSES_CANCEL, fn (?string $a) => qexCancel($a, $junk, null)],
        'PayExpense' => [FinancePermissions::EXPENSES_PAY, fn (?string $a) => qexPay($a, ['bogus' => 1])],
        'ReverseExpensePayment' => [FinancePermissions::EXPENSES_REVERSE, fn (?string $a) => qexReverse($a, ['bogus' => 1])],
        'GetExpense' => [FinancePermissions::EXPENSES_VIEW, fn (?string $a) => app(GetExpenseHandler::class)->handle(new GetExpense($junk, $a))],
        'ListExpenses' => [FinancePermissions::EXPENSES_VIEW, fn (?string $a) => app(ListExpensesHandler::class)->handle(new ListExpenses(['bogus' => 1], null, null, null, $a))],
        'GetExpenseCategory' => [FinancePermissions::EXPENSES_VIEW, fn (?string $a) => app(GetExpenseCategoryHandler::class)->handle(new GetExpenseCategory($junk, $a))],
        'ListExpenseCategories' => [FinancePermissions::EXPENSES_VIEW, fn (?string $a) => app(ListExpenseCategoriesHandler::class)->handle(new ListExpenseCategories(['bogus' => 1], null, null, null, $a))],
    ];
}

it('declares seven expense keys and the matrix covers fifteen operations, each owned by exactly one of them (AC-59)', function () {
    $expenseKeys = array_values(array_filter(FinancePermissions::KEYS, static fn (string $key): bool => str_starts_with($key, 'finance.expenses.')));

    expect($expenseKeys)->toBe(['finance.expenses.view', 'finance.expenses.categories', 'finance.expenses.record', 'finance.expenses.approve', 'finance.expenses.cancel', 'finance.expenses.pay', 'finance.expenses.reverse'])
        ->and(array_keys(qpmOperations()))->toHaveCount(15)
        ->and(array_unique(array_column(qpmOperations(), 0)))->toHaveCount(7)
        ->and(array_values(array_unique(array_column(qpmOperations(), 0))))->toEqualCanonicalizing($expenseKeys);

    $declared = array_filter(FinancePermissions::declarations(), static fn ($d): bool => str_starts_with($d->key, 'finance.expenses.'));

    foreach ($declared as $declaration) {
        expect($declaration->isBranchScoped)->toBeFalse($declaration->key)
            ->and($declaration->group)->toBe('expenses');
    }
});

it('lets the holder of one expense key do exactly the operations that key owns and nothing else, on malformed input (AC-59, AC-60, AC-61)', function (string $key) {
    $actor = strtoupper(FinanceSeed::actor('qpm-'.str_replace('.', '-', $key), $key));
    $before = qexSnapshot();

    foreach (qpmOperations() as $operation => [$owner, $call]) {
        [$outcome] = qexTry(fn () => $call($actor));

        if ($owner === $key) {
            expect($outcome)->not->toBe('not_permitted@-', $operation.' is owned by '.$key);
        } else {
            expect($outcome)->toBe('not_permitted@-', $operation.' is not owned by '.$key);
        }
    }

    expect(qexSnapshot())->toBe($before);
})->with([
    'finance.expenses.view', 'finance.expenses.categories', 'finance.expenses.record', 'finance.expenses.approve',
    'finance.expenses.cancel', 'finance.expenses.pay', 'finance.expenses.reverse',
]);

it('lets no other Finance key, alone, do any expense operation: not the cash, journal, period, account or fiscal keys (AC-59, AC-60)', function () {
    $others = array_values(array_filter(FinancePermissions::KEYS, static fn (string $key): bool => ! str_starts_with($key, 'finance.expenses.')));
    $before = qexSnapshot();

    expect(count($others))->toBeGreaterThan(10);

    foreach ($others as $key) {
        $actor = strtoupper(FinanceSeed::actor('qpm-other-'.str_replace(['.', '_'], '-', $key), $key));

        foreach (qpmOperations() as $operation => [, $call]) {
            expect(qexTry(fn () => $call($actor))[0])->toBe('not_permitted@-', $operation.' by the holder of '.$key);
        }
    }

    expect(qexSnapshot())->toBe($before);
});

it('lets the holder of every expense key do no cash movement, no transfer and no manual journal reversal (AC-60)', function () {
    $x = qexWorld();
    $all = strtoupper(FinanceSeed::actor('qpm-all-expense', ...array_filter(FinancePermissions::KEYS, static fn (string $key): bool => str_starts_with($key, 'finance.expenses.'))));
    $before = qexSnapshot();

    expect(qexTry(fn () => app(PostBankTransactionHandler::class)->handle(new PostBankTransaction(['bogus' => 1], $all)))[0])->toBe('not_permitted@-')
        ->and(qexTry(fn () => app(ReverseBankTransactionHandler::class)->handle(new ReverseBankTransaction(['bogus' => 1], $all)))[0])->toBe('not_permitted@-')
        ->and(qexTry(fn () => app(ReverseJournalEntryHandler::class)->handle(new ReverseJournalEntry('junk', '2026-03-20', 'x', $all)))[0])->toBe('not_permitted@-')
        ->and(qexSnapshot())->toBe($before);

    // The whole of the expense flow needs none of those keys: a holder of the seven can record, approve (another's), pay and reverse.
    $category = qexCategory($x, 'RENT');
    $recorded = qexRecord($x['recorder'], qexRecordBody($x, $category))->expenseId;
    qexApprove($all, $recorded);

    $payment = strtoupper((string) Str::ulid());
    expect(qexPay($all, qexPayBody($recorded, $x['faBank'], ['expense_payment_id' => $payment]))->status)->toBe('paid')
        ->and(qexReverse($all, ['expense_payment_id' => $payment, 'reversal_date' => '2026-03-20', 'reason' => 'x'])->status)->toBe('reversed');
});

it('refuses a null caller, a caller that is not a ULID, an unknown employee and a caller holding no key, on every operation, before any statement on a table of the task (AC-61, AC-63)', function () {
    qexWorld();
    $nobody = strtoupper(FinanceSeed::nobody('qpm-nobody'));

    foreach ([null, '', 'not-a-ulid', strtoupper((string) Str::ulid()), $nobody] as $actor) {
        foreach (qpmOperations() as $operation => [, $call]) {
            [$statements, $thrown] = cashStatements(fn () => $call($actor));

            expect($thrown)->toBeInstanceOf(FinanceRefused::class, $operation)
                ->and($thrown instanceof FinanceRefused ? $thrown->reason->value : null)->toBe('not_permitted', $operation);

            foreach (['expenses', 'expense_categories', 'expense_payments', 'bank_transactions', 'journal_entries', 'journal_lines', 'number_sequences', 'accounts', 'financial_accounts', 'fiscal_periods'] as $table) {
                expect(cashStatementsOn($statements, $table))->toBe([], $operation.' touched '.$table.' for '.json_encode($actor));
            }
        }
    }
});

it('refuses a caller whose employee row has been soft-deleted, though the keys are still granted (AC-61)', function () {
    $x = qexWorld();
    $category = qexCategory($x);
    $deleted = strtoupper(FinanceSeed::actor('qpm-deleted', ...FinancePermissions::KEYS));
    FinanceSeed::connection()->table('employees')->where('id', $deleted)->update(['deleted_at' => FinanceSeed::NOW]);
    $before = qexSnapshot();

    expect(qexTry(fn () => qexRecord($deleted, qexRecordBody($x, $category)))[0])->toBe('not_permitted@-')
        ->and(qexTry(fn () => qexCreateCategory($deleted, ['code' => 'X1', 'name' => 'n', 'account_id' => $x['operating']]))[0])->toBe('not_permitted@-')
        ->and(qexSnapshot())->toBe($before);
});
