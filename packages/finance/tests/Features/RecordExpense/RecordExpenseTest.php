<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Features\RecordExpense;

use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Expenses\ExpenseReads;
use Flexipos\Finance\Expenses\ExpenseRows;
use Flexipos\Finance\Expenses\ExpenseView;
use Flexipos\Finance\Features\RecordExpense\RecordExpense;
use Flexipos\Finance\Features\RecordExpense\RecordExpenseHandler;
use Flexipos\Finance\Support\TenantConnection;
use Flexipos\Finance\Tests\Support\ExpenseSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Assert;
use RuntimeException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-046 plan step E1 - RecordExpense (AC-11 to AC-22 bar the [ENGINE] races,
| AC-30, AC-61, AC-62, AC-63)
|--------------------------------------------------------------------------
|
| The handler owns the transaction: every call is made outside one. Nothing is
| posted by a recording: every case that records shows no entry, no movement, no
| payment and the journal's next number unchanged. The two seams of AC-22 are
| `ExpenseRows` subclasses that miss the look-up while the winner's row exists,
| because the stand-in has no second connection to race with.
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

const RCX_EXPENSE = '01HZ0000000000000000000E01';

/**
 * @param  array<array-key, mixed>  $body
 */
function rcxRecord(?string $actor, array $body): ExpenseView
{
    return app(RecordExpenseHandler::class)->handle(new RecordExpense($body, $actor));
}

/**
 * A world, a category RENT and a record body that names them.
 *
 * @return array{w: array<string, mixed>, category: string, body: array<string, mixed>}
 */
function rcxWorld(): array
{
    $w = expWorld();
    $category = ExpenseSeed::category($w['operating'], ['code' => 'RENT', 'name' => 'Rent']);

    return [
        'w' => $w,
        'category' => $category,
        'body' => [
            'expense_id' => RCX_EXPENSE,
            'category_id' => $category,
            'branch_id' => $w['branch'],
            'expense_date' => '2026-03-10',
            'amount' => '25.5',
            'reference' => ' INV-1 ',
            'description' => ' Office rent for March ',
        ],
    ];
}

/**
 * A record that must be refused, with nothing written.
 *
 * @param  array<array-key, mixed>  $body
 */
function rcxRefused(FinanceRefusal $reason, string $actor, array $body, ?string $context = null): FinanceRefused
{
    $before = expState();
    $rows = expRows();

    $refused = expRefusal($reason, fn () => rcxRecord($actor, $body), $context);

    expect(expState())->toBe($before)->and(expRows())->toBe($rows);

    return $refused;
}

/**
 * The view without its `replayed` flag, for comparing a replay with a fresh read.
 *
 * @return array<string, string|bool|null>
 */
function rcxWithoutReplayed(ExpenseView $view): array
{
    $array = $view->toArray();
    unset($array['replayed']);

    return $array;
}

it('records an expense: the row and the view whole, status submitted, the recorder and the time (AC-11)', function () {
    ['w' => $w, 'category' => $category, 'body' => $body] = rcxWorld();

    $view = rcxRecord($w['recorder'], $body);

    expect(ExpenseSeed::row('expenses', RCX_EXPENSE))->toBe([
        'id' => RCX_EXPENSE,
        'category_id' => $category,
        'branch_id' => $w['branch'],
        'expense_date' => '2026-03-10',
        'amount' => 25.5,
        'reference' => 'INV-1',
        'description' => 'Office rent for March',
        'status' => 'submitted',
        'created_by' => $w['recorder'],
        'approved_by' => null,
        'approved_at' => null,
        'rejected_by' => null,
        'rejected_at' => null,
        'rejected_reason' => null,
        'cancelled_by' => null,
        'cancelled_at' => null,
        'cancel_reason' => null,
        'posted_at' => null,
        'created_at' => '2026-11-10 12:00:00.000',
        'updated_at' => '2026-11-10 12:00:00.000',
    ])->and($view->toArray())->toBe([
        'expense_id' => RCX_EXPENSE,
        'category_id' => $category,
        'category_code' => 'RENT',
        'branch_id' => $w['branch'],
        'expense_date' => '2026-03-10',
        'amount' => '25.5000',
        'reference' => 'INV-1',
        'description' => 'Office rent for March',
        'status' => 'submitted',
        'recorded_by' => $w['recorder'],
        'recorded_at' => '2026-11-10 12:00:00.000',
        'approved_by' => null,
        'approved_at' => null,
        'rejected_by' => null,
        'rejected_at' => null,
        'rejected_reason' => null,
        'cancelled_by' => null,
        'cancelled_at' => null,
        'cancel_reason' => null,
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
    ]);
});

it('posts nothing: no entry, no line, no movement, no payment, no number consumed, one expense and one audit row (AC-11, AC-30)', function () {
    ['w' => $w, 'body' => $body] = rcxWorld();
    $before = expState();

    rcxRecord($w['recorder'], $body);

    $after = expState();

    expect($after['expenses'])->toBe($before['expenses'] + 1)
        ->and($after['audit'])->toBe($before['audit'] + 1)
        ->and($after['payments'])->toBe($before['payments'])
        ->and($after['categories'])->toBe($before['categories'])
        ->and($after['entries'])->toBe($before['entries'])
        ->and($after['lines'])->toBe($before['lines'])
        ->and($after['legs'])->toBe($before['legs'])
        ->and($after['next'])->toBe($before['next']);
});

it('writes one audit row with the exact after and never the description (AC-62)', function () {
    ['w' => $w, 'category' => $category, 'body' => $body] = rcxWorld();

    rcxRecord($w['recorder'], $body);
    $audit = FinanceSeed::onlyAuditRow();

    expect($audit['module'])->toBe('finance')
        ->and($audit['action'])->toBe('expense_recorded')
        ->and($audit['subject_type'])->toBe('expense')
        ->and($audit['subject_id'])->toBe(RCX_EXPENSE)
        ->and($audit['actor_id'])->toBe($w['recorder'])
        ->and($audit['before'])->toBeNull()
        ->and($audit['after'])->toBe([
            'category_id' => $category,
            'branch_id' => $w['branch'],
            'expense_date' => '2026-03-10',
            'amount' => '25.5000',
            'reference' => 'INV-1',
        ]);

    foreach ($audit as $column) {
        Assert::assertStringNotContainsString('Office rent', json_encode($column, JSON_THROW_ON_ERROR));
    }
});

it('folds the ids to upper case before storing them, and stores a blank reference as null (AC-11, AC-17)', function () {
    ['w' => $w, 'category' => $category, 'body' => $body] = rcxWorld();

    $view = rcxRecord($w['recorder'], [...$body, 'expense_id' => strtolower(RCX_EXPENSE), 'category_id' => strtolower($category), 'branch_id' => strtolower($w['branch']), 'reference' => '  ']);

    expect($view->expenseId)->toBe(RCX_EXPENSE)
        ->and($view->categoryId)->toBe($category)
        ->and($view->branchId)->toBe($w['branch'])
        ->and($view->reference)->toBeNull();
});

it('refuses a category that is unknown, deleted or inactive, naming category_id with the id in the context (AC-13)', function () {
    ['w' => $w, 'body' => $body] = rcxWorld();
    $gone = ExpenseSeed::category($w['operating'], ['code' => 'OLD', 'deleted_at' => FinanceSeed::NOW]);
    $off = ExpenseSeed::category($w['operating'], ['code' => 'OFF', 'is_active' => false]);

    foreach ([
        ['01HZ0000000000000000000ZZ9', FinanceRefusal::ExpenseCategoryNotFound],
        [$gone, FinanceRefusal::ExpenseCategoryNotLive],
        [$off, FinanceRefusal::ExpenseCategoryInactive],
    ] as [$category, $reason]) {
        $refused = rcxRefused($reason, $w['recorder'], [...$body, 'category_id' => $category]);

        expect($refused->field)->toBe('category_id')->and($refused->context['category_id'] ?? null)->toBe($category);
    }
});

it('refuses a branch that is missing or null validation, malformed invalid_branch, unknown or soft-deleted unknown_reference, and accepts an inactive one (AC-14)', function () {
    ['w' => $w, 'body' => $body] = rcxWorld();
    $gone = strtoupper(AccessSeed::branch());
    FinanceSeed::connection()->table('branches')->where('id', $gone)->update(['deleted_at' => FinanceSeed::NOW]);
    $inactive = strtoupper(AccessSeed::branch(false));

    $missing = $body;
    unset($missing['branch_id']);

    expect(rcxRefused(FinanceRefusal::Validation, $w['recorder'], $missing)->field)->toBe('branch_id')
        ->and(rcxRefused(FinanceRefusal::Validation, $w['recorder'], [...$body, 'branch_id' => null])->field)->toBe('branch_id')
        ->and(rcxRefused(FinanceRefusal::InvalidBranch, $w['recorder'], [...$body, 'branch_id' => 'x'])->field)->toBe('branch_id')
        ->and(rcxRefused(FinanceRefusal::UnknownReference, $w['recorder'], [...$body, 'branch_id' => '01HZ0000000000000000000ZZ9'])->field)->toBe('branch_id')
        ->and(rcxRefused(FinanceRefusal::UnknownReference, $w['recorder'], [...$body, 'branch_id' => $gone])->field)->toBe('branch_id');

    expect(rcxRecord($w['recorder'], [...$body, 'branch_id' => $inactive])->branchId)->toBe($inactive);
});

it('answers a replay with the stored expense, replayed true, and equal to a fresh read in every other field (AC-20)', function () {
    ['w' => $w, 'body' => $body] = rcxWorld();

    $first = rcxRecord($w['recorder'], $body);
    $before = expState();

    $replay = rcxRecord($w['recorder'], $body);

    expect($replay->replayed)->toBeTrue()
        ->and(rcxWithoutReplayed($replay))->toBe(rcxWithoutReplayed($first))
        ->and(rcxWithoutReplayed($replay))->toBe(rcxWithoutReplayed(app(ExpenseReads::class)->viewUnlocked(RCX_EXPENSE, false)))
        ->and(expState())->toBe($before);
});

it('compares the amount numerically and the texts after trimming, and ignores the actor and the clock (AC-20)', function () {
    ['w' => $w, 'body' => $body] = rcxWorld();
    rcxRecord($w['recorder'], $body);

    app()->instance(RunnerClock::class, RunnerClock::fixedAt('2030-01-01 00:00:00.000'));

    $replay = rcxRecord(FinanceSeed::admin('exp-admin2'), [
        ...$body, 'amount' => '25.5000', 'reference' => 'INV-1', 'description' => 'Office rent for March',
    ]);

    expect($replay->replayed)->toBeTrue()->and($replay->recordedBy)->toBe($w['recorder']);
});

it('answers a replay in the expense\'s present status, whatever it is now (AC-20)', function () {
    ['w' => $w, 'body' => $body] = rcxWorld();
    rcxRecord($w['recorder'], $body);

    FinanceSeed::connection()->table('expenses')->where('id', RCX_EXPENSE)->update(['status' => 'approved', 'approved_by' => $w['approver'], 'approved_at' => FinanceSeed::NOW]);

    $replay = rcxRecord($w['recorder'], $body);

    expect($replay->status)->toBe('approved')->and($replay->approvedBy)->toBe($w['approver'])->and($replay->replayed)->toBeTrue();
});

it('still answers a replay after the category was deactivated and after the branch was soft-deleted, with no BEGIN and no audit row (AC-20)', function () {
    ['w' => $w, 'category' => $category, 'body' => $body] = rcxWorld();
    rcxRecord($w['recorder'], $body);

    FinanceSeed::connection()->table('expense_categories')->where('id', $category)->update(['is_active' => false]);
    FinanceSeed::connection()->table('branches')->where('id', $w['branch'])->update(['deleted_at' => FinanceSeed::NOW]);
    $before = expState();

    [, $after, $thrown] = cashStatementsAroundTransaction(function () use ($w, $body, &$replay): void {
        $replay = rcxRecord($w['recorder'], $body);
    });

    expect($thrown)->toBeNull()
        ->and($after)->toBe([])
        ->and($replay->replayed)->toBeTrue()
        ->and(expState())->toBe($before);
});

it('refuses the same id with any one field different idempotency_conflict naming expense_id, and leaves the stored expense untouched (AC-21)', function () {
    ['w' => $w, 'category' => $category, 'body' => $body] = rcxWorld();
    rcxRecord($w['recorder'], $body);
    $other = ExpenseSeed::category($w['other'], ['code' => 'FUEL']);
    $branch2 = $w['branch2'];

    $differences = [
        'category' => ['category_id' => $other],
        'branch' => ['branch_id' => $branch2],
        'date' => ['expense_date' => '2026-03-11'],
        'amount' => ['amount' => '25.5001'],
        'amount, a different value' => ['amount' => '26'],
        'reference' => ['reference' => 'INV-2'],
        'reference removed' => ['reference' => null],
        'description' => ['description' => 'Something else'],
    ];

    foreach ($differences as $name => $change) {
        $refused = rcxRefused(FinanceRefusal::IdempotencyConflict, $w['recorder'], [...$body, ...$change], $name);

        expect($refused->field)->toBe('expense_id', $name);
    }

    expect(ExpenseSeed::row('expenses', RCX_EXPENSE)['category_id'])->toBe($category);
});

it('makes two expenses of two requests of equal content under two ids (AC-21)', function () {
    ['w' => $w, 'body' => $body] = rcxWorld();

    rcxRecord($w['recorder'], $body);
    rcxRecord($w['recorder'], [...$body, 'expense_id' => '01HZ0000000000000000000E02']);

    expect(FinanceSeed::connection()->table('expenses')->count())->toBe(2);
});

it('refuses a caller without the key not_permitted before the look-up, whatever the body and even a replay, with no statement on a Finance table (AC-20, AC-61)', function () {
    ['w' => $w, 'body' => $body] = rcxWorld();
    rcxRecord($w['recorder'], $body);

    foreach ([$w['viewer'], $w['approver'], $w['payer'], $w['manager'], FinanceSeed::nobody('exp-nobody')] as $caller) {
        foreach ([$body, ['bogus' => 1, 'amount' => 5.5]] as $request) {
            [$statements, $thrown] = cashStatements(fn () => rcxRecord($caller, $request));

            expect($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::NotPermitted);

            foreach (['expense_categories', 'expenses', 'accounts', 'branches', 'audit_logs'] as $table) {
                expect(cashStatementsOn($statements, $table))->toBe([], $table);
            }
        }
    }

    foreach ([null, 'not-a-ulid'] as $caller) {
        expect(expRefusal(FinanceRefusal::NotPermitted, fn () => rcxRecord($caller, $body))->reason)->toBe(FinanceRefusal::NotPermitted);
    }
});

it('refuses a body naming an attachment, a receipt or any key the record does not define unknown_field (AC-18, D-2)', function () {
    ['w' => $w, 'body' => $body] = rcxWorld();

    foreach (['attachments' => [], 'receipt' => null, 'items' => [], 'tax_amount' => '1', 'status' => 'approved', 'recorded_by' => $w['approver'], 'id' => RCX_EXPENSE, 'payment_account_id' => $w['cash']] as $key => $value) {
        $refused = rcxRefused(FinanceRefusal::UnknownField, $w['recorder'], [...$body, $key => $value], $key);

        expect($refused->context['fields'] ?? null)->toBe([$key]);
    }
});

it('judges the checks in the AC-19 order, the body before the replay look-up and the replay before the category (AC-19)', function () {
    ['w' => $w, 'category' => $category, 'body' => $body] = rcxWorld();
    rcxRecord($w['recorder'], $body);
    $before = expState();

    // The body is judged before the look-up: a malformed amount on an existing id is refused on the amount, not answered as a replay.
    expect(expRefusal(FinanceRefusal::InvalidAmount, fn () => rcxRecord($w['recorder'], [...$body, 'amount' => 'x']))->field)->toBe('amount');

    // The replay is judged before the category: the category is gone and the replay is still answered.
    FinanceSeed::connection()->table('expense_categories')->where('id', $category)->update(['deleted_at' => FinanceSeed::NOW]);

    expect(rcxRecord($w['recorder'], $body)->replayed)->toBeTrue()
        ->and(expState())->toBe($before);

    // The category is judged before the branch: a new id, a deleted category and an unknown branch is refused on the category.
    $new = [...$body, 'expense_id' => '01HZ0000000000000000000E02', 'branch_id' => '01HZ0000000000000000000ZZ9'];

    expect(expRefusal(FinanceRefusal::ExpenseCategoryNotLive, fn () => rcxRecord($w['recorder'], $new))->field)->toBe('category_id');
});

/**
 * Binds an `ExpenseRows` whose look-up by id misses its first `$misses` calls although the expense exists.
 */
function rcxMissingLookups(int $misses): void
{
    app()->singleton(ExpenseRows::class, fn () => new class(app(TenantConnection::class), $misses) extends ExpenseRows
    {
        public function __construct(TenantConnection $tenant, public int $misses)
        {
            parent::__construct($tenant);
        }

        public function byIdUnlocked(string $id): ?object
        {
            if ($this->misses > 0) {
                $this->misses--;

                return null;
            }

            return parent::byIdUnlocked($id);
        }
    });
}

it('answers the loser of a race whose winner committed while it waited as a replay, before any category check: the second look, after the category lock (AC-22, lesson 1)', function () {
    ['w' => $w, 'category' => $category, 'body' => $body] = rcxWorld();
    rcxRecord($w['recorder'], $body);

    // The category is deactivated after the winner; the first look misses once, as if the winner had not committed yet.
    FinanceSeed::connection()->table('expense_categories')->where('id', $category)->update(['is_active' => false]);
    rcxMissingLookups(1);
    $before = expState();

    $answer = rcxRecord($w['recorder'], $body);

    expect($answer->replayed)->toBeTrue()->and(expState())->toBe($before);

    // The same race with another payload is the conflict, never an inactive-category refusal.
    rcxMissingLookups(1);

    expect(expRefusal(FinanceRefusal::IdempotencyConflict, fn () => rcxRecord($w['recorder'], [...$body, 'description' => 'Different']))->field)->toBe('expense_id');
});

it('answers the loser whose insert collides from the winner\'s committed row, and never surfaces a duplicate-key error (AC-22)', function () {
    ['w' => $w, 'body' => $body] = rcxWorld();
    rcxRecord($w['recorder'], $body);

    // Both looks miss: the insert collides with the primary key; the third read, outside the transaction, finds the winner.
    rcxMissingLookups(2);
    $before = expState();
    $answer = null;

    try {
        $answer = rcxRecord($w['recorder'], $body);
    } catch (QueryException $thrown) {
        Assert::fail('A duplicate-key error reached the caller: '.$thrown->getMessage());
    }

    expect($answer->replayed)->toBeTrue()->and(expState())->toBe($before);

    rcxMissingLookups(2);

    expect(expRefusal(FinanceRefusal::IdempotencyConflict, fn () => rcxRecord($w['recorder'], [...$body, 'amount' => '1']))->field)->toBe('expense_id');
});

it('rethrows a duplicate-key error that no stored expense explains, rather than guess (AC-22)', function () {
    ['w' => $w, 'body' => $body] = rcxWorld();
    rcxRecord($w['recorder'], $body);

    // Every look misses, so the collision is real and unexplained.
    rcxMissingLookups(99);

    expect(fn () => rcxRecord($w['recorder'], $body))->toThrow(QueryException::class);
});

it('rolls the whole recording back when the audit write fails (AC-63)', function () {
    ['w' => $w, 'body' => $body] = rcxWorld();

    app()->instance(AuditTrail::class, new class implements AuditTrail
    {
        public function record(string $module, ?string $actorId, string $action, string $subjectType, string $subjectId, ?array $before, ?array $after, ?string $branchId = null): void
        {
            throw new RuntimeException('The audit write failed.');
        }
    });

    $before = expState();

    expect(fn () => rcxRecord($w['recorder'], $body))->toThrow(RuntimeException::class)
        ->and(expState())->toBe($before);
});

it('is built in the plan order: before BEGIN the look-up, after it the category (shared), the plain expense read, the branch read, then the insert (Ruling 6)', function () {
    ['w' => $w, 'body' => $body] = rcxWorld();

    [$before, $after, $thrown] = cashStatementsAroundTransaction(fn () => rcxRecord($w['recorder'], $body));

    expect($thrown)->toBeNull()
        ->and(cashStatementsOn($before, 'expenses'))->toHaveCount(1)
        ->and(cashStatementsOn($before, 'expense_categories'))->toBe([]);

    $at = ['category' => null, 'lookup' => null, 'branch' => null, 'insert' => null];

    foreach ($after as $index => $sql) {
        if ($at['category'] === null && preg_match('/from "expense_categories"/', $sql) === 1) {
            $at['category'] = $index;
        }

        if ($at['lookup'] === null && preg_match('/^select .* from "expenses"/', $sql) === 1) {
            $at['lookup'] = $index;
        }

        if ($at['branch'] === null && preg_match('/from "branches"/', $sql) === 1) {
            $at['branch'] = $index;
        }

        if ($at['insert'] === null && preg_match('/^insert into "expenses"/', $sql) === 1) {
            $at['insert'] = $index;
        }
    }

    expect($at['category'])->toBe(0)
        ->and($at['lookup'])->toBe(1)
        ->and($at['branch'])->toBe(2)
        ->and($at['insert'])->toBe(3);
});

it('writes nothing for a refusal: no expense row, no audit row, no entry (AC-63)', function () {
    ['w' => $w, 'body' => $body] = rcxWorld();

    foreach ([[...$body, 'amount' => '0'], [...$body, 'category_id' => '01HZ0000000000000000000ZZ9'], [...$body, 'bogus' => 1]] as $request) {
        $before = expState();

        cashRefusal(fn () => rcxRecord($w['recorder'], $request));

        expect(expState())->toBe($before);
    }
});
