<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Expenses;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Cash\Money;
use Flexipos\Finance\Expenses\ExpenseCategoryRows;
use Flexipos\Finance\Expenses\ExpenseCategoryWriter;
use Flexipos\Finance\Expenses\ExpensePaymentRows;
use Flexipos\Finance\Expenses\ExpensePaymentWriter;
use Flexipos\Finance\Expenses\ExpenseRows;
use Flexipos\Finance\Expenses\ExpenseStatus;
use Flexipos\Finance\Expenses\ExpenseWriter;
use Flexipos\Finance\Tests\Support\CashSeed;
use Flexipos\Finance\Tests\Support\ExpenseSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use LogicException;
use PHPUnit\Framework\Assert;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| The expense rows classes and the three writers, on the SQLite stand-in
| (T-046 plan step C1; AC-55, AC-56, AC-64, AC-65, Rulings 5, 13 and 14)
|--------------------------------------------------------------------------
|
| Every read finds what it should; the list page is one statement, ordered and
| keyset-paged, and its plan names an `expenses` index. Each writer is exercised
| **directly**, because the handlers' own checks stand in front of it and would
| hide a missing guard (the T-042 W2 survivor lesson): each compare-and-set
| changes one row from its own status and none from every other, and every
| column it does not own is byte-identical afterwards.
|
| Locks compile to nothing on the stand-in, so the lock mode of each locking
| read is shown by compiling the call under MySQL's grammar (`cashCompiled`).
| `[ENGINE]` plans are `ExpenseEngineTest`'s, NOT VERIFIED under ENGINE_HOLD.
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/expense-fixture.php';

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

const EXR_LATER = '2026-11-10 11:00:00.000';

/**
 * A category, an expense of each of two dates and the payment of one, on a world.
 *
 * @return array{w: array<string, mixed>, category: string, other: string, a: string, b: string, c: string, payment: string, fa: string}
 */
function exrWorld(): array
{
    $w = expWorld();
    $category = ExpenseSeed::category($w['operating'], ['code' => 'RENT', 'name' => 'Office rent']);
    $other = ExpenseSeed::category($w['other'], ['code' => 'FUEL', 'name' => 'Fuel_100%']);
    $a = ExpenseSeed::expense($category, $w['branch'], $w['recorder'], ['expense_date' => '2026-03-01', 'id' => '01HZ00000000000000000000A1']);
    $b = ExpenseSeed::expense($category, $w['branch2'], $w['recorder'], ['expense_date' => '2026-03-05', 'id' => '01HZ00000000000000000000A2', 'status' => 'approved']);
    $c = ExpenseSeed::expense($other, $w['branch'], $w['approver'], ['expense_date' => '2026-03-05', 'id' => '01HZ00000000000000000000A3', 'status' => 'paid']);
    $fa = CashSeed::financialAccount($w['cash'], ['code' => 'TILL']);
    $payment = ExpenseSeed::payment($c, $fa, ['id' => '01HZ00000000000000000000B1']);

    return ['w' => $w, 'category' => $category, 'other' => $other, 'a' => $a, 'b' => $b, 'c' => $c, 'payment' => $payment, 'fa' => $fa];
}

/**
 * The statements `$work` sends, with their bindings.
 *
 * @return list<array{0: string, 1: list<mixed>}>
 */
function exrCaptured(callable $work): array
{
    $log = [];

    FinanceSeed::connection()->listen(function ($query) use (&$log): void {
        $log[] = [$query->sql, $query->bindings];
    });

    $work();

    return $log;
}

/**
 * One column of a row as a string, or null for no row or a null column: what an
 * assertion reads, so a mixed property never reaches `expect()`.
 */
function exrField(?object $row, string $column): ?string
{
    return $row === null || $row->{$column} === null ? null : (string) $row->{$column};
}

/**
 * The columns of `$after` whose value differs from `$before`, sorted by column
 * name so a comparison does not depend on the table's column order.
 *
 * @param  array<string, mixed>  $after
 * @param  array<string, mixed>  $before
 * @return array<string, mixed>
 */
function exrDiff(array $after, array $before): array
{
    $changed = array_diff_assoc($after, $before);
    ksort($changed);

    return $changed;
}

/**
 * The same, for an expected map.
 *
 * @param  array<string, mixed>  $expected
 * @return array<string, mixed>
 */
function exrSorted(array $expected): array
{
    ksort($expected);

    return $expected;
}

/**
 * The query plan of one captured statement, one line of detail per row.
 *
 * @param  array{0: string, 1: list<mixed>}  $statement
 * @return list<string>
 */
function exrPlan(array $statement): array
{
    $rows = FinanceSeed::connection()->select('explain query plan '.$statement[0], $statement[1]);

    return array_map(static fn (object $row): string => (string) $row->detail, $rows);
}

// ------------------------------------------------------------------ category rows

it('finds a category by id and by code, live or soft-deleted, and nothing for an unknown one (AC-2)', function () {
    $w = expWorld();
    $live = ExpenseSeed::category($w['operating'], ['code' => 'RENT']);
    $gone = ExpenseSeed::category($w['operating'], ['code' => 'OLD', 'deleted_at' => FinanceSeed::NOW]);
    $rows = app(ExpenseCategoryRows::class);

    expect(exrField($rows->byIdUnlocked($live), 'code'))->toBe('RENT')
        ->and(exrField($rows->byIdUnlocked($gone), 'code'))->toBe('OLD')
        ->and(exrField($rows->byCodeUnlocked('RENT'), 'id'))->toBe($live)
        ->and(exrField($rows->byCodeUnlocked('OLD'), 'id'))->toBe($gone)
        ->and(exrField($rows->byCodeUnlocked('NOPE'), 'id'))->toBeNull()
        ->and(exrField($rows->byIdUnlocked('01HZ00000000000000000000ZZ'), 'id'))->toBeNull()
        ->and(exrField($rows->byIdForUpdate($live), 'code'))->toBe('RENT')
        ->and(exrField($rows->byIdSharedLock($gone), 'code'))->toBe('OLD')
        ->and(exrField($rows->byIdForUpdate('01HZ00000000000000000000ZZ'), 'id'))->toBeNull();
});

it('compiles the two locking category reads with their lock and the plain ones with none', function () {
    $statements = cashCompiled(function (): void {
        $rows = app(ExpenseCategoryRows::class);
        $rows->byIdForUpdate('X');
        $rows->byIdSharedLock('X');
        $rows->byIdUnlocked('X');
        $rows->byCodeUnlocked('X');
        $rows->pageUnlocked([], 11, null, null);
    });

    expect($statements)->toHaveCount(5)
        ->and($statements[0])->toContain('for update')
        ->and($statements[1])->toContain('lock in share mode')
        ->and($statements[2])->not->toContain('lock')
        ->and($statements[3])->not->toContain('lock')
        ->and($statements[4])->not->toContain('lock');
});

it('pages live categories by code then id, with the filters, a literal % and _ in q, and the keyset cursor (AC-10)', function () {
    $w = expWorld();
    $ids = [];

    foreach (['C', 'A', 'B', 'E', 'D'] as $code) {
        $ids[$code] = ExpenseSeed::category($w['operating'], ['code' => $code, 'name' => 'Name '.$code, 'is_active' => $code !== 'B']);
    }

    ExpenseSeed::category($w['operating'], ['code' => 'GONE', 'deleted_at' => FinanceSeed::NOW]);
    ExpenseSeed::category($w['operating'], ['code' => 'PCT', 'name' => '100% sure']);
    ExpenseSeed::category($w['operating'], ['code' => 'UND', 'name' => 'a_b']);
    ExpenseSeed::category($w['operating'], ['code' => 'XYZ', 'name' => 'axb']);

    $rows = app(ExpenseCategoryRows::class);
    $codes = static fn (array $page): array => array_map(static fn (object $row): string => (string) $row->code, $page);

    $all = $rows->pageUnlocked([], 50, null, null);

    expect($codes($all))->toBe(['A', 'B', 'C', 'D', 'E', 'PCT', 'UND', 'XYZ'])
        ->and($codes($rows->pageUnlocked(['is_active' => false], 50, null, null)))->toBe(['B'])
        ->and($codes($rows->pageUnlocked(['is_active' => true], 50, null, null)))->toBe(['A', 'C', 'D', 'E', 'PCT', 'UND', 'XYZ'])
        ->and($codes($rows->pageUnlocked(['q' => 'name c'], 50, null, null)))->toBe(['C'])
        ->and($codes($rows->pageUnlocked(['q' => '100%'], 50, null, null)))->toBe(['PCT'])
        ->and($codes($rows->pageUnlocked(['q' => 'a_b'], 50, null, null)))->toBe(['UND'])
        ->and($codes($rows->pageUnlocked([], 3, null, null)))->toBe(['A', 'B', 'C'])
        ->and($codes($rows->pageUnlocked([], 3, 'C', $ids['C'])))->toBe(['D', 'E', 'PCT'])
        ->and($codes($rows->pageUnlocked([], 3, 'PCT', 'ZZ')))->toBe(['UND', 'XYZ'])
        // A cursor with one half only is not applied here: the handler refuses it before.
        ->and($codes($rows->pageUnlocked([], 2, 'C', null)))->toBe(['A', 'B']);
});

it('breaks a tie on the code by id, ascending, across a page boundary', function () {
    $w = expWorld();

    // Two live categories cannot share a code (unique), so the tie is the id on a different code prefix: order is code, then id.
    $first = ExpenseSeed::category($w['operating'], ['code' => 'T1', 'id' => '01HZ00000000000000000000C2']);
    $second = ExpenseSeed::category($w['operating'], ['code' => 'T2', 'id' => '01HZ00000000000000000000C1']);

    $page = app(ExpenseCategoryRows::class)->pageUnlocked([], 1, null, null);

    expect(exrField($page[0], 'id'))->toBe($first)
        ->and(exrField(app(ExpenseCategoryRows::class)->pageUnlocked([], 1, 'T1', $first)[0], 'id'))->toBe($second);
});

// ------------------------------------------------------------------ expense rows

it('finds an expense by id, with its category code, and reads the pay peek in one statement (AC-44, AC-57)', function () {
    $x = exrWorld();
    $rows = app(ExpenseRows::class);

    expect(exrField($rows->byIdUnlocked($x['a']), 'status'))->toBe('submitted')
        ->and(exrField($rows->byIdUnlocked('01HZ00000000000000000000ZZ'), 'id'))->toBeNull()
        ->and(exrField($rows->byIdForUpdate($x['b']), 'status'))->toBe('approved')
        ->and(exrField($rows->withCodeUnlocked($x['c']), 'category_code'))->toBe('FUEL')
        ->and(exrField($rows->withCodeUnlocked($x['a']), 'description'))->toBe(exrField($rows->byIdUnlocked($x['a']), 'description'))
        ->and(exrField($rows->withCodeUnlocked('01HZ00000000000000000000ZZ'), 'id'))->toBeNull();

    $log = exrCaptured(function () use ($rows, $x, &$peek): void {
        $peek = $rows->payPeekUnlocked($x['c']);
    });

    expect($log)->toHaveCount(1)
        ->and((array) $peek)->toBe(['category_id' => $x['other'], 'category_code' => 'FUEL', 'account_id' => $x['w']['other']])
        ->and($rows->payPeekUnlocked('01HZ00000000000000000000ZZ'))->toBeNull();
});

it('compiles the one locking expense read with its lock and every other with none', function () {
    $statements = cashCompiled(function (): void {
        $rows = app(ExpenseRows::class);
        $rows->byIdForUpdate('X');
        $rows->byIdUnlocked('X');
        $rows->withCodeUnlocked('X');
        $rows->payPeekUnlocked('X');
        $rows->countOfCategoryUnlocked('X');
        $rows->pageUnlocked([], 11, null, null);
    });

    expect($statements)->toHaveCount(6)
        ->and($statements[0])->toContain('for update');

    foreach (array_slice($statements, 1) as $sql) {
        expect($sql)->not->toContain('lock');
    }
});

it('counts the expenses that name a category, whatever their status (AC-6, AC-8)', function () {
    $x = exrWorld();
    $rows = app(ExpenseRows::class);

    foreach (['rejected', 'cancelled', 'reversed'] as $status) {
        ExpenseSeed::expense($x['category'], $x['w']['branch'], $x['w']['recorder'], ['status' => $status]);
    }

    expect($rows->countOfCategoryUnlocked($x['category']))->toBe(5)
        ->and($rows->countOfCategoryUnlocked($x['other']))->toBe(1)
        ->and($rows->countOfCategoryUnlocked('01HZ00000000000000000000ZZ'))->toBe(0);
});

it('pages expenses newest first by date then id, in one statement, with a null payment id for an unpaid one (AC-55)', function () {
    $x = exrWorld();
    $rows = app(ExpenseRows::class);

    $log = exrCaptured(function () use ($rows, &$page): void {
        $page = $rows->pageUnlocked([], 50, null, null);
    });

    $ids = static fn (array $rows): array => array_map(static fn (object $row): string => (string) $row->id, $rows);

    // 2026-03-05 twice (A3 then A2 by id descending), then 2026-03-01.
    expect($log)->toHaveCount(1)
        ->and($ids($page))->toBe([$x['c'], $x['b'], $x['a']])
        ->and(exrField($page[0], 'expense_payment_id'))->toBe($x['payment'])
        ->and(exrField($page[1], 'expense_payment_id'))->toBeNull()
        ->and(exrField($page[0], 'category_code'))->toBe('FUEL')
        ->and(exrField($page[2], 'category_code'))->toBe('RENT');
});

it('filters the expense page by date range inclusive, status, category, branch and recorder (AC-55)', function () {
    $x = exrWorld();
    $w = $x['w'];
    $rows = app(ExpenseRows::class);
    $ids = static fn (array $page): array => array_map(static fn (object $row): string => (string) $row->id, $page);

    expect($ids($rows->pageUnlocked(['from' => '2026-03-05'], 50, null, null)))->toBe([$x['c'], $x['b']])
        ->and($ids($rows->pageUnlocked(['to' => '2026-03-01'], 50, null, null)))->toBe([$x['a']])
        ->and($ids($rows->pageUnlocked(['from' => '2026-03-01', 'to' => '2026-03-05'], 50, null, null)))->toBe([$x['c'], $x['b'], $x['a']])
        ->and($ids($rows->pageUnlocked(['status' => 'approved'], 50, null, null)))->toBe([$x['b']])
        ->and($ids($rows->pageUnlocked(['category_id' => $x['other']], 50, null, null)))->toBe([$x['c']])
        ->and($ids($rows->pageUnlocked(['branch_id' => $w['branch2']], 50, null, null)))->toBe([$x['b']])
        ->and($ids($rows->pageUnlocked(['recorded_by' => $w['approver']], 50, null, null)))->toBe([$x['c']])
        ->and($ids($rows->pageUnlocked(['category_id' => '01HZ00000000000000000000ZZ'], 50, null, null)))->toBe([])
        ->and($ids($rows->pageUnlocked(['status' => 'approved', 'branch_id' => $w['branch']], 50, null, null)))->toBe([]);
});

it('walks the expense page by keyset, exclusive of the cursor, over a date tie (AC-55)', function () {
    $x = exrWorld();
    $rows = app(ExpenseRows::class);
    $ids = static fn (array $page): array => array_map(static fn (object $row): string => (string) $row->id, $page);

    // Pages of two: [c, b] (date tie on 2026-03-05 broken by id descending), then [a].
    $first = $rows->pageUnlocked([], 2, null, null);
    $last = $first[1];

    expect($ids($first))->toBe([$x['c'], $x['b']])
        ->and($ids($rows->pageUnlocked([], 2, (string) $last->expense_date, (string) $last->id)))->toBe([$x['a']])
        // Exclusive: the cursor's own row is never repeated.
        ->and($ids($rows->pageUnlocked([], 50, '2026-03-05', $x['c'])))->toBe([$x['b'], $x['a']])
        ->and($ids($rows->pageUnlocked([], 50, '2026-03-05', $x['b'])))->toBe([$x['a']])
        ->and($ids($rows->pageUnlocked([], 50, '2026-03-01', $x['a'])))->toBe([]);
});

it('plans the expense page on an expenses index and never a full scan, with and without a filter (AC-55, stand-in only)', function () {
    $x = exrWorld();
    $rows = app(ExpenseRows::class);

    $filters = [
        'no filter' => [],
        'category filter' => ['category_id' => $x['category']],
        'branch filter' => ['branch_id' => $x['w']['branch']],
        'status filter' => ['status' => 'approved'],
        'recorder filter' => ['recorded_by' => $x['w']['recorder']],
    ];

    foreach ($filters as $name => $filter) {
        $statements = exrCaptured(function () use ($rows, $filter): void {
            $rows->pageUnlocked($filter, 11, null, null);
        });

        expect($statements)->toHaveCount(1);

        $plan = exrPlan($statements[0]);
        $onExpenses = array_values(array_filter($plan, static fn (string $line): bool => preg_match('/\b(?:SCAN|SEARCH) expenses\b/', $line) === 1));

        expect($onExpenses)->not->toBe([], $name);

        foreach ($onExpenses as $line) {
            Assert::assertStringContainsString('INDEX', $line, $name);
            Assert::assertStringContainsString('expenses_', $line, $name);
        }
    }
});

// ------------------------------------------------------------------ payment rows

it('finds a payment by id and by its expense, and compiles the one locking read with its lock (AC-39)', function () {
    $x = exrWorld();
    $rows = app(ExpensePaymentRows::class);

    expect(exrField($rows->byIdUnlocked($x['payment']), 'expense_id'))->toBe($x['c'])
        ->and(exrField($rows->ofExpenseUnlocked($x['c']), 'id'))->toBe($x['payment'])
        ->and(exrField($rows->ofExpenseUnlocked($x['a']), 'id'))->toBeNull()
        ->and(exrField($rows->byIdUnlocked('01HZ00000000000000000000ZZ'), 'id'))->toBeNull()
        ->and(exrField($rows->byIdForUpdate($x['payment']), 'id'))->toBe($x['payment'])
        ->and(exrField($rows->byIdForUpdate('01HZ00000000000000000000ZZ'), 'id'))->toBeNull();

    $statements = cashCompiled(function (): void {
        $rows = app(ExpensePaymentRows::class);
        $rows->byIdForUpdate('X');
        $rows->byIdUnlocked('X');
        $rows->ofExpenseUnlocked('X');
    });

    expect($statements[0])->toContain('for update')
        ->and($statements[1])->not->toContain('lock')
        ->and($statements[2])->not->toContain('lock');
});

// ------------------------------------------------------------------ the category writer

it('inserts a category and refuses a duplicate code with a unique violation that holds no statement (AC-64)', function () {
    $w = expWorld();
    $writer = app(ExpenseCategoryWriter::class);
    $row = [
        'id' => '01HZ00000000000000000000D1', 'code' => 'RENT', 'name' => 'Rent', 'account_id' => $w['operating'], 'is_active' => true,
        'created_by' => null, 'created_at' => FinanceSeed::NOW, 'updated_at' => FinanceSeed::NOW, 'deleted_at' => null,
    ];

    $writer->insert($row);

    expect(FinanceSeed::connection()->table('expense_categories')->where('code', 'RENT')->count())->toBe(1);

    $thrown = null;

    try {
        $writer->insert([...$row, 'id' => '01HZ00000000000000000000D2']);
    } catch (QueryException $caught) {
        $thrown = $caught;
    }

    expect($thrown)->toBeInstanceOf(UniqueConstraintViolationException::class)
        ->and($thrown?->getBindings())->toBe([]);
});

it('updates only the name and the account of a live category, and nothing of a deleted one (AC-6, AC-65)', function () {
    $w = expWorld();
    $id = ExpenseSeed::category($w['operating'], ['code' => 'RENT', 'name' => 'Rent']);
    $gone = ExpenseSeed::category($w['operating'], ['code' => 'OLD', 'name' => 'Old', 'deleted_at' => FinanceSeed::NOW]);
    $writer = app(ExpenseCategoryWriter::class);
    $before = ExpenseSeed::row('expense_categories', $id);

    expect($writer->update($id, ['name' => 'Rent and rates'], EXR_LATER))->toBe(1);

    $after = ExpenseSeed::row('expense_categories', $id);

    expect($after['name'])->toBe('Rent and rates')
        ->and($after['updated_at'])->toBe(EXR_LATER)
        ->and(exrDiff($after, $before))->toBe(['name' => 'Rent and rates', 'updated_at' => EXR_LATER]);

    expect($writer->update($id, ['account_id' => $w['other']], EXR_LATER))->toBe(1)
        ->and(ExpenseSeed::row('expense_categories', $id)['account_id'])->toBe($w['other']);

    $untouched = ExpenseSeed::row('expense_categories', $gone);

    expect($writer->update($gone, ['name' => 'Changed'], EXR_LATER))->toBe(0)
        ->and(ExpenseSeed::row('expense_categories', $gone))->toBe($untouched)
        ->and($writer->update('01HZ00000000000000000000ZZ', ['name' => 'x'], EXR_LATER))->toBe(0);
});

it('refuses an update of any other column with a LogicException and sends no statement (AC-65)', function (string $column) {
    $w = expWorld();
    $id = ExpenseSeed::category($w['operating'], ['code' => 'RENT']);
    $before = ExpenseSeed::row('expense_categories', $id);
    $writer = app(ExpenseCategoryWriter::class);

    [$statements, $thrown] = cashStatements(fn () => $writer->update($id, [$column => 'X'], EXR_LATER));

    expect($thrown)->toBeInstanceOf(LogicException::class)
        ->and($statements)->toBe([])
        ->and(ExpenseSeed::row('expense_categories', $id))->toBe($before);
})->with(['code' => ['code'], 'is_active' => ['is_active'], 'created_by' => ['created_by'], 'deleted_at' => ['deleted_at'], 'id' => ['id']]);

it('flips the activation flag only from the other value, on a live category, and counts the rows it changed (AC-7)', function () {
    $w = expWorld();
    $id = ExpenseSeed::category($w['operating'], ['code' => 'RENT']);
    $gone = ExpenseSeed::category($w['operating'], ['code' => 'OLD', 'deleted_at' => FinanceSeed::NOW]);
    $writer = app(ExpenseCategoryWriter::class);
    $before = ExpenseSeed::row('expense_categories', $id);

    // Already active: activating changes nothing.
    expect($writer->setActive($id, true, EXR_LATER))->toBe(0)
        ->and(ExpenseSeed::row('expense_categories', $id))->toBe($before)
        ->and($writer->setActive($id, false, EXR_LATER))->toBe(1);

    $off = ExpenseSeed::row('expense_categories', $id);

    expect((int) $off['is_active'])->toBe(0)
        ->and($off['updated_at'])->toBe(EXR_LATER)
        ->and(array_keys(exrDiff($off, $before)))->toEqualCanonicalizing(['is_active', 'updated_at'])
        ->and($writer->setActive($id, false, EXR_LATER))->toBe(0)
        ->and($writer->setActive($id, true, EXR_LATER))->toBe(1);

    // A soft-deleted category is never switched, whatever the flag.
    $deleted = ExpenseSeed::row('expense_categories', $gone);

    expect($writer->setActive($gone, false, EXR_LATER))->toBe(0)
        ->and(ExpenseSeed::row('expense_categories', $gone))->toBe($deleted);
});

it('soft-deletes a live category once, setting deleted_at and updated_at and nothing else (AC-8, AC-65)', function () {
    $w = expWorld();
    $id = ExpenseSeed::category($w['operating'], ['code' => 'RENT']);
    $writer = app(ExpenseCategoryWriter::class);
    $before = ExpenseSeed::row('expense_categories', $id);

    expect($writer->softDelete($id, EXR_LATER))->toBe(1);

    $after = ExpenseSeed::row('expense_categories', $id);

    expect(exrDiff($after, $before))->toBe(['deleted_at' => EXR_LATER, 'updated_at' => EXR_LATER])
        ->and($writer->softDelete($id, '2026-12-01 00:00:00.000'))->toBe(0)
        ->and(ExpenseSeed::row('expense_categories', $id))->toBe($after);
});

// ------------------------------------------------------------------ the expense writer

/**
 * A fresh expense in the given status, on a world built once per test.
 *
 * @param  array<string, mixed>  $world
 */
function exrExpenseIn(array $world, string $status): string
{
    return ExpenseSeed::expense($world['category'], $world['branch'], $world['recorder'], ['status' => $status]);
}

/**
 * @return array{category: string, branch: string, recorder: string, approver: string, world: array<string, mixed>}
 */
function exrBase(): array
{
    $w = expWorld();

    return [
        'category' => ExpenseSeed::category($w['operating'], ['code' => 'RENT']),
        'branch' => $w['branch'],
        'recorder' => $w['recorder'],
        'approver' => $w['approver'],
        'world' => $w,
    ];
}

it('flips each status by compare-and-set: one row from its own status, none from any other, and only its own columns (AC-23, AC-26, AC-27, AC-37, AC-49, AC-65)', function () {
    $base = exrBase();
    $writer = app(ExpenseWriter::class);
    $actor = $base['approver'];

    $flips = [
        'approve' => [ExpenseStatus::Submitted, fn (string $id): int => $writer->approve($id, $actor, EXR_LATER), ['status' => 'approved', 'approved_by' => $actor, 'approved_at' => EXR_LATER, 'updated_at' => EXR_LATER]],
        'reject' => [ExpenseStatus::Submitted, fn (string $id): int => $writer->reject($id, $actor, 'Not needed', EXR_LATER), ['status' => 'rejected', 'rejected_by' => $actor, 'rejected_at' => EXR_LATER, 'rejected_reason' => 'Not needed', 'updated_at' => EXR_LATER]],
        'cancel from submitted' => [ExpenseStatus::Submitted, fn (string $id): int => $writer->cancel($id, ExpenseStatus::Submitted, $actor, 'Withdrawn', EXR_LATER), ['status' => 'cancelled', 'cancelled_by' => $actor, 'cancelled_at' => EXR_LATER, 'cancel_reason' => 'Withdrawn', 'updated_at' => EXR_LATER]],
        'cancel from approved' => [ExpenseStatus::Approved, fn (string $id): int => $writer->cancel($id, ExpenseStatus::Approved, $actor, 'Withdrawn', EXR_LATER), ['status' => 'cancelled', 'cancelled_by' => $actor, 'cancelled_at' => EXR_LATER, 'cancel_reason' => 'Withdrawn', 'updated_at' => EXR_LATER]],
        'mark paid' => [ExpenseStatus::Approved, fn (string $id): int => $writer->markPaid($id, EXR_LATER), ['status' => 'paid', 'posted_at' => EXR_LATER, 'updated_at' => EXR_LATER]],
        'mark reversed' => [ExpenseStatus::Paid, fn (string $id): int => $writer->markReversed($id, EXR_LATER), ['status' => 'reversed', 'updated_at' => EXR_LATER]],
    ];

    foreach ($flips as $name => [$from, $flip, $changed]) {
        foreach (ExpenseStatus::cases() as $status) {
            $id = exrExpenseIn($base, $status->value);
            $before = ExpenseSeed::row('expenses', $id);

            if ($status === $from) {
                expect($flip($id))->toBe(1, "{$name} from {$status->value}");

                $after = ExpenseSeed::row('expenses', $id);

                // Every column it does not own is byte-identical: only the named ones differ, and each to the named value.
                expect(exrDiff($after, $before))->toBe(exrSorted($changed), $name);
            } else {
                expect($flip($id))->toBe(0, "{$name} from {$status->value}")
                    ->and(ExpenseSeed::row('expenses', $id))->toBe($before, "{$name} from {$status->value}");
            }
        }
    }

    expect($writer->approve('01HZ00000000000000000000ZZ', $actor, EXR_LATER))->toBe(0);
});

it('refuses to cancel from a status that cannot be cancelled with a LogicException and sends no statement', function (ExpenseStatus $from) {
    $base = exrBase();
    $id = exrExpenseIn($base, $from->value);
    $writer = app(ExpenseWriter::class);

    [$statements, $thrown] = cashStatements(fn () => $writer->cancel($id, $from, $base['approver'], 'x', EXR_LATER));

    expect($thrown)->toBeInstanceOf(LogicException::class)->and($statements)->toBe([]);
})->with(['paid' => [ExpenseStatus::Paid], 'rejected' => [ExpenseStatus::Rejected], 'cancelled' => [ExpenseStatus::Cancelled], 'reversed' => [ExpenseStatus::Reversed]]);

it('inserts an expense and never touches another row of the table (AC-11)', function () {
    $base = exrBase();
    $keep = exrExpenseIn($base, 'approved');
    $before = ExpenseSeed::row('expenses', $keep);
    $writer = app(ExpenseWriter::class);

    $writer->insert([
        'id' => '01HZ00000000000000000000E1', 'category_id' => $base['category'], 'branch_id' => $base['branch'], 'expense_date' => '2026-03-10',
        'amount' => '25.5000', 'reference' => null, 'description' => 'd', 'status' => 'submitted', 'created_by' => $base['recorder'],
        'approved_by' => null, 'approved_at' => null, 'rejected_by' => null, 'rejected_at' => null, 'rejected_reason' => null,
        'cancelled_by' => null, 'cancelled_at' => null, 'cancel_reason' => null, 'posted_at' => null,
        'created_at' => FinanceSeed::NOW, 'updated_at' => FinanceSeed::NOW,
    ]);

    expect(FinanceSeed::connection()->table('expenses')->count())->toBe(2)
        ->and(ExpenseSeed::row('expenses', $keep))->toBe($before)
        ->and(Money::stored(ExpenseSeed::row('expenses', '01HZ00000000000000000000E1')['amount']))->toBe('25.5000');
});

// ------------------------------------------------------------------ the payment writer

it('flips a payment to cancelled only from paid, setting its reversal record and nothing else (AC-49, AC-65)', function () {
    $base = exrBase();
    $w = exrPaymentParents($base);
    $writer = app(ExpensePaymentWriter::class);
    $actor = $base['approver'];

    foreach (['paid', 'cancelled'] as $status) {
        $expense = exrExpenseIn($base, 'paid');
        $payment = ExpenseSeed::payment($expense, $w['fa'], ['status' => $status]);
        $before = ExpenseSeed::row('expense_payments', $payment);

        $changed = $writer->markReversed($payment, $w['entry'], '2026-03-20', 'Wrong account', $actor, EXR_LATER);

        if ($status === 'paid') {
            expect($changed)->toBe(1)
                ->and(exrDiff(ExpenseSeed::row('expense_payments', $payment), $before))->toBe(exrSorted([
                    'status' => 'cancelled', 'reversal_entry_id' => $w['entry'], 'reversal_date' => '2026-03-20',
                    'reversal_reason' => 'Wrong account', 'reversed_at' => EXR_LATER, 'reversed_by' => $actor, 'updated_at' => EXR_LATER,
                ]));
        } else {
            expect($changed)->toBe(0)->and(ExpenseSeed::row('expense_payments', $payment))->toBe($before);
        }
    }
});

/**
 * A financial account and a real journal entry for a payment row's foreign keys.
 *
 * @param  array<string, mixed>  $base
 * @return array{fa: string, entry: string}
 */
function exrPaymentParents(array $base): array
{
    $w = $base['world'];

    return [
        'fa' => CashSeed::financialAccount($w['cash'], ['code' => 'TILL']),
        'entry' => CashSeed::entry($w['periods'][3], '2026-03-20', [[$w['operating'], '1.0000', '0.0000'], [$w['cash'], '0.0000', '1.0000']]),
    ];
}

it('inserts a payment and refuses a second one for the same expense with a unique violation holding no bindings (AC-37, AC-64)', function () {
    $base = exrBase();
    $w = exrPaymentParents($base);
    $expense = exrExpenseIn($base, 'approved');
    $writer = app(ExpensePaymentWriter::class);
    $row = [
        'id' => '01HZ00000000000000000000F1', 'expense_id' => $expense, 'financial_account_id' => $w['fa'], 'payment_date' => '2026-03-15',
        'amount' => '25.0000', 'reference' => null, 'status' => 'paid', 'bank_transaction_id' => null, 'journal_entry_id' => null,
        'created_by' => null, 'reversal_entry_id' => null, 'reversal_date' => null, 'reversal_reason' => null, 'reversed_at' => null,
        'reversed_by' => null, 'created_at' => FinanceSeed::NOW, 'updated_at' => FinanceSeed::NOW,
    ];

    $writer->insert($row);

    $thrown = null;

    try {
        $writer->insert([...$row, 'id' => '01HZ00000000000000000000F2']);
    } catch (QueryException $caught) {
        $thrown = $caught;
    }

    expect($thrown)->toBeInstanceOf(UniqueConstraintViolationException::class)
        ->and($thrown?->getBindings())->toBe([])
        ->and(FinanceSeed::connection()->table('expense_payments')->count())->toBe(1);
});
