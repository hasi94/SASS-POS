<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Features\CreateExpenseCategory;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Contracts\Finance\AccountRefusal;
use Flexipos\Contracts\Finance\AccountRefused;
use Flexipos\Contracts\Finance\PostingRefused;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Expenses\ExpenseCategoryRows;
use Flexipos\Finance\Expenses\ExpenseCategoryView;
use Flexipos\Finance\Features\CreateExpenseCategory\CreateExpenseCategory;
use Flexipos\Finance\Features\CreateExpenseCategory\CreateExpenseCategoryHandler;
use Flexipos\Finance\Support\TenantConnection;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\ExpenseSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Assert;
use RuntimeException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-046 plan step D1 - CreateExpenseCategory (AC-1 to AC-5, AC-61, AC-62,
| AC-63, AC-64)
|--------------------------------------------------------------------------
|
| The handler owns the transaction: every call is made outside one. `expWorld()`
| is called once per test: a second call re-inserts the same account codes.
| Every refusal asserts nothing was written (the three tables, the movements,
| the journal, the audit rows, the next journal number).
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

/**
 * @param  array<array-key, mixed>  $body
 */
function cecCreate(?string $actor, array $body): ExpenseCategoryView
{
    return app(CreateExpenseCategoryHandler::class)->handle(new CreateExpenseCategory($body, $actor));
}

/**
 * @param  array<string, mixed>  $w
 * @param  array<array-key, mixed>  $over
 * @return array<array-key, mixed>
 */
function cecBody(array $w, array $over = []): array
{
    return array_merge(['code' => 'rent', 'name' => '  Office rent ', 'account_id' => $w['operating']], $over);
}

/**
 * Runs a create that must be refused, and shows nothing was written.
 *
 * @param  array<array-key, mixed>  $body
 */
function cecRefused(string $actor, array $body): FinanceRefused|AccountRefused|PostingRefused
{
    $before = expState();
    $rows = expRows();

    $refused = cashRefusal(fn () => cecCreate($actor, $body));

    expect(expState())->toBe($before)->and(expRows())->toBe($rows);

    return $refused;
}

it('creates a category: the row, the view and the one audit row, whole (AC-1, AC-62)', function () {
    $w = expWorld();
    $before = expState();

    $view = cecCreate($w['manager'], cecBody($w));
    $row = ExpenseSeed::row('expense_categories', $view->categoryId);

    expect(strlen($view->categoryId))->toBe(26)
        ->and($view->categoryId)->toBe(strtoupper($view->categoryId))
        ->and($row)->toBe([
            'id' => $view->categoryId,
            'code' => 'RENT',
            'name' => 'Office rent',
            'account_id' => $w['operating'],
            'is_active' => 1,
            'created_by' => $w['manager'],
            'created_at' => '2026-11-10 10:00:00.000',
            'updated_at' => '2026-11-10 10:00:00.000',
            'deleted_at' => null,
        ])
        ->and($view->toArray())->toBe([
            'category_id' => $view->categoryId,
            'code' => 'RENT',
            'name' => 'Office rent',
            'account_id' => $w['operating'],
            'is_active' => true,
            'created_by' => $w['manager'],
            'created_at' => '2026-11-10 10:00:00.000',
            'updated_at' => '2026-11-10 10:00:00.000',
            'deleted_at' => null,
        ]);

    // Nothing else is written: one category and one audit row.
    $after = expState();

    expect($after['categories'])->toBe($before['categories'] + 1)
        ->and($after['audit'])->toBe($before['audit'] + 1)
        ->and($after['expenses'])->toBe($before['expenses'])
        ->and($after['payments'])->toBe($before['payments'])
        ->and($after['entries'])->toBe($before['entries'])
        ->and($after['lines'])->toBe($before['lines'])
        ->and($after['legs'])->toBe($before['legs'])
        ->and($after['next'])->toBe($before['next']);
});

it('writes one audit row with the exact after, and no name beyond the code and the name itself (AC-62)', function () {
    $w = expWorld();

    $view = cecCreate($w['manager'], cecBody($w));
    $audit = FinanceSeed::onlyAuditRow();

    expect($audit['module'])->toBe('finance')
        ->and($audit['action'])->toBe('expense_category_created')
        ->and($audit['subject_type'])->toBe('expense_category')
        ->and($audit['subject_id'])->toBe($view->categoryId)
        ->and($audit['actor_id'])->toBe($w['manager'])
        ->and($audit['before'])->toBeNull()
        ->and($audit['after'])->toBe(['code' => 'RENT', 'name' => 'Office rent', 'account_id' => $w['operating']]);
});

it('refuses a caller without the key not_permitted before the body is read, with a malformed body and no statement on a Finance table (AC-61)', function () {
    $w = expWorld();

    foreach ([$w['recorder'], $w['viewer'], $w['approver'], $w['payer'], FinanceSeed::nobody()] as $caller) {
        [$statements, $thrown] = cashStatements(fn () => cecCreate($caller, ['code' => ' ', 'bogus' => 1, 'account_id' => 'x']));

        expect($thrown)->toBeInstanceOf(FinanceRefused::class)
            ->and($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::NotPermitted);

        foreach (['expense_categories', 'expenses', 'expense_payments', 'accounts', 'bank_transactions', 'journal_entries', 'journal_lines', 'number_sequences', 'audit_logs'] as $table) {
            expect(cashStatementsOn($statements, $table))->toBe([], $table);
        }
    }

    // A null actor and a non-ULID actor are refused too.
    foreach ([null, 'not-a-ulid'] as $caller) {
        expect(cashRefusal(fn () => cecCreate($caller, cecBody($w)))->reason ?? null)->toBe(FinanceRefusal::NotPermitted);
    }

    expect(expState()['categories'])->toBe(0);
});

it('accepts every expense account of the two allowed subtypes, a system account and one with postings (AC-4)', function () {
    $w = expWorld();
    $system = FinanceSeed::account('6300', ['type' => 'expense', 'subtype' => 'operating_expense', 'is_system' => true]);
    $posted = FinanceSeed::account('6400', ['type' => 'expense', 'subtype' => 'other_expense']);
    CashSeed::entry($w['periods'][3], '2026-03-10', [[$posted, '5.0000', '0.0000'], [$w['cash'], '0.0000', '5.0000']]);

    foreach (['A1' => $w['operating'], 'A2' => $w['other'], 'A3' => $system, 'A4' => $posted] as $code => $account) {
        $view = cecCreate($w['manager'], cecBody($w, ['code' => $code, 'account_id' => $account]));

        expect($view->accountId)->toBe($account);
    }

    // Several categories may map the same account.
    expect(cecCreate($w['manager'], cecBody($w, ['code' => 'A5', 'account_id' => $w['operating']]))->accountId)->toBe($w['operating']);
});

it('refuses an account that is unknown, deleted, inactive or a header, naming account_id (AC-4)', function () {
    $w = expWorld();
    $deleted = FinanceSeed::account('6310', ['type' => 'expense', 'subtype' => 'operating_expense', 'deleted_at' => FinanceSeed::NOW]);
    $inactive = FinanceSeed::account('6320', ['type' => 'expense', 'subtype' => 'operating_expense', 'is_active' => false]);
    $header = FinanceSeed::header('6000', ['type' => 'expense', 'subtype' => 'operating_expense']);

    $cases = [
        'unknown' => ['01HZ0000000000000000000ZZ9', AccountRefusal::AccountNotFound],
        'deleted' => [$deleted, AccountRefusal::AccountNotLive],
        'inactive' => [$inactive, AccountRefusal::AccountInactive],
        'header' => [$header, AccountRefusal::AccountNotPostable],
    ];

    foreach ($cases as $name => [$account, $reason]) {
        $refused = cecRefused($w['manager'], cecBody($w, ['account_id' => $account]));

        expect($refused)->toBeInstanceOf(AccountRefused::class, $name)
            ->and($refused instanceof AccountRefused ? $refused->reason : null)->toBe($reason, $name)
            ->and($refused instanceof AccountRefused ? $refused->field : null)->toBe('account_id', $name);
    }
});

it('refuses every account that is not an operating or other expense account with no control type, with the context (AC-4)', function () {
    $w = expWorld();
    $wrong = [
        'asset' => $w['cash'], 'revenue' => $w['sales'], 'equity' => $w['equity'], 'cost of goods' => $w['cogs'],
        'payroll expense' => $w['payroll'], 'AP-controlled operating expense' => $w['ap'],
    ];

    foreach ($wrong as $name => $account) {
        $refused = cecRefused($w['manager'], cecBody($w, ['account_id' => $account]));

        expect($refused)->toBeInstanceOf(FinanceRefused::class, $name);

        assert($refused instanceof FinanceRefused);

        expect($refused->reason)->toBe(FinanceRefusal::ExpenseAccountMismatch, $name)
            ->and($refused->field)->toBe('account_id', $name)
            ->and($refused->context['allowed'] ?? null)->toBe([
                ['type' => 'expense', 'subtype' => 'operating_expense'],
                ['type' => 'expense', 'subtype' => 'other_expense'],
            ], $name);
    }

    $ap = cecRefused($w['manager'], cecBody($w, ['account_id' => $w['ap']]));

    expect($ap instanceof FinanceRefused ? $ap->context['control_type'] : null)->toBe('ap');
});

it('refuses a code held by a live or a soft-deleted category in any letter case, naming the field and the holder (AC-2)', function () {
    $w = expWorld();
    $live = ExpenseSeed::category($w['operating'], ['code' => 'RENT']);
    $gone = ExpenseSeed::category($w['operating'], ['code' => 'OLD', 'deleted_at' => FinanceSeed::NOW]);

    foreach (['rent' => $live, 'Rent' => $live, 'RENT' => $live, 'old' => $gone, 'OLD' => $gone] as $code => $holder) {
        $refused = cecRefused($w['manager'], cecBody($w, ['code' => $code]));

        expect($refused)->toBeInstanceOf(FinanceRefused::class);

        assert($refused instanceof FinanceRefused);

        expect($refused->reason)->toBe(FinanceRefusal::CodeInUse, $code)
            ->and($refused->field)->toBe('code', $code)
            ->and($refused->context['holder_id'] ?? null)->toBe($holder, $code);
    }
});

it('judges the account before the code: a held code on an unusable account is refused on the account (AC-5)', function () {
    $w = expWorld();
    ExpenseSeed::category($w['operating'], ['code' => 'RENT']);

    $refused = cecRefused($w['manager'], cecBody($w, ['account_id' => $w['cash']]));

    expect($refused instanceof FinanceRefused ? $refused->reason : null)->toBe(FinanceRefusal::ExpenseAccountMismatch);

    $unknown = cecRefused($w['manager'], cecBody($w, ['account_id' => '01HZ0000000000000000000ZZ9']));

    expect($unknown)->toBeInstanceOf(AccountRefused::class);
});

it('answers the loser of a same-code race with code_in_use naming the holder, never a database error (AC-2, unique backstop)', function () {
    $w = expWorld();
    $holder = ExpenseSeed::category($w['operating'], ['code' => 'RENT']);

    // The first look misses once, as if the holder committed after it: the insert collides with the unique key.
    app()->singleton(ExpenseCategoryRows::class, fn () => new class(app(TenantConnection::class)) extends ExpenseCategoryRows
    {
        public int $misses = 1;

        public function byCodeUnlocked(string $code): ?object
        {
            if ($this->misses > 0) {
                $this->misses--;

                return null;
            }

            return parent::byCodeUnlocked($code);
        }
    });

    $before = expState();
    $refused = null;

    try {
        cecCreate($w['manager'], cecBody($w));
    } catch (QueryException $thrown) {
        Assert::fail('A duplicate-key error reached the caller: '.$thrown->getMessage());
    } catch (FinanceRefused $thrown) {
        $refused = $thrown;
    }

    expect($refused?->reason)->toBe(FinanceRefusal::CodeInUse)
        ->and($refused?->field)->toBe('code')
        ->and($refused?->context['holder_id'] ?? null)->toBe($holder)
        ->and(expState())->toBe($before);
});

it('rethrows a unique violation that no category explains, rather than guess (AC-2)', function () {
    $w = expWorld();
    ExpenseSeed::category($w['operating'], ['code' => 'RENT']);

    // Both looks miss: the unique key fired and the code is not found afterwards either.
    app()->singleton(ExpenseCategoryRows::class, fn () => new class(app(TenantConnection::class)) extends ExpenseCategoryRows
    {
        public function byCodeUnlocked(string $code): ?object
        {
            return null;
        }
    });

    expect(fn () => cecCreate($w['manager'], cecBody($w)))->toThrow(QueryException::class);
});

it('judges the checks in the AC-5 order with every later stage wrong: key, unknown keys, code, name, account shape, account, code in use', function () {
    $w = expWorld();
    ExpenseSeed::category($w['operating'], ['code' => 'RENT']);

    $wrong = ['bogus' => 1, 'code' => ' ', 'name' => '', 'account_id' => 'x'];
    $steps = [
        ['bogus', FinanceRefusal::UnknownField],
        ['code', FinanceRefusal::InvalidCode],
        ['name', FinanceRefusal::Validation],
        ['account_id', FinanceRefusal::Validation],
    ];
    $fixes = ['bogus' => null, 'code' => 'RENT', 'name' => 'Rent', 'account_id' => $w['cash']];

    // The key is first of all: a caller without it is refused before any of these.
    expect(cashRefusal(fn () => cecCreate($w['recorder'], $wrong))->reason ?? null)->toBe(FinanceRefusal::NotPermitted);

    foreach ($steps as [$key, $reason]) {
        $refused = cecRefused($w['manager'], $wrong);

        expect($refused instanceof FinanceRefused ? $refused->reason : null)->toBe($reason, $key);

        if ($key === 'bogus') {
            unset($wrong['bogus']);
        } else {
            $wrong[$key] = $fixes[$key];
        }
    }

    // Now the shape is right and the account is the wrong kind: the account is judged before the held code.
    $mismatch = cecRefused($w['manager'], $wrong);

    expect($mismatch instanceof FinanceRefused ? $mismatch->reason : null)->toBe(FinanceRefusal::ExpenseAccountMismatch);

    $wrong['account_id'] = $w['operating'];
    $held = cecRefused($w['manager'], $wrong);

    expect($held instanceof FinanceRefused ? $held->reason : null)->toBe(FinanceRefusal::CodeInUse);
});

it('refuses a body naming any key the create does not define, writing nothing (AC-1)', function () {
    $w = expWorld();

    foreach (['parent_id', 'tax_group_id', 'requires_receipt', 'requires_approval', 'approval_threshold', 'workflow_definition_id', 'budget_monthly', 'sort_order', 'is_active', 'id', 'created_by'] as $key) {
        $refused = cecRefused($w['manager'], cecBody($w, [$key => 'x']));

        expect($refused instanceof FinanceRefused ? $refused->reason : null)->toBe(FinanceRefusal::UnknownField, $key);
    }
});

it('rolls the whole create back when the audit write fails (AC-37 shape, AC-63)', function () {
    $w = expWorld();

    app()->instance(AuditTrail::class, new class implements AuditTrail
    {
        public function record(string $module, ?string $actorId, string $action, string $subjectType, string $subjectId, ?array $before, ?array $after, ?string $branchId = null): void
        {
            throw new RuntimeException('The audit write failed.');
        }
    });

    $before = expState();

    expect(fn () => cecCreate($w['manager'], cecBody($w)))->toThrow(RuntimeException::class)
        ->and(expState())->toBe($before);
});

it('writes no audit row for a refusal (AC-63)', function () {
    $w = expWorld();

    cecRefused($w['manager'], cecBody($w, ['account_id' => $w['cash']]));

    expect(expState()['audit'])->toBe(0);
});
