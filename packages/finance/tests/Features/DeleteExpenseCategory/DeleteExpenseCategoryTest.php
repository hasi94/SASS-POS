<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Features\DeleteExpenseCategory;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Expenses\ExpenseCategoryRows;
use Flexipos\Finance\Expenses\ExpenseCategoryWriter;
use Flexipos\Finance\Expenses\ExpenseStatus;
use Flexipos\Finance\Features\CreateExpenseCategory\CreateExpenseCategory;
use Flexipos\Finance\Features\CreateExpenseCategory\CreateExpenseCategoryHandler;
use Flexipos\Finance\Features\DeleteExpenseCategory\DeleteExpenseCategory;
use Flexipos\Finance\Features\DeleteExpenseCategory\DeleteExpenseCategoryHandler;
use Flexipos\Finance\Support\TenantConnection;
use Flexipos\Finance\Tests\Support\ExpenseSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use RuntimeException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-046 plan step D3 - DeleteExpenseCategory (AC-8, AC-61, AC-62, AC-63)
|--------------------------------------------------------------------------
|
| A category that no expense names is soft-deleted; one that any expense names,
| of any status, is refused with the count. The delete is soft: the code stays
| reserved and the row stays, out of the default list.
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/expense-fixture.php';

beforeEach(function () {
    AccessTenantFixture::boot();
    financeEnterTenant();
    app()->instance(RunnerClock::class, RunnerClock::fixedAt('2026-11-10 12:00:00.000'));
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

function delcDelete(?string $actor, mixed $id): void
{
    app(DeleteExpenseCategoryHandler::class)->handle(new DeleteExpenseCategory($id, $actor));
}

/**
 * @return array{w: array<string, mixed>, id: string}
 */
function delcWorld(): array
{
    $w = expWorld();

    return ['w' => $w, 'id' => ExpenseSeed::category($w['operating'], ['code' => 'RENT', 'name' => 'Rent'])];
}

it('soft-deletes an unused category: deleted_at and updated_at set, the code kept, one audit row (AC-8, AC-62)', function () {
    ['w' => $w, 'id' => $id] = delcWorld();
    $before = ExpenseSeed::row('expense_categories', $id);
    $counts = expState();

    delcDelete($w['manager'], $id);
    $after = ExpenseSeed::row('expense_categories', $id);

    expect($after['deleted_at'])->toBe('2026-11-10 12:00:00.000')
        ->and($after['updated_at'])->toBe('2026-11-10 12:00:00.000')
        ->and(array_keys(array_diff_assoc($after, $before)))->toBe(['updated_at', 'deleted_at'])
        ->and($after['code'])->toBe('RENT')
        ->and(expState()['categories'])->toBe($counts['categories'])
        ->and(expState()['audit'])->toBe($counts['audit'] + 1);

    $audit = FinanceSeed::onlyAuditRow();

    expect($audit['action'])->toBe('expense_category_deleted')
        ->and($audit['subject_type'])->toBe('expense_category')
        ->and($audit['subject_id'])->toBe($id)
        ->and($audit['actor_id'])->toBe($w['manager'])
        ->and($audit['before'])->toBeNull()
        ->and($audit['after'])->toBe(['code' => 'RENT']);
});

it('takes the category out of the default list and keeps its code reserved (AC-8, AC-2)', function () {
    ['w' => $w, 'id' => $id] = delcWorld();
    $other = ExpenseSeed::category($w['operating'], ['code' => 'FUEL']);

    delcDelete($w['manager'], $id);

    $page = app(ExpenseCategoryRows::class)->pageUnlocked([], 50, null, null);

    expect(array_map(static fn (object $row): string => (string) $row->id, $page))->toBe([$other]);

    $refused = expRefusal(FinanceRefusal::CodeInUse, fn () => app(CreateExpenseCategoryHandler::class)->handle(new CreateExpenseCategory(
        ['code' => 'rent', 'name' => 'Again', 'account_id' => $w['operating']],
        $w['manager'],
    )));

    expect($refused->context['holder_id'] ?? null)->toBe($id);
});

it('refuses a second delete expense_category_not_live, an unknown id not found, with nothing written (AC-8)', function () {
    ['w' => $w, 'id' => $id] = delcWorld();
    delcDelete($w['manager'], $id);

    $before = expState();
    $rows = expRows();

    $second = expRefusal(FinanceRefusal::ExpenseCategoryNotLive, fn () => delcDelete($w['manager'], $id));
    $unknown = expRefusal(FinanceRefusal::ExpenseCategoryNotFound, fn () => delcDelete($w['manager'], '01HZ0000000000000000000ZZ9'));

    expect($second->field)->toBe('category_id')
        ->and($unknown->field)->toBe('category_id')
        ->and(expState())->toBe($before)
        ->and(expRows())->toBe($rows);
});

it('refuses a category any expense names, of each status, with the count and the field category_id (AC-8)', function () {
    ['w' => $w, 'id' => $id] = delcWorld();

    foreach (ExpenseStatus::cases() as $position => $status) {
        ExpenseSeed::expense($id, $w['branch'], $w['recorder'], ['status' => $status->value]);

        $before = expState();
        $rows = expRows();

        $refused = expRefusal(FinanceRefusal::CategoryHasExpenses, fn () => delcDelete($w['manager'], $id), $status->value);

        expect($refused->field)->toBe('category_id', $status->value)
            ->and($refused->context['count'] ?? null)->toBe($position + 1, $status->value)
            ->and(expState())->toBe($before)
            ->and(expRows())->toBe($rows)
            ->and(ExpenseSeed::row('expense_categories', $id)['deleted_at'])->toBeNull();
    }
});

it('judges the id before anything else: a malformed one is validation naming category_id (AC-8, D-33)', function () {
    $w = expWorld();

    foreach ([null, 'x', 7] as $id) {
        expect(expRefusal(FinanceRefusal::Validation, fn () => delcDelete($w['manager'], $id))->field)->toBe('category_id');
    }
});

it('refuses a caller without the key not_permitted before the id is read, with no statement on a Finance table (AC-61)', function () {
    ['w' => $w, 'id' => $id] = delcWorld();

    foreach ([$w['recorder'], $w['viewer'], FinanceSeed::nobody('exp-nobody')] as $caller) {
        [$statements, $thrown] = cashStatements(fn () => delcDelete($caller, 'x'));

        expect($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::NotPermitted);

        foreach (['expense_categories', 'expenses', 'accounts', 'audit_logs'] as $table) {
            expect(cashStatementsOn($statements, $table))->toBe([], $table);
        }
    }

    expect(ExpenseSeed::row('expense_categories', $id)['deleted_at'])->toBeNull();
});

it('counts the expenses after the category lock, as the first plain read of the transaction (plan Ruling 11)', function () {
    ['w' => $w, 'id' => $id] = delcWorld();

    [$before, $after, $thrown] = cashStatementsAroundTransaction(fn () => delcDelete($w['manager'], $id));

    expect($thrown)->toBeNull()
        ->and(cashStatementsOn($before, 'expenses'))->toBe([])
        ->and(cashStatementsOn($before, 'expense_categories'))->toBe([]);

    $categoryAt = null;
    $countAt = null;

    foreach ($after as $index => $sql) {
        if ($categoryAt === null && preg_match('/from "expense_categories"/', $sql) === 1) {
            $categoryAt = $index;
        }

        if ($countAt === null && preg_match('/from "expenses"/', $sql) === 1) {
            $countAt = $index;
        }
    }

    expect($categoryAt)->toBe(0)->and($countAt)->toBe(1);
});

it('rolls the delete back when the audit write fails (AC-63)', function () {
    ['w' => $w, 'id' => $id] = delcWorld();

    app()->instance(AuditTrail::class, new class implements AuditTrail
    {
        public function record(string $module, ?string $actorId, string $action, string $subjectType, string $subjectId, ?array $before, ?array $after, ?string $branchId = null): void
        {
            throw new RuntimeException('The audit write failed.');
        }
    });

    expect(fn () => delcDelete($w['manager'], $id))->toThrow(RuntimeException::class)
        ->and(ExpenseSeed::row('expense_categories', $id)['deleted_at'])->toBeNull();
});

it('raises when the compare-and-set loses the row it locked, and writes no audit row (AC-29 shape)', function () {
    ['w' => $w, 'id' => $id] = delcWorld();

    app()->singleton(ExpenseCategoryWriter::class, fn () => new class(app(TenantConnection::class)) extends ExpenseCategoryWriter
    {
        public function softDelete(string $id, string $now): int
        {
            return 0;
        }
    });

    expect(fn () => delcDelete($w['manager'], $id))->toThrow(RuntimeException::class)
        ->and(expState()['audit'])->toBe(0);
});
