<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Features\ReactivateExpenseCategory;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Finance\AccountRefusal;
use Flexipos\Contracts\Finance\AccountRefused;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Expenses\ExpenseCategoryRows;
use Flexipos\Finance\Expenses\ExpenseCategoryView;
use Flexipos\Finance\Features\ReactivateExpenseCategory\ReactivateExpenseCategory;
use Flexipos\Finance\Features\ReactivateExpenseCategory\ReactivateExpenseCategoryHandler;
use Flexipos\Finance\Support\TenantConnection;
use Flexipos\Finance\Tests\Support\ExpenseSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Database\Events\TransactionBeginning;
use RuntimeException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-046 plan step D3 - ReactivateExpenseCategory (AC-7, AC-61, AC-62, AC-63)
|--------------------------------------------------------------------------
|
| A reactivation judges the category's account again as a create does: the
| account may have been retyped or retired since the category was switched off.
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

function rxcReactivate(?string $actor, mixed $id): ExpenseCategoryView
{
    return app(ReactivateExpenseCategoryHandler::class)->handle(new ReactivateExpenseCategory($id, $actor));
}

/**
 * A world and one inactive category RENT on its operating account.
 *
 * @return array{w: array<string, mixed>, id: string}
 */
function rxcWorld(): array
{
    $w = expWorld();

    return ['w' => $w, 'id' => ExpenseSeed::category($w['operating'], ['code' => 'RENT', 'is_active' => false])];
}

it('switches an inactive category back on, changing only the flag and updated_at, with one audit row (AC-7, AC-62)', function () {
    ['w' => $w, 'id' => $id] = rxcWorld();
    $before = ExpenseSeed::row('expense_categories', $id);
    $counts = expState();

    $view = rxcReactivate($w['manager'], $id);
    $after = ExpenseSeed::row('expense_categories', $id);

    expect($view->isActive)->toBeTrue()
        ->and((int) $after['is_active'])->toBe(1)
        ->and(array_keys(array_diff_assoc($after, $before)))->toEqualCanonicalizing(['is_active', 'updated_at'])
        ->and(expState()['audit'])->toBe($counts['audit'] + 1);

    $audit = FinanceSeed::onlyAuditRow();

    expect($audit['action'])->toBe('expense_category_reactivated')
        ->and($audit['subject_id'])->toBe($id)
        ->and($audit['before'])->toBe(['is_active' => false])
        ->and($audit['after'])->toBe(['code' => 'RENT', 'is_active' => true]);
});

it('refuses an active category already_active, an unknown one not found and a deleted one not live (AC-7)', function () {
    $w = expWorld();
    $on = ExpenseSeed::category($w['operating'], ['code' => 'ON']);
    $gone = ExpenseSeed::category($w['operating'], ['code' => 'OLD', 'is_active' => false, 'deleted_at' => FinanceSeed::NOW]);

    foreach ([[$on, FinanceRefusal::AlreadyActive], ['01HZ0000000000000000000ZZ9', FinanceRefusal::ExpenseCategoryNotFound], [$gone, FinanceRefusal::ExpenseCategoryNotLive]] as [$id, $reason]) {
        $before = expState();
        $rows = expRows();

        $refused = expRefusal($reason, fn () => rxcReactivate($w['manager'], $id));

        expect($refused->field)->toBe('category_id')
            ->and(expState())->toBe($before)
            ->and(expRows())->toBe($rows);
    }
});

it('judges the account again: one that is now a cost-of-goods account is refused expense_account_mismatch naming account_id (AC-7)', function () {
    ['w' => $w, 'id' => $id] = rxcWorld();

    // The account was retyped by a raw fixture after the category was switched off.
    FinanceSeed::connection()->table('accounts')->where('id', $w['operating'])->update(['subtype' => 'cogs']);

    $before = expState();
    $rows = expRows();
    $refused = expRefusal(FinanceRefusal::ExpenseAccountMismatch, fn () => rxcReactivate($w['manager'], $id));

    expect($refused->field)->toBe('account_id')
        ->and($refused->context['subtype'] ?? null)->toBe('cogs')
        ->and(expState())->toBe($before)
        ->and(expRows())->toBe($rows);
});

it('refuses an account that was deleted or deactivated since, with the chart\'s own refusal naming account_id (AC-7)', function (array $change, AccountRefusal $reason) {
    ['w' => $w, 'id' => $id] = rxcWorld();
    FinanceSeed::connection()->table('accounts')->where('id', $w['operating'])->update($change);

    $refused = null;

    try {
        rxcReactivate($w['manager'], $id);
    } catch (AccountRefused $thrown) {
        $refused = $thrown;
    }

    expect($refused)->toBeInstanceOf(AccountRefused::class)
        ->and($refused?->reason)->toBe($reason)
        ->and($refused?->field)->toBe('account_id')
        ->and((int) ExpenseSeed::row('expense_categories', $id)['is_active'])->toBe(0);
})->with([
    'deleted' => [['deleted_at' => FinanceSeed::NOW, 'is_active' => false], AccountRefusal::AccountNotLive],
    'inactive' => [['is_active' => false], AccountRefusal::AccountInactive],
]);

it('judges the category id before anything else: a malformed one is validation naming category_id (AC-7, D-33)', function () {
    $w = expWorld();

    foreach ([null, 'x', 7] as $id) {
        expect(expRefusal(FinanceRefusal::Validation, fn () => rxcReactivate($w['manager'], $id))->field)->toBe('category_id');
    }
});

it('refuses a caller without the key not_permitted before the id is read, with no statement on a Finance table (AC-61)', function () {
    ['w' => $w, 'id' => $id] = rxcWorld();

    foreach ([$w['recorder'], $w['viewer'], FinanceSeed::nobody('exp-nobody')] as $caller) {
        [$statements, $thrown] = cashStatements(fn () => rxcReactivate($caller, 'x'));

        expect($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::NotPermitted);

        foreach (['expense_categories', 'expenses', 'accounts', 'audit_logs'] as $table) {
            expect(cashStatementsOn($statements, $table))->toBe([], $table);
        }
    }

    expect((int) ExpenseSeed::row('expense_categories', $id)['is_active'])->toBe(0);
});

it('locks the peeked account before it locks the category (plan Ruling 11)', function () {
    ['w' => $w, 'id' => $id] = rxcWorld();

    [$before, $after, $thrown] = cashStatementsAroundTransaction(fn () => rxcReactivate($w['manager'], $id));

    $accountAt = null;
    $categoryAt = null;

    foreach ($after as $index => $sql) {
        if ($accountAt === null && preg_match('/from "accounts" where "id" = \?/', $sql) === 1) {
            $accountAt = $index;
        }

        if ($categoryAt === null && preg_match('/from "expense_categories"/', $sql) === 1) {
            $categoryAt = $index;
        }
    }

    expect($thrown)->toBeNull()
        ->and(cashStatementsOn($before, 'expense_categories'))->toHaveCount(1)
        ->and($accountAt)->toBe(0)
        ->and($categoryAt)->toBe(1);
});

it('retries once when the peek missed a category that exists, and succeeds (lesson 6)', function () {
    ['w' => $w, 'id' => $id] = rxcWorld();

    app()->singleton(ExpenseCategoryRows::class, fn () => new class(app(TenantConnection::class)) extends ExpenseCategoryRows
    {
        public int $misses = 1;

        public function byIdUnlocked(string $id): ?object
        {
            if ($this->misses > 0) {
                $this->misses--;

                return null;
            }

            return parent::byIdUnlocked($id);
        }
    });

    $begins = 0;
    FinanceSeed::connection()->getEventDispatcher()?->listen(TransactionBeginning::class, function () use (&$begins): void {
        $begins++;
    });

    expect(rxcReactivate($w['manager'], $id)->isActive)->toBeTrue()->and($begins)->toBe(2);
});

it('raises, never refuses, when the peek misses twice a category that exists (lesson 6)', function () {
    ['w' => $w, 'id' => $id] = rxcWorld();

    app()->singleton(ExpenseCategoryRows::class, fn () => new class(app(TenantConnection::class)) extends ExpenseCategoryRows
    {
        public function byIdUnlocked(string $id): ?object
        {
            return null;
        }
    });

    expect(fn () => rxcReactivate($w['manager'], $id))->toThrow(RuntimeException::class)
        ->and((int) ExpenseSeed::row('expense_categories', $id)['is_active'])->toBe(0);
});

it('retries when the account moved between the peek and the lock, and judges the second look (lesson 6)', function () {
    ['w' => $w, 'id' => $id] = rxcWorld();
    $moved = false;

    app()->singleton(ExpenseCategoryRows::class, function () use ($w, $id, &$moved) {
        return new class(app(TenantConnection::class), $w['other'], $id, $moved) extends ExpenseCategoryRows
        {
            public function __construct(TenantConnection $tenant, private readonly string $to, private readonly string $categoryId, private bool &$moved)
            {
                parent::__construct($tenant);
            }

            public function byIdUnlocked(string $id): ?object
            {
                $row = parent::byIdUnlocked($id);

                if (! $this->moved) {
                    $this->moved = true;
                    FinanceSeed::connection()->table('expense_categories')->where('id', $this->categoryId)->update(['account_id' => $this->to]);
                }

                return $row;
            }
        };
    });

    $view = rxcReactivate($w['manager'], $id);

    expect($view->isActive)->toBeTrue()->and($view->accountId)->toBe($w['other']);
});
