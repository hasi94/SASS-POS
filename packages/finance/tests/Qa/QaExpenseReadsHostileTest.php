<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Features\GetExpense\GetExpense;
use Flexipos\Finance\Features\GetExpense\GetExpenseHandler;
use Flexipos\Finance\Features\GetExpenseCategory\GetExpenseCategory;
use Flexipos\Finance\Features\GetExpenseCategory\GetExpenseCategoryHandler;
use Flexipos\Finance\Features\ListExpenseCategories\ListExpenseCategories;
use Flexipos\Finance\Features\ListExpenseCategories\ListExpenseCategoriesHandler;
use Flexipos\Finance\Features\ListExpenses\ListExpenses;
use Flexipos\Finance\Features\ListExpenses\ListExpensesHandler;
use Flexipos\Finance\Tests\Support\ExpenseSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| QA T-046 - reading expenses and categories (AC-10, AC-47, AC-54 to AC-57),
| written from the spec
|--------------------------------------------------------------------------
|
| Get and list of both, every filter and its validation, the keyset walk at every
| page size, the approval queue, soft-deleted and inactive parents still readable,
| an id that names nothing, the permission, and the promise that a read writes,
| locks and opens nothing.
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
 * @param  array<string, mixed>  $filters
 */
function qrdExpenses(?string $actor, array $filters = [], mixed $size = null, mixed $afterDate = null, mixed $afterId = null): mixed
{
    return app(ListExpensesHandler::class)->handle(new ListExpenses($filters, $size, $afterDate, $afterId, $actor));
}

/**
 * @param  array<string, mixed>  $filters
 */
function qrdCategories(?string $actor, array $filters = [], mixed $size = null, mixed $afterCode = null, mixed $afterId = null): mixed
{
    return app(ListExpenseCategoriesHandler::class)->handle(new ListExpenseCategories($filters, $size, $afterCode, $afterId, $actor));
}

/**
 * Nine expenses over three dates, two branches, two recorders, three categories and several statuses, written raw with fixed ids.
 *
 * @param  array<string, mixed>  $x
 * @return array<string, array<string, mixed>>
 */
function qrdWorld(array $x): array
{
    $rent = qexCategory($x, 'RENT');
    $fuel = qexCategory($x, 'FUEL');
    $gone = qexCategory($x, 'GONE', ['is_active' => false, 'deleted_at' => FinanceSeed::NOW]);
    $rows = [
        'E1' => [$rent, '2026-03-10', 'submitted', $x['branch'], $x['recorder'], '10.0000'],
        'E2' => [$rent, '2026-03-10', 'approved', $x['branch'], $x['recorder'], '20.0000'],
        'E3' => [$fuel, '2026-03-10', 'approved', $x['branch2'], $x['recorderApprover'], '30.0000'],
        'E4' => [$fuel, '2026-03-11', 'rejected', $x['branch'], $x['recorder'], '40.0000'],
        'E5' => [$rent, '2026-03-12', 'cancelled', $x['branch2'], $x['recorder'], '50.0000'],
        'E6' => [$gone, '2026-03-12', 'approved', $x['branch'], $x['recorder'], '60.0000'],
        'E7' => [$fuel, '2026-03-14', 'submitted', $x['branch'], $x['recorderApprover'], '70.0000'],
        'E8' => [$rent, '2026-03-14', 'submitted', $x['branch2'], $x['recorder'], '80.0000'],
        'E9' => [$fuel, '2026-02-01', 'approved', $x['branch'], $x['recorder'], '90.0000'],
    ];
    $out = [];

    foreach ($rows as $key => [$category, $date, $status, $branch, $recorder, $amount]) {
        $id = '01HZ00000000000000000000'.substr($key, 1).'0';
        $id = str_pad(substr($id, 0, 26), 26, '0');
        ExpenseSeed::expense($category, $branch, $recorder, ['id' => $id, 'expense_date' => $date, 'status' => $status, 'amount' => $amount, 'description' => 'SENTINEL text '.$key]);
        $out[$key] = ['id' => $id, 'category' => $category, 'date' => $date, 'status' => $status, 'branch' => $branch, 'recorder' => $recorder];
    }

    return $out;
}

/**
 * @param  array<string, array<string, mixed>>  $world
 * @return list<string>
 */
function qrdKeys(mixed $result, array $world): array
{
    $byId = array_column(array_map(static fn (string $key, array $row): array => [$row['id'], $key], array_keys($world), $world), 1, 0);

    return array_map(static fn ($row): string => $byId[$row->expenseId], $result->rows);
}

it('lists newest first by expense date then id, every status included, with no total and the payment id or null (AC-55)', function () {
    $x = qexWorld();
    $w = qrdWorld($x);

    $result = qrdExpenses($x['viewer']);

    expect(qrdKeys($result, $w))->toBe(['E8', 'E7', 'E6', 'E5', 'E4', 'E3', 'E2', 'E1', 'E9'])
        ->and($result->nextAfterDate)->toBeNull()
        ->and($result->nextAfterId)->toBeNull()
        ->and(array_keys($result->rows[0]->toArray()))->toBe(['expense_id', 'category_id', 'category_code', 'branch_id', 'expense_date', 'amount', 'reference', 'description', 'status', 'recorded_by', 'expense_payment_id'])
        ->and($result->rows[0]->expensePaymentId)->toBeNull()
        ->and($result->rows[0]->amount)->toBe('80.0000')
        // A soft-deleted, inactive category still shows its code.
        ->and($result->rows[2]->categoryCode)->toBe('GONE');
});

it('filters by from and to inclusive, status, category, branch and recorder, alone and together, and an unknown id matches nothing (AC-55)', function () {
    $x = qexWorld();
    $w = qrdWorld($x);
    $keys = static fn (array $filters): array => qrdKeys(qrdExpenses($x['viewer'], $filters), $w);

    expect($keys(['from' => '2026-03-12']))->toBe(['E8', 'E7', 'E6', 'E5'])
        ->and($keys(['to' => '2026-03-10']))->toBe(['E3', 'E2', 'E1', 'E9'])
        ->and($keys(['from' => '2026-03-11', 'to' => '2026-03-12']))->toBe(['E6', 'E5', 'E4'])
        ->and($keys(['from' => '2026-03-12', 'to' => '2026-03-12']))->toBe(['E6', 'E5'])
        ->and($keys(['from' => '2026-03-15']))->toBe([])
        ->and($keys(['from' => '2026-03-12', 'to' => '2026-03-11']))->toBe([])
        ->and($keys(['status' => 'approved']))->toBe(['E6', 'E3', 'E2', 'E9'])
        ->and($keys(['status' => 'submitted']))->toBe(['E8', 'E7', 'E1'])
        ->and($keys(['status' => 'paid']))->toBe([])
        ->and($keys(['category_id' => $w['E3']['category']]))->toBe(['E7', 'E4', 'E3', 'E9'])
        ->and($keys(['category_id' => strtolower($w['E3']['category'])]))->toBe(['E7', 'E4', 'E3', 'E9'])
        ->and($keys(['branch_id' => $x['branch2']]))->toBe(['E8', 'E5', 'E3'])
        ->and($keys(['recorded_by' => $x['recorderApprover']]))->toBe(['E7', 'E3'])
        ->and($keys(['status' => 'approved', 'branch_id' => $x['branch'], 'recorded_by' => $x['recorder']]))->toBe(['E6', 'E2', 'E9'])
        ->and($keys(['category_id' => strtoupper((string) Str::ulid())]))->toBe([])
        ->and($keys(['branch_id' => strtoupper((string) Str::ulid())]))->toBe([])
        ->and($keys(['recorded_by' => strtoupper((string) Str::ulid())]))->toBe([]);
});

it('lists the approvals still waiting for payment with the approved filter, and the approved ones disappear once paid (AC-30, AC-55)', function () {
    $x = qexWorld();
    $category = qexCategory($x);
    $a = qexApproved($x, $category, '10');
    $b = qexApproved($x, $category, '10');

    $queue = array_map(static fn ($row): string => $row->expenseId, qrdExpenses($x['viewer'], ['status' => 'approved'])->rows);
    expect($queue)->toEqualCanonicalizing([$a, $b]);

    $payment = strtoupper((string) Str::ulid());
    qexPay($x['payer'], qexPayBody($a, $x['faBank'], ['expense_payment_id' => $payment]));

    $queue = array_map(static fn ($row): string => $row->expenseId, qrdExpenses($x['viewer'], ['status' => 'approved'])->rows);
    $paid = qrdExpenses($x['viewer'], ['status' => 'paid'])->rows;

    expect($queue)->toBe([$b])
        ->and($paid)->toHaveCount(1)
        ->and($paid[0]->expensePaymentId)->toBe($payment);
});

it('validates every filter, case-sensitively, and refuses an unknown filter, a bad date and a mis-cased status (AC-55)', function (array $filters, string $expected) {
    $x = qexWorld();

    expect(qexTry(fn () => qrdExpenses($x['viewer'], $filters))[0])->toBe($expected);
})->with([
    'unknown filter' => [['colour' => 'red'], 'validation@-'],
    'is_active is a category filter, not an expense one' => [['is_active' => true], 'validation@-'],
    'bad from' => [['from' => '2026-02-30'], 'invalid_date@from'],
    'bad to' => [['to' => '2026-3-1'], 'invalid_date@to'],
    'from as a date-time' => [['from' => '2026-03-01 00:00:00'], 'invalid_date@from'],
    'null from' => [['from' => null], 'invalid_date@from'],
    'upper-case status' => [['status' => 'Approved'], 'validation@status'],
    'unknown status' => [['status' => 'posted'], 'validation@status'],
    'empty status' => [['status' => ''], 'validation@status'],
    'status with a space' => [['status' => ' approved'], 'validation@status'],
    'null status' => [['status' => null], 'validation@status'],
    'category not a ULID' => [['category_id' => 'abc'], 'validation@category_id'],
    'branch not a ULID' => [['branch_id' => 5], 'validation@branch_id'],
    'recorder not a ULID' => [['recorded_by' => ''], 'validation@recorded_by'],
]);

it('walks every page size with a keyset cursor, visiting each expense once in order, with same-day ties kept stable (AC-55)', function () {
    $x = qexWorld();
    $w = qrdWorld($x);
    $full = qrdKeys(qrdExpenses($x['viewer']), $w);

    foreach ([1, 2, 3, 4, 5, 8, 9, 10, 200] as $size) {
        $seen = [];
        $date = null;
        $id = null;

        for ($page = 0; $page < 20; $page++) {
            $result = qrdExpenses($x['viewer'], [], $size, $date, $id);
            $seen = [...$seen, ...qrdKeys($result, $w)];

            expect(count($result->rows))->toBeLessThanOrEqual($size);

            if ($result->nextAfterDate === null) {
                expect($result->nextAfterId)->toBeNull();

                break;
            }

            expect($result->rows)->toHaveCount($size);
            [$date, $id] = [$result->nextAfterDate, $result->nextAfterId];
        }

        expect($seen)->toBe($full, 'page size '.$size);
    }
});

it('refuses a page size outside 1 to the maximum or not an integer, and a cursor of one half or malformed, before reading (AC-55, AC-10)', function () {
    $x = qexWorld();
    qrdWorld($x);

    foreach ([0, -1, 201, '50', 1.5, true, [], 'x'] as $size) {
        expect(qexTry(fn () => qrdExpenses($x['viewer'], [], $size))[0])->toBe('page_size_invalid@page_size', json_encode($size))
            ->and(qexTry(fn () => qrdCategories($x['viewer'], [], $size))[0])->toBe('page_size_invalid@page_size', json_encode($size));
    }

    foreach ([['2026-03-10', null], [null, '01HZ00000000000000000000010'], ['2026-03-10', 'bad'], ['bad', strtoupper((string) Str::ulid())], ['2026-02-30', strtoupper((string) Str::ulid())]] as [$date, $id]) {
        expect(qexTry(fn () => qrdExpenses($x['viewer'], [], null, $date, $id))[0])->toBe('cursor_invalid@cursor');
    }

    expect(qexTry(fn () => qrdCategories($x['viewer'], [], null, 'A', null))[0])->toBe('cursor_invalid@cursor')
        ->and(qexTry(fn () => qrdCategories($x['viewer'], [], null, null, strtoupper((string) Str::ulid())))[0])->toBe('cursor_invalid@cursor');
});

// ------------------------------------------------------------------ get

it('gets one expense with every fact of its trail, and a soft-deleted category and a deleted branch do not hide it (AC-54, AC-57)', function () {
    $x = qexWorld();
    $category = qexCategory($x, 'RENT');
    $recorded = qexRecord($x['recorder'], qexRecordBody($x, $category, ['amount' => '25']))->expenseId;
    qexApprove($x['approver'], $recorded);

    // The payment is made a day later than the recording, so the paying time and the recording time differ in the view.
    app()->instance(RunnerClock::class, RunnerClock::fixedAt('2026-11-11 08:30:00.000'));
    $paymentId = strtoupper((string) Str::ulid());
    qexPay($x['payer'], qexPayBody($recorded, $x['faBank'], ['expense_payment_id' => $paymentId]));
    $flow = ['expense' => $recorded, 'payment' => $paymentId];
    FinanceSeed::connection()->table('expense_categories')->where('id', $category)->update(['is_active' => false, 'deleted_at' => FinanceSeed::NOW]);
    FinanceSeed::connection()->table('branches')->where('id', $x['branch'])->update(['deleted_at' => FinanceSeed::NOW]);

    $view = app(GetExpenseHandler::class)->handle(new GetExpense(strtolower($flow['expense']), $x['viewer']));

    expect($view->expenseId)->toBe($flow['expense'])
        ->and($view->status)->toBe('paid')
        ->and($view->amount)->toBe('25.0000')
        ->and($view->paidAt)->toBe('2026-11-11 08:30:00.000')
        ->and($view->recordedAt)->toBe('2026-11-10 10:00:00.000')
        ->and($view->toArray()['recorded_at'])->toBe('2026-11-10 10:00:00.000')
        ->and($view->toArray()['paid_at'])->toBe($view->paidAt)
        ->and($view->toArray()['paid_by'])->toBe($x['payer'])
        ->and($view->toArray()['expense_payment_id'])->toBe($flow['payment'])
        ->and($view->toArray()['journal_entry_number'])->toBe($view->journalEntryNumber)
        ->and($view->categoryCode)->toBe('RENT')
        ->and($view->replayed)->toBeFalse()
        ->and($view->expensePaymentId)->toBe($flow['payment'])
        ->and($view->paymentStatus)->toBe('paid')
        ->and($view->financialAccountId)->toBe($x['faBank'])
        ->and($view->paymentDate)->toBe('2026-03-15')
        ->and($view->journalEntryNumber)->toStartWith('JE-')
        ->and($view->bankTransactionId)->not->toBeNull()
        ->and($view->paidBy)->toBe($x['payer'])
        ->and($view->approvedBy)->toBe($x['approver'])
        ->and($view->recordedBy)->toBe($x['recorder'])
        ->and($view->reversalDate)->toBeNull()
        ->and($view->reversalEntryId)->toBeNull()
        ->and($view->reversedBy)->toBeNull();

    // The view carries no bank detail of any kind.
    $text = json_encode($view->toArray());

    foreach (['account_no', 'iban', 'swift', 'bank_name'] as $detail) {
        expect($text)->not->toContain($detail);
    }
});

it('gets a reversed expense with the whole reversal record (AC-47, AC-57)', function () {
    $x = qexWorld();
    $category = qexCategory($x);
    $flow = qexInStatus($x, $category, 'reversed');

    $view = app(GetExpenseHandler::class)->handle(new GetExpense($flow['expense'], $x['viewer']));

    expect($view->status)->toBe('reversed')
        ->and($view->paymentStatus)->toBe('cancelled')
        ->and($view->reversalDate)->toBe('2026-03-20')
        ->and($view->reversalReason)->toBe('mistake')
        ->and($view->reversalEntryId)->not->toBeNull()
        ->and($view->reversalEntryNumber)->toStartWith('JE-')
        ->and($view->reversedBy)->toBe($x['reverser'])
        ->and($view->reversedAt)->not->toBeNull();
});

it('refuses a get of a malformed id invalid_expense_id, an unknown one expense_not_found, and without the view key not_permitted, writing and locking nothing (AC-54, AC-56)', function () {
    $x = qexWorld();
    $category = qexCategory($x);
    $flow = qexInStatus($x, $category, 'approved');
    $before = qexSnapshot();
    $get = static fn (?string $actor, mixed $id) => app(GetExpenseHandler::class)->handle(new GetExpense($id, $actor));

    expect(qexTry(fn () => $get($x['viewer'], 'abc'))[0])->toBe('invalid_expense_id@expense_id')
        ->and(qexTry(fn () => $get($x['viewer'], null))[0])->toBe('invalid_expense_id@expense_id')
        ->and(qexTry(fn () => $get($x['viewer'], strtoupper((string) Str::ulid())))[0])->toBe('expense_not_found@expense_id');

    // Every other expense key is refused, whatever the id; the read happens only for the holder of view.
    foreach (['recorder', 'approver', 'canceller', 'payer', 'reverser', 'manager'] as $who) {
        expect(qexTry(fn () => $get($x[$who], $flow['expense']))[0])->toBe('not_permitted@-', $who)
            ->and(qexTry(fn () => $get($x[$who], 'abc'))[0])->toBe('not_permitted@-', $who)
            ->and(qexTry(fn () => qrdExpenses($x[$who]))[0])->toBe('not_permitted@-', $who)
            ->and(qexTry(fn () => qrdCategories($x[$who]))[0])->toBe('not_permitted@-', $who);
    }

    expect(qexSnapshot())->toBe($before);
});

it('writes no audit row for a read and answers a page with one statement on the expenses table, whatever the filters (AC-55, AC-56)', function () {
    $x = qexWorld();
    $w = qrdWorld($x);
    $audit = FinanceSeed::connection()->table('audit_logs')->count();

    foreach ([[], ['status' => 'approved'], ['from' => '2026-03-11', 'to' => '2026-03-14', 'category_id' => $w['E3']['category'], 'branch_id' => $x['branch']]] as $filters) {
        [$before, $after, $thrown] = cashStatementsAroundTransaction(fn () => qrdExpenses($x['viewer'], $filters, 3));

        expect($thrown)->toBeNull()
            ->and($after)->toBe([])
            ->and(cashStatementsOn($before, 'expenses'))->toHaveCount(1);
    }

    qrdCategories($x['viewer']);
    app(GetExpenseCategoryHandler::class)->handle(new GetExpenseCategory($w['E1']['category'], $x['viewer']));

    expect(FinanceSeed::connection()->table('audit_logs')->count())->toBe($audit);
});

// ------------------------------------------------------------------ categories

it('gets a category by id with every field, a soft-deleted one with its deletion mark, and refuses a malformed or unknown id (AC-10)', function () {
    $x = qexWorld();
    $live = qexCategory($x, 'RENT', ['name' => 'Rent', 'created_by' => $x['manager']]);
    $gone = qexCategory($x, 'GONE', ['deleted_at' => '2026-05-01 00:00:00.000']);
    $get = static fn (?string $actor, mixed $id) => app(GetExpenseCategoryHandler::class)->handle(new GetExpenseCategory($id, $actor));

    expect($get($x['viewer'], strtolower($live))->toArray())->toBe([
        'category_id' => $live, 'code' => 'RENT', 'name' => 'Rent', 'account_id' => $x['operating'], 'is_active' => true,
        'created_by' => $x['manager'], 'created_at' => FinanceSeed::NOW, 'updated_at' => FinanceSeed::NOW, 'deleted_at' => null,
    ])
        ->and($get($x['viewer'], $gone)->deletedAt)->toBe('2026-05-01 00:00:00.000')
        ->and(qexTry(fn () => $get($x['viewer'], 'abc'))[0])->toBe('validation@category_id')
        ->and(qexTry(fn () => $get($x['viewer'], 5))[0])->toBe('validation@category_id')
        ->and(qexTry(fn () => $get($x['viewer'], strtoupper((string) Str::ulid())))[0])->toBe('expense_category_not_found@category_id')
        ->and(qexTry(fn () => $get($x['manager'], $live))[0])->toBe('not_permitted@-');
});

it('lists live categories by code then id, filters by a strict is_active and a q matched against code and name with % and _ literal, and pages by keyset (AC-10)', function () {
    $x = qexWorld();

    foreach ([['B2', 'Banana', true], ['A1', 'Apple', true], ['C3', 'Cherry 100%', false], ['D4', 'Date_4', true], ['E5', 'Elder', true]] as [$code, $name, $active]) {
        qexCategory($x, $code, ['name' => $name, 'is_active' => $active]);
    }

    qexCategory($x, 'ZGONE', ['name' => 'Apple gone', 'deleted_at' => FinanceSeed::NOW]);

    $codes = static fn (array $filters, mixed $size = null): array => array_map(static fn ($row): string => $row->code, qrdCategories($x['viewer'], $filters, $size)->rows);

    expect($codes([]))->toBe(['A1', 'B2', 'C3', 'D4', 'E5'])
        ->and($codes(['is_active' => true]))->toBe(['A1', 'B2', 'D4', 'E5'])
        ->and($codes(['is_active' => false]))->toBe(['C3'])
        ->and($codes(['q' => 'app']))->toBe(['A1'])
        // A literal underscore, not a one-character wildcard: `e_` would match "Cherry" if it were one.
        ->and($codes(['q' => 'e_']))->toBe(['D4'])
        ->and($codes(['q' => '_']))->toBe(['D4'])
        ->and($codes(['q' => '%']))->toBe(['C3'])
        ->and($codes(['q' => 'e']))->toBe(['A1', 'C3', 'D4', 'E5'])
        ->and($codes(['q' => 'nothing like this']))->toBe([])
        ->and($codes(['q' => str_repeat('x', 100)]))->toBe([]);

    // Pages.
    $seen = [];
    $afterCode = null;
    $afterId = null;

    do {
        $page = qrdCategories($x['viewer'], [], 2, $afterCode, $afterId);
        $seen = [...$seen, ...array_map(static fn ($row): string => $row->code, $page->rows)];
        [$afterCode, $afterId] = [$page->nextAfterCode, $page->nextAfterId];
    } while ($afterCode !== null);

    expect($seen)->toBe(['A1', 'B2', 'C3', 'D4', 'E5']);

    foreach ([
        [['is_active' => 'true'], 'validation@is_active'],
        [['is_active' => 1], 'validation@is_active'],
        [['is_active' => null], 'validation@is_active'],
        [['q' => ''], 'validation@q'],
        [['q' => '   '], 'validation@q'],
        [['q' => str_repeat('x', 101)], 'validation@q'],
        [['q' => 5], 'validation@q'],
        [['colour' => 'red'], 'validation@-'],
    ] as [$filters, $expected]) {
        expect(qexTry(fn () => qrdCategories($x['viewer'], $filters))[0])->toBe($expected, json_encode($filters));
    }
});

it('reads a category whose expense account has since been made inactive, and lists an inactive category (AC-10)', function () {
    $x = qexWorld();
    $id = qexCategory($x, 'RENT');
    FinanceSeed::connection()->table('accounts')->where('id', $x['operating'])->update(['is_active' => false]);

    expect(app(GetExpenseCategoryHandler::class)->handle(new GetExpenseCategory($id, $x['viewer']))->accountId)->toBe($x['operating'])
        ->and(qrdCategories($x['viewer'], ['is_active' => true])->rows)->toHaveCount(1);
});
