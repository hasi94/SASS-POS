<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Features\GetExpenseCategory;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Expenses\ExpenseCategoryView;
use Flexipos\Finance\Features\GetExpenseCategory\GetExpenseCategory;
use Flexipos\Finance\Features\GetExpenseCategory\GetExpenseCategoryHandler;
use Flexipos\Finance\Tests\Support\ExpenseSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-046 plan step D4 - GetExpenseCategory (AC-10, AC-56, AC-61)
|--------------------------------------------------------------------------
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

function gecGet(?string $actor, mixed $id): ExpenseCategoryView
{
    return app(GetExpenseCategoryHandler::class)->handle(new GetExpenseCategory($id, $actor));
}

it('returns every field of a category (AC-10)', function () {
    $w = expWorld();
    $id = ExpenseSeed::category($w['other'], [
        'code' => 'FUEL', 'name' => 'Fuel', 'is_active' => false, 'created_by' => $w['manager'],
        'created_at' => '2026-03-01 08:00:00.000', 'updated_at' => '2026-03-02 09:00:00.000',
    ]);

    expect(gecGet($w['viewer'], $id)->toArray())->toBe([
        'category_id' => $id,
        'code' => 'FUEL',
        'name' => 'Fuel',
        'account_id' => $w['other'],
        'is_active' => false,
        'created_by' => $w['manager'],
        'created_at' => '2026-03-01 08:00:00.000',
        'updated_at' => '2026-03-02 09:00:00.000',
        'deleted_at' => null,
    ]);
});

it('returns a soft-deleted category with its deletion mark, and reads a lower-case id (AC-10)', function () {
    $w = expWorld();
    $id = ExpenseSeed::category($w['operating'], ['code' => 'OLD', 'deleted_at' => '2026-04-01 10:00:00.000']);

    $view = gecGet($w['viewer'], strtolower($id));

    expect($view->categoryId)->toBe($id)->and($view->deletedAt)->toBe('2026-04-01 10:00:00.000');
});

it('refuses an unknown id expense_category_not_found and a malformed one validation naming category_id (AC-10)', function () {
    $w = expWorld();

    $unknown = expRefusal(FinanceRefusal::ExpenseCategoryNotFound, fn () => gecGet($w['viewer'], '01HZ0000000000000000000ZZ9'));

    expect($unknown->field)->toBe('category_id')->and($unknown->context['category_id'] ?? null)->toBe('01HZ0000000000000000000ZZ9');

    foreach ([null, 'x', 7, "01HZ0000000000000000000ZZ9\n"] as $id) {
        expect(expRefusal(FinanceRefusal::Validation, fn () => gecGet($w['viewer'], $id))->field)->toBe('category_id');
    }
});

it('refuses a caller without finance.expenses.view not_permitted, before the id is read, whatever other key it holds (AC-10, AC-60, AC-61)', function () {
    $w = expWorld();
    $id = ExpenseSeed::category($w['operating'], ['code' => 'RENT']);

    foreach ([$w['recorder'], $w['approver'], $w['canceller'], $w['payer'], $w['reverser'], $w['manager'], FinanceSeed::nobody('exp-nobody')] as $caller) {
        [$statements, $thrown] = cashStatements(fn () => gecGet($caller, 'x'));

        expect($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::NotPermitted);

        foreach (['expense_categories', 'expenses', 'accounts'] as $table) {
            expect(cashStatementsOn($statements, $table))->toBe([], $table);
        }
    }

    foreach ([null, 'not-a-ulid'] as $caller) {
        expect(expRefusal(FinanceRefusal::NotPermitted, fn () => gecGet($caller, $id))->reason)->toBe(FinanceRefusal::NotPermitted);
    }
});

it('takes no lock, opens no transaction and writes no audit row (AC-56)', function () {
    $w = expWorld();
    $id = ExpenseSeed::category($w['operating'], ['code' => 'RENT']);
    $counts = expState();

    [$before, $after, $thrown] = cashStatementsAroundTransaction(fn () => gecGet($w['viewer'], $id));

    expect($thrown)->toBeNull()
        ->and($after)->toBe([])
        ->and(cashStatementsOn($before, 'expense_categories'))->toHaveCount(1)
        ->and(expState())->toBe($counts);

    foreach ($before as $sql) {
        expect(stripos($sql, 'for update'))->toBeFalse()
            ->and(stripos($sql, 'insert '))->toBeFalse()
            ->and(stripos($sql, 'update '))->toBeFalse();
    }
});
