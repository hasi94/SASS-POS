<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Features\GetExpense;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Expenses\ExpenseStatus;
use Flexipos\Finance\Expenses\ExpenseView;
use Flexipos\Finance\Features\GetExpense\GetExpense;
use Flexipos\Finance\Features\GetExpense\GetExpenseHandler;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\ExpenseSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-046 plan step E4 - GetExpense (AC-47, AC-54, AC-56, AC-57, AC-61)
|--------------------------------------------------------------------------
|
| Every view field is shown for each status an expense can be in before a
| payment exists; paid and reversed expenses are read in `PayExpenseTest` and
| `ReverseExpensePaymentTest`, and `ExpenseReadsTest` already reads them from raw
| rows.
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/expense-fixture.php';

beforeEach(function () {
    AccessTenantFixture::boot();
    financeEnterTenant();
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

function gexGet(?string $actor, mixed $id): ExpenseView
{
    return app(GetExpenseHandler::class)->handle(new GetExpense($id, $actor));
}

/**
 * @return array{w: array<string, mixed>, category: string}
 */
function gexWorld(): array
{
    $w = expWorld();

    return ['w' => $w, 'category' => ExpenseSeed::category($w['operating'], ['code' => 'RENT'])];
}

it('returns every field of each status an unpaid expense can be in, every fact not yet true null (AC-54, AC-57)', function () {
    ['w' => $w, 'category' => $category] = gexWorld();
    $base = [
        'expense_date' => '2026-03-10', 'amount' => '25.5000', 'reference' => 'INV-1', 'description' => 'Office rent',
        'created_at' => '2026-03-10 09:00:00.000',
    ];

    $cases = [
        'submitted' => [[], []],
        'approved' => [
            ['approved_by' => $w['approver'], 'approved_at' => '2026-03-11 09:00:00.000'],
            ['approved_by' => $w['approver'], 'approved_at' => '2026-03-11 09:00:00.000'],
        ],
        'rejected' => [
            ['rejected_by' => $w['approver'], 'rejected_at' => '2026-03-11 09:00:00.000', 'rejected_reason' => 'Not needed'],
            ['rejected_by' => $w['approver'], 'rejected_at' => '2026-03-11 09:00:00.000', 'rejected_reason' => 'Not needed'],
        ],
        'cancelled' => [
            ['cancelled_by' => $w['canceller'], 'cancelled_at' => '2026-03-12 09:00:00.000', 'cancel_reason' => 'Withdrawn'],
            ['cancelled_by' => $w['canceller'], 'cancelled_at' => '2026-03-12 09:00:00.000', 'cancel_reason' => 'Withdrawn'],
        ],
    ];

    foreach ($cases as $status => [$columns, $expected]) {
        $id = ExpenseSeed::expense($category, $w['branch'], $w['recorder'], [...$base, ...$columns, 'status' => $status]);

        expect(gexGet($w['viewer'], $id)->toArray())->toBe([
            'expense_id' => $id,
            'category_id' => $category,
            'category_code' => 'RENT',
            'branch_id' => $w['branch'],
            'expense_date' => '2026-03-10',
            'amount' => '25.5000',
            'reference' => 'INV-1',
            'description' => 'Office rent',
            'status' => $status,
            'recorded_by' => $w['recorder'],
            'recorded_at' => '2026-03-10 09:00:00.000',
            'approved_by' => $expected['approved_by'] ?? null,
            'approved_at' => $expected['approved_at'] ?? null,
            'rejected_by' => $expected['rejected_by'] ?? null,
            'rejected_at' => $expected['rejected_at'] ?? null,
            'rejected_reason' => $expected['rejected_reason'] ?? null,
            'cancelled_by' => $expected['cancelled_by'] ?? null,
            'cancelled_at' => $expected['cancelled_at'] ?? null,
            'cancel_reason' => $expected['cancel_reason'] ?? null,
            'paid_at' => null,
            'expense_payment_id' => null,
            'financial_account_id' => null,
            'payment_date' => null,
            'payment_reference' => null,
            'payment_status' => null,
            'bank_transaction_id' => null,
            'journal_entry_id' => null,
            'journal_entry_number' => null,
            'paid_by' => null,
            'reversal_date' => null,
            'reversal_reason' => null,
            'reversal_entry_id' => null,
            'reversal_entry_number' => null,
            'reversed_at' => null,
            'reversed_by' => null,
            'replayed' => false,
        ], $status);
    }
});

it('reads a lower-case id, and a paid expense with its payment, movement and entry (AC-47)', function () {
    ['w' => $w, 'category' => $category] = gexWorld();
    $fa = CashSeed::financialAccount($w['cash'], ['code' => 'TILL']);
    $id = ExpenseSeed::expense($category, $w['branch'], $w['recorder'], ['status' => 'paid', 'posted_at' => '2026-03-15 10:00:00.000']);
    $payment = strtoupper((string) Str::ulid());
    $moved = ExpenseSeed::paymentMovement($w['periods'][3], $payment, $fa, $w['operating']);
    ExpenseSeed::payment($id, $fa, ['id' => $payment, 'bank_transaction_id' => $moved['id'], 'journal_entry_id' => $moved['entry'], 'created_by' => $w['payer']]);

    $view = gexGet($w['viewer'], strtolower($id));

    expect($view->expenseId)->toBe($id)
        ->and($view->status)->toBe('paid')
        ->and($view->expensePaymentId)->toBe($payment)
        ->and($view->financialAccountId)->toBe($fa)
        ->and($view->bankTransactionId)->toBe($moved['id'])
        ->and($view->journalEntryId)->toBe($moved['entry'])
        ->and($view->paidBy)->toBe($w['payer'])
        ->and($view->paidAt)->toBe('2026-03-15 10:00:00.000');
});

it('raises, never answers, for a paid expense whose payment has lost its movement (AC-42)', function () {
    ['w' => $w, 'category' => $category] = gexWorld();
    $fa = CashSeed::financialAccount($w['cash'], ['code' => 'TILL']);
    $id = ExpenseSeed::expense($category, $w['branch'], $w['recorder'], ['status' => 'paid']);
    ExpenseSeed::payment($id, $fa);

    expect(fn () => gexGet($w['viewer'], $id))->toThrow(RuntimeException::class);
});

it('refuses an unknown id expense_not_found and a malformed one invalid_expense_id, not the other (AC-12, AC-54)', function () {
    $w = expWorld();

    expect(expRefusal(FinanceRefusal::ExpenseNotFound, fn () => gexGet($w['viewer'], '01HZ0000000000000000000ZZ9'))->field)->toBe('expense_id');

    foreach ([null, 'x', 7, "01HZ0000000000000000000ZZ9\n"] as $bad) {
        expect(expRefusal(FinanceRefusal::InvalidExpenseId, fn () => gexGet($w['viewer'], $bad))->field)->toBe('expense_id');
    }
});

it('refuses a caller without finance.expenses.view not_permitted before the id is read, whatever other key it holds (AC-54, AC-60, AC-61)', function () {
    ['w' => $w] = gexWorld();

    foreach ([$w['recorder'], $w['approver'], $w['canceller'], $w['payer'], $w['reverser'], $w['manager'], FinanceSeed::nobody('exp-nobody')] as $caller) {
        [$statements, $thrown] = cashStatements(fn () => gexGet($caller, 'x'));

        expect($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::NotPermitted);

        foreach (['expense_categories', 'expenses', 'expense_payments', 'accounts'] as $table) {
            expect(cashStatementsOn($statements, $table))->toBe([], $table);
        }
    }
});

it('reads the expense once: one select on the expenses table for an expense that exists, and the not-found refusal reads it once too (AC-54)', function () {
    ['w' => $w, 'category' => $category] = gexWorld();
    $id = ExpenseSeed::expense($category, $w['branch'], $w['recorder'], ['status' => ExpenseStatus::Submitted->value]);

    [$statements, $thrown] = cashStatements(fn () => gexGet($w['viewer'], $id));
    $reads = cashStatementsOn($statements, 'expenses');

    expect($thrown)->toBeNull()
        ->and($reads)->toHaveCount(1)
        ->and(stripos($reads[0], 'select'))->toBe(0);

    [$statements, $thrown] = cashStatements(fn () => gexGet($w['viewer'], '01HZ0000000000000000000ZZ9'));

    expect($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::ExpenseNotFound)
        ->and(cashStatementsOn($statements, 'expenses'))->toHaveCount(1);
});

it('takes no lock, opens no transaction and writes no audit row (AC-56)', function () {
    ['w' => $w, 'category' => $category] = gexWorld();
    $id = ExpenseSeed::expense($category, $w['branch'], $w['recorder'], ['status' => ExpenseStatus::Submitted->value]);
    $counts = expState();

    [$before, $after, $thrown] = cashStatementsAroundTransaction(fn () => gexGet($w['viewer'], $id));

    expect($thrown)->toBeNull()
        ->and($after)->toBe([])
        ->and(expState())->toBe($counts);

    foreach ($before as $sql) {
        expect(stripos($sql, 'for update'))->toBeFalse()
            ->and(stripos($sql, 'insert '))->toBeFalse()
            ->and(stripos($sql, 'update '))->toBeFalse();
    }
});
