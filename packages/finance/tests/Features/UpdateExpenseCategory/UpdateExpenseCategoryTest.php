<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Features\UpdateExpenseCategory;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Contracts\Finance\AccountRefusal;
use Flexipos\Contracts\Finance\AccountRefused;
use Flexipos\Contracts\Finance\PostingRefused;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Expenses\ExpenseCategoryRows;
use Flexipos\Finance\Expenses\ExpenseCategoryView;
use Flexipos\Finance\Expenses\ExpenseStatus;
use Flexipos\Finance\Features\UpdateExpenseCategory\UpdateExpenseCategory;
use Flexipos\Finance\Features\UpdateExpenseCategory\UpdateExpenseCategoryHandler;
use Flexipos\Finance\Support\TenantConnection;
use Flexipos\Finance\Tests\Support\ExpenseSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Database\Events\TransactionBeginning;
use RuntimeException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-046 plan step D2 - UpdateExpenseCategory (AC-6, AC-61, AC-62, AC-63)
|--------------------------------------------------------------------------
|
| The handler owns the transaction: every call is made outside one. The
| construction cases show the order of the statements (the stand-in compiles
| every lock to nothing, so the order is all it can prove; the engine half is
| `ExpenseEngineTest`'s, NOT VERIFIED under ENGINE_HOLD): before the BEGIN the
| peek; after it the account reads ascending, then the category read for update,
| then the expense count.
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

/**
 * @param  array<array-key, mixed>  $body
 */
function uecUpdate(?string $actor, mixed $id, array $body): ExpenseCategoryView
{
    return app(UpdateExpenseCategoryHandler::class)->handle(new UpdateExpenseCategory($id, $body, $actor));
}

/**
 * A world and one live category RENT on its operating account.
 *
 * @return array{w: array<string, mixed>, id: string}
 */
function uecWorld(): array
{
    $w = expWorld();

    return ['w' => $w, 'id' => ExpenseSeed::category($w['operating'], ['code' => 'RENT', 'name' => 'Rent'])];
}

/**
 * Runs an update that must be refused, and shows nothing was written.
 *
 * @param  array<array-key, mixed>  $body
 */
function uecRefused(string $actor, mixed $id, array $body): FinanceRefused|AccountRefused|PostingRefused
{
    $before = expState();
    $rows = expRows();

    $refused = cashRefusal(fn () => uecUpdate($actor, $id, $body));

    expect(expState())->toBe($before)->and(expRows())->toBe($rows);

    return $refused;
}

it('changes the name only, writes one audit row with the old and the new name, and leaves everything else as it was (AC-6, AC-62)', function () {
    ['w' => $w, 'id' => $id] = uecWorld();
    $before = ExpenseSeed::row('expense_categories', $id);
    $counts = expState();

    $view = uecUpdate($w['manager'], $id, ['name' => '  Rent and rates ']);
    $after = ExpenseSeed::row('expense_categories', $id);
    $diff = array_diff_assoc((array) $after, (array) $before);
    $changedBy = ['name' => 'Rent and rates', 'updated_at' => '2026-11-10 12:00:00.000'];

    expect($view->name)->toBe('Rent and rates')
        ->and($view->code)->toBe('RENT')
        ->and($view->accountId)->toBe($w['operating'])
        ->and($after['name'])->toBe('Rent and rates')
        ->and($after['updated_at'])->toBe('2026-11-10 12:00:00.000')
        ->and($diff)->toBe($changedBy)
        ->and(expState()['audit'])->toBe($counts['audit'] + 1)
        ->and(expState()['categories'])->toBe($counts['categories']);

    $audit = FinanceSeed::onlyAuditRow();

    expect($audit['action'])->toBe('expense_category_updated')
        ->and($audit['subject_type'])->toBe('expense_category')
        ->and($audit['subject_id'])->toBe($id)
        ->and($audit['actor_id'])->toBe($w['manager'])
        ->and($audit['before'])->toBe(['name' => 'Rent'])
        ->and($audit['after'])->toBe(['name' => 'Rent and rates', 'code' => 'RENT']);
});

it('changes the account of an unused category, naming both accounts in the audit row (AC-6)', function () {
    ['w' => $w, 'id' => $id] = uecWorld();

    $view = uecUpdate($w['manager'], $id, ['account_id' => strtolower($w['other'])]);

    expect($view->accountId)->toBe($w['other'])
        ->and(ExpenseSeed::row('expense_categories', $id)['account_id'])->toBe($w['other']);

    $audit = FinanceSeed::onlyAuditRow();

    expect($audit['before'])->toBe(['account_id' => $w['operating']])
        ->and($audit['after'])->toBe(['account_id' => $w['other'], 'code' => 'RENT']);
});

it('changes both fields in one update, and the audit row names both (AC-6)', function () {
    ['w' => $w, 'id' => $id] = uecWorld();

    uecUpdate($w['manager'], $id, ['account_id' => $w['other'], 'name' => 'Both']);

    $audit = FinanceSeed::onlyAuditRow();

    expect($audit['before'])->toBe(['name' => 'Rent', 'account_id' => $w['operating']])
        ->and($audit['after'])->toBe(['name' => 'Both', 'account_id' => $w['other'], 'code' => 'RENT']);
});

it('refuses an account change once any expense of any status names the category, with the count, and still renames it (AC-6)', function () {
    ['w' => $w, 'id' => $id] = uecWorld();

    foreach (ExpenseStatus::cases() as $status) {
        ExpenseSeed::expense($id, $w['branch'], $w['recorder'], ['status' => $status->value]);

        $refused = uecRefused($w['manager'], $id, ['account_id' => $w['other']]);

        expect($refused)->toBeInstanceOf(FinanceRefused::class, $status->value);

        assert($refused instanceof FinanceRefused);

        expect($refused->reason)->toBe(FinanceRefusal::CategoryHasExpenses, $status->value)
            ->and($refused->field)->toBe('account_id', $status->value)
            ->and($refused->context['count'] ?? null)->toBe(array_search($status, ExpenseStatus::cases(), true) + 1, $status->value);
    }

    // The name is always changeable; an account that equals the stored one is no change at all.
    expect(uecUpdate($w['manager'], $id, ['name' => 'Renamed'])->name)->toBe('Renamed')
        ->and(uecUpdate($w['manager'], $id, ['account_id' => $w['operating'], 'name' => 'Renamed again'])->name)->toBe('Renamed again');
});

it('judges the expense count before the new account: a used category and a wrong account is refused on the count (AC-6)', function () {
    ['w' => $w, 'id' => $id] = uecWorld();
    ExpenseSeed::expense($id, $w['branch'], $w['recorder']);

    $refused = uecRefused($w['manager'], $id, ['account_id' => $w['cash']]);

    expect($refused instanceof FinanceRefused ? $refused->reason : null)->toBe(FinanceRefusal::CategoryHasExpenses);
});

it('judges the new account like a create: wrong kind, unknown, deleted, inactive and header (AC-6, AC-4)', function () {
    ['w' => $w, 'id' => $id] = uecWorld();
    $deleted = FinanceSeed::account('6310', ['type' => 'expense', 'subtype' => 'operating_expense', 'deleted_at' => FinanceSeed::NOW]);
    $inactive = FinanceSeed::account('6320', ['type' => 'expense', 'subtype' => 'operating_expense', 'is_active' => false]);
    $header = FinanceSeed::header('6000', ['type' => 'expense', 'subtype' => 'operating_expense']);

    foreach ([$w['cash'], $w['cogs'], $w['payroll'], $w['ap']] as $account) {
        $refused = uecRefused($w['manager'], $id, ['account_id' => $account]);

        expect($refused instanceof FinanceRefused ? $refused->reason : null)->toBe(FinanceRefusal::ExpenseAccountMismatch)
            ->and($refused instanceof FinanceRefused ? $refused->field : null)->toBe('account_id');
    }

    foreach (['01HZ0000000000000000000ZZ9' => AccountRefusal::AccountNotFound, $deleted => AccountRefusal::AccountNotLive, $inactive => AccountRefusal::AccountInactive, $header => AccountRefusal::AccountNotPostable] as $account => $reason) {
        $refused = uecRefused($w['manager'], $id, ['account_id' => $account]);

        expect($refused)->toBeInstanceOf(AccountRefused::class)
            ->and($refused instanceof AccountRefused ? $refused->reason : null)->toBe($reason)
            ->and($refused instanceof AccountRefused ? $refused->field : null)->toBe('account_id');
    }
});

it('writes nothing for an update whose supplied values all equal the stored ones: no row change, no updated_at change, no audit row, no UPDATE statement (AC-6)', function () {
    ['w' => $w, 'id' => $id] = uecWorld();
    $before = ExpenseSeed::row('expense_categories', $id);
    $counts = expState();

    [$statements, $thrown] = cashStatements(fn () => uecUpdate($w['manager'], $id, ['name' => 'Rent', 'account_id' => strtolower($w['operating'])]));

    expect($thrown)->toBeNull()
        ->and(ExpenseSeed::row('expense_categories', $id))->toBe($before)
        ->and(expState())->toBe($counts);

    foreach ($statements as $sql) {
        expect(stripos($sql, 'update '))->toBeFalse()
            ->and(stripos($sql, 'insert '))->toBeFalse();
    }

    // The same no-op returns the view as stored.
    expect(uecUpdate($w['manager'], $id, ['name' => 'Rent'])->name)->toBe('Rent');
});

it('renames an inactive category (AC-7)', function () {
    $w = expWorld();
    $id = ExpenseSeed::category($w['operating'], ['code' => 'RENT', 'is_active' => false]);

    $view = uecUpdate($w['manager'], $id, ['name' => 'Retired rent']);

    expect($view->name)->toBe('Retired rent')->and($view->isActive)->toBeFalse();
});

it('refuses code as field_immutable, is_active as not_updatable_here, any other key as unknown_field and an empty body validation (AC-6)', function () {
    ['w' => $w, 'id' => $id] = uecWorld();

    $cases = [
        [['code' => 'X'], FinanceRefusal::FieldImmutable, 'code'],
        [['code' => 'X', 'bogus' => 1], FinanceRefusal::FieldImmutable, 'code'],
        [['is_active' => false], FinanceRefusal::NotUpdatableHere, 'is_active'],
        [['bogus' => 1, 'name' => 'x'], FinanceRefusal::UnknownField, 'bogus'],
        [[], FinanceRefusal::Validation, null],
        [['name' => ''], FinanceRefusal::Validation, 'name'],
        [['account_id' => 'x'], FinanceRefusal::Validation, 'account_id'],
    ];

    foreach ($cases as [$body, $reason, $field]) {
        $refused = uecRefused($w['manager'], $id, $body);

        expect($refused instanceof FinanceRefused ? $refused->reason : null)->toBe($reason)
            ->and($refused instanceof FinanceRefused ? $refused->field : 'x')->toBe($field);
    }
});

it('judges the category id before the body: a malformed id is validation naming category_id even beside a malformed body (AC-6, D-33)', function () {
    $w = expWorld();

    foreach ([null, 'x', 5, "01HZ0000000000000000000ZZ9\n"] as $id) {
        $refused = uecRefused($w['manager'], $id, ['code' => 'X', 'bogus' => 1]);

        expect($refused instanceof FinanceRefused ? $refused->reason : null)->toBe(FinanceRefusal::Validation)
            ->and($refused instanceof FinanceRefused ? $refused->field : null)->toBe('category_id');
    }
});

it('refuses an unknown category and a deleted one, after the body checks (AC-6)', function () {
    $w = expWorld();
    $gone = ExpenseSeed::category($w['operating'], ['code' => 'OLD', 'deleted_at' => FinanceSeed::NOW]);

    $unknown = uecRefused($w['manager'], '01HZ0000000000000000000ZZ9', ['name' => 'x']);
    $deleted = uecRefused($w['manager'], $gone, ['name' => 'x']);

    expect($unknown instanceof FinanceRefused ? $unknown->reason : null)->toBe(FinanceRefusal::ExpenseCategoryNotFound)
        ->and($unknown instanceof FinanceRefused ? $unknown->field : null)->toBe('category_id')
        ->and($deleted instanceof FinanceRefused ? $deleted->reason : null)->toBe(FinanceRefusal::ExpenseCategoryNotLive);

    // A bad body is judged before the row is looked at: the unknown id is not reached.
    $badBody = uecRefused($w['manager'], '01HZ0000000000000000000ZZ9', ['bogus' => 1]);

    expect($badBody instanceof FinanceRefused ? $badBody->reason : null)->toBe(FinanceRefusal::UnknownField);
});

it('refuses a caller without the key not_permitted before the id and the body are read, with no statement on a Finance table (AC-61)', function () {
    ['w' => $w, 'id' => $id] = uecWorld();

    foreach ([$w['recorder'], $w['viewer'], FinanceSeed::nobody('exp-nobody')] as $caller) {
        [$statements, $thrown] = cashStatements(fn () => uecUpdate($caller, 'x', ['code' => 'X', 'bogus' => 1]));

        expect($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::NotPermitted);

        foreach (['expense_categories', 'expenses', 'accounts', 'journal_entries', 'audit_logs'] as $table) {
            expect(cashStatementsOn($statements, $table))->toBe([], $table);
        }
    }

    expect(ExpenseSeed::row('expense_categories', $id)['name'])->toBe('Rent');
});

/**
 * Seeds a category on an account with a chosen id, and a second account with another chosen id.
 *
 * @return array{w: array<string, mixed>, id: string, stored: string, target: string}
 */
function uecTwoAccounts(string $storedId, string $targetId): array
{
    $w = expWorld();
    $stored = FinanceSeed::account('6501', ['id' => $storedId, 'type' => 'expense', 'subtype' => 'operating_expense']);
    $target = FinanceSeed::account('6502', ['id' => $targetId, 'type' => 'expense', 'subtype' => 'other_expense']);

    return ['w' => $w, 'id' => ExpenseSeed::category($stored, ['code' => 'RENT', 'name' => 'Rent']), 'stored' => $stored, 'target' => $target];
}

it('is built in both id orders: before BEGIN the peek, after it the accounts ascending, then the category for update, then the count (AC-6, plan Ruling 11)', function (string $storedId, string $targetId) {
    $x = uecTwoAccounts($storedId, $targetId);

    [$before, $after, $thrown, $bindings] = cashStatementsAroundTransaction(fn () => uecUpdate($x['w']['manager'], $x['id'], ['account_id' => $x['target']]));

    expect($thrown)->toBeNull();

    // Authorize's own reads sit before the BEGIN too: the peek is the one statement on the category table.
    expect(cashStatementsOn($before, 'expense_categories'))->toHaveCount(1)
        ->and(cashStatementsOn($before, 'expenses'))->toBe([]);

    // After the BEGIN: nothing reads a category or an expense before the two account reads.
    $accountsAt = [];
    $categoryAt = null;
    $countAt = null;

    foreach ($after as $index => $sql) {
        if (preg_match('/from "accounts" where "id" = \?/', $sql) === 1 && $categoryAt === null) {
            $accountsAt[] = $index;
        }

        if ($categoryAt === null && preg_match('/from "expense_categories"/', $sql) === 1 && preg_match('/"accounts"/', $sql) !== 1) {
            $categoryAt = $index;
        }

        if ($countAt === null && preg_match('/count\(\*\).*from "expenses"|from "expenses".*count/', $sql) === 1) {
            $countAt = $index;
        }
    }

    expect($accountsAt)->toHaveCount(2)
        ->and($categoryAt)->not->toBeNull()
        ->and($countAt)->not->toBeNull()
        ->and(max($accountsAt))->toBeLessThan((int) $categoryAt)
        ->and((int) $categoryAt)->toBeLessThan((int) $countAt)
        // Ascending, whichever of the two ids is the stored one.
        ->and($bindings[$accountsAt[0]][0])->toBe(min($storedId, $targetId))
        ->and($bindings[$accountsAt[1]][0])->toBe(max($storedId, $targetId));
})->with([
    'target id below the stored one' => ['01HZ00000000000000000000F9', '01HZ00000000000000000000F1'],
    'target id above the stored one' => ['01HZ00000000000000000000F1', '01HZ00000000000000000000F9'],
]);

it('retries once when the peek missed a category that exists, and succeeds (AC-6, lesson 6)', function () {
    ['w' => $w, 'id' => $id] = uecWorld();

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

    $view = uecUpdate($w['manager'], $id, ['name' => 'After the retry']);

    expect($view->name)->toBe('After the retry')->and($begins)->toBe(2);
});

it('raises, never refuses, when the peek misses twice a category that exists (AC-6, lesson 6)', function () {
    ['w' => $w, 'id' => $id] = uecWorld();

    app()->singleton(ExpenseCategoryRows::class, fn () => new class(app(TenantConnection::class)) extends ExpenseCategoryRows
    {
        public function byIdUnlocked(string $id): ?object
        {
            return null;
        }
    });

    expect(fn () => uecUpdate($w['manager'], $id, ['name' => 'x']))->toThrow(RuntimeException::class)
        ->and(ExpenseSeed::row('expense_categories', $id)['name'])->toBe('Rent');
});

it('retries when the locked account differs from the peeked one, and judges the second look (AC-6)', function () {
    ['w' => $w, 'id' => $id] = uecWorld();
    $moved = false;

    // The first peek sees the old account; the category's account then moves (an expense-free category may change it) before the lock.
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

    $view = uecUpdate($w['manager'], $id, ['name' => 'Second look']);

    expect($view->name)->toBe('Second look')->and($view->accountId)->toBe($w['other']);
});

it('rolls the whole update back when the audit write fails (AC-63)', function () {
    ['w' => $w, 'id' => $id] = uecWorld();

    app()->instance(AuditTrail::class, new class implements AuditTrail
    {
        public function record(string $module, ?string $actorId, string $action, string $subjectType, string $subjectId, ?array $before, ?array $after, ?string $branchId = null): void
        {
            throw new RuntimeException('The audit write failed.');
        }
    });

    $rows = expRows();

    expect(fn () => uecUpdate($w['manager'], $id, ['name' => 'Gone']))->toThrow(RuntimeException::class)
        ->and(expRows())->toBe($rows);
});
