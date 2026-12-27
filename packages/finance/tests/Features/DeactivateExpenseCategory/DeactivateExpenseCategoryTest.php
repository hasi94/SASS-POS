<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Features\DeactivateExpenseCategory;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Expenses\ExpenseCategoryView;
use Flexipos\Finance\Expenses\ExpenseCategoryWriter;
use Flexipos\Finance\Features\DeactivateExpenseCategory\DeactivateExpenseCategory;
use Flexipos\Finance\Features\DeactivateExpenseCategory\DeactivateExpenseCategoryHandler;
use Flexipos\Finance\Support\TenantConnection;
use Flexipos\Finance\Tests\Support\ExpenseSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use RuntimeException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-046 plan step D3 - DeactivateExpenseCategory (AC-7, AC-61, AC-62, AC-63)
|--------------------------------------------------------------------------
|
| An inactive category refuses new expenses (proved in E1) and blocks nothing
| else: the expenses that already name it are not touched by a deactivation, and
| keep every transition (proved in E2, E3, G1 and H1).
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

function dxcDeactivate(?string $actor, mixed $id): ExpenseCategoryView
{
    return app(DeactivateExpenseCategoryHandler::class)->handle(new DeactivateExpenseCategory($id, $actor));
}

/**
 * @return array{w: array<string, mixed>, id: string}
 */
function dxcWorld(): array
{
    $w = expWorld();

    return ['w' => $w, 'id' => ExpenseSeed::category($w['operating'], ['code' => 'RENT', 'name' => 'Rent'])];
}

it('switches a category off, changing only the flag and updated_at, with one audit row (AC-7, AC-62)', function () {
    ['w' => $w, 'id' => $id] = dxcWorld();
    $before = ExpenseSeed::row('expense_categories', $id);
    $counts = expState();

    $view = dxcDeactivate($w['manager'], $id);
    $after = ExpenseSeed::row('expense_categories', $id);
    ksort($before);
    ksort($after);

    expect($view->isActive)->toBeFalse()
        ->and($view->categoryId)->toBe($id)
        ->and((int) $after['is_active'])->toBe(0)
        ->and(array_keys(array_diff_assoc($after, $before)))->toBe(['is_active', 'updated_at'])
        ->and($after['updated_at'])->toBe('2026-11-10 12:00:00.000')
        ->and(expState()['audit'])->toBe($counts['audit'] + 1);

    $audit = FinanceSeed::onlyAuditRow();

    expect($audit['action'])->toBe('expense_category_deactivated')
        ->and($audit['subject_type'])->toBe('expense_category')
        ->and($audit['subject_id'])->toBe($id)
        ->and($audit['actor_id'])->toBe($w['manager'])
        ->and($audit['after'])->toBe(['code' => 'RENT', 'is_active' => false]);
});

it('leaves the expenses that name the category untouched (AC-7)', function () {
    ['w' => $w, 'id' => $id] = dxcWorld();
    $submitted = ExpenseSeed::expense($id, $w['branch'], $w['recorder']);
    $approved = ExpenseSeed::expense($id, $w['branch'], $w['recorder'], ['status' => 'approved']);
    $before = expRows()['expenses'];

    dxcDeactivate($w['manager'], $id);

    expect(expRows()['expenses'])->toBe($before)
        ->and(ExpenseSeed::row('expenses', $submitted)['status'])->toBe('submitted')
        ->and(ExpenseSeed::row('expenses', $approved)['status'])->toBe('approved');
});

it('refuses an inactive category already_inactive, an unknown one not found and a deleted one not live (AC-7)', function () {
    $w = expWorld();
    $off = ExpenseSeed::category($w['operating'], ['code' => 'OFF', 'is_active' => false]);
    $gone = ExpenseSeed::category($w['operating'], ['code' => 'OLD', 'deleted_at' => FinanceSeed::NOW]);

    $cases = [
        [$off, FinanceRefusal::AlreadyInactive],
        ['01HZ0000000000000000000ZZ9', FinanceRefusal::ExpenseCategoryNotFound],
        [$gone, FinanceRefusal::ExpenseCategoryNotLive],
    ];

    foreach ($cases as [$id, $reason]) {
        $before = expState();
        $rows = expRows();

        $refused = expRefusal($reason, fn () => dxcDeactivate($w['manager'], $id));

        expect($refused->field)->toBe('category_id')
            ->and(expState())->toBe($before)
            ->and(expRows())->toBe($rows);
    }
});

it('judges a malformed id as validation naming category_id, after the key (AC-7, D-33)', function () {
    $w = expWorld();

    foreach ([null, 'x', 7, "01HZ0000000000000000000ZZ9\n"] as $id) {
        $refused = expRefusal(FinanceRefusal::Validation, fn () => dxcDeactivate($w['manager'], $id));

        expect($refused->field)->toBe('category_id');
    }
});

it('refuses a caller without the key not_permitted before the id is read, with no statement on a Finance table (AC-61)', function () {
    ['w' => $w, 'id' => $id] = dxcWorld();

    foreach ([$w['recorder'], $w['viewer'], FinanceSeed::nobody('exp-nobody')] as $caller) {
        [$statements, $thrown] = cashStatements(fn () => dxcDeactivate($caller, 'x'));

        expect($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::NotPermitted);

        foreach (['expense_categories', 'expenses', 'accounts', 'audit_logs'] as $table) {
            expect(cashStatementsOn($statements, $table))->toBe([], $table);
        }
    }

    expect((int) ExpenseSeed::row('expense_categories', $id)['is_active'])->toBe(1);
});

it('rolls the flip back when the audit write fails (AC-63)', function () {
    ['w' => $w, 'id' => $id] = dxcWorld();

    app()->instance(AuditTrail::class, new class implements AuditTrail
    {
        public function record(string $module, ?string $actorId, string $action, string $subjectType, string $subjectId, ?array $before, ?array $after, ?string $branchId = null): void
        {
            throw new RuntimeException('The audit write failed.');
        }
    });

    expect(fn () => dxcDeactivate($w['manager'], $id))->toThrow(RuntimeException::class)
        ->and((int) ExpenseSeed::row('expense_categories', $id)['is_active'])->toBe(1);
});

it('raises when the compare-and-set loses the row it locked, and writes nothing (AC-29 shape)', function () {
    ['w' => $w, 'id' => $id] = dxcWorld();

    app()->singleton(ExpenseCategoryWriter::class, fn () => new class(app(TenantConnection::class)) extends ExpenseCategoryWriter
    {
        public function setActive(string $id, bool $active, string $now): int
        {
            return 0;
        }
    });

    expect(fn () => dxcDeactivate($w['manager'], $id))->toThrow(RuntimeException::class)
        ->and(expState()['audit'])->toBe(0);
});
