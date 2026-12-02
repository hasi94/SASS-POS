<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Tests\Support\ExpenseSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| QA T-046 - recording an expense (AC-11 to AC-22), written from the spec
|--------------------------------------------------------------------------
|
| Amount shapes, dates, branches, categories, unknown keys, the order of the
| checks and idempotency by id with each field differing. Every refusal asserts
| that nothing was written (the three expense tables, the movement table, the
| journal and the audit count), through one snapshot.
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

it('records one submitted expense whole, posts nothing and writes one audit row without the description (AC-11, AC-30, AC-62)', function () {
    $x = qexWorld();
    $category = qexCategory($x, 'RENT');
    $before = qexSnapshot();

    $view = qexRecord($x['recorder'], qexRecordBody($x, $category, [
        'expense_id' => strtolower('01HZ0000000000000000000E21'),
        'amount' => '12.5',
        'reference' => '  INV-77  ',
        'description' => '  SENTINEL private description  ',
    ]));
    $after = qexSnapshot();

    expect($view->toArray())->toBe([
        'expense_id' => '01HZ0000000000000000000E21',
        'category_id' => $category,
        'category_code' => 'RENT',
        'branch_id' => $x['branch'],
        'expense_date' => '2026-03-10',
        'amount' => '12.5000',
        'reference' => 'INV-77',
        'description' => 'SENTINEL private description',
        'status' => 'submitted',
        'recorded_by' => $x['recorder'],
        'recorded_at' => $view->recordedAt,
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

    $row = ExpenseSeed::row('expenses', '01HZ0000000000000000000E21');
    expect($row['status'])->toBe('submitted')
        ->and($row['created_by'])->toBe($x['recorder'])
        ->and((float) $row['amount'])->toBe(12.5)
        ->and($row['created_at'])->toBe($row['updated_at'])
        ->and($row['approved_by'])->toBeNull()
        ->and($row['posted_at'])->toBeNull();

    // Nothing posted: no entry, no line, no movement, no payment, no number consumed.
    expect($after['entries'])->toBe($before['entries'])
        ->and($after['lines'])->toBe($before['lines'])
        ->and($after['movements'])->toBe($before['movements'])
        ->and($after['payments'])->toBe($before['payments'])
        ->and($after['next'])->toBe($before['next'])
        ->and($after['audit'])->toBe($before['audit'] + 1);

    $audit = qexAudit();
    $row = $audit[array_key_last($audit)];

    expect($row['action'])->toBe('expense_recorded')
        ->and($row['subject_type'])->toBe('expense')
        ->and($row['subject_id'])->toBe('01HZ0000000000000000000E21')
        ->and($row['actor_id'])->toBe($x['recorder'])
        ->and($row['after'])->toBe(['category_id' => $category, 'branch_id' => $x['branch'], 'expense_date' => '2026-03-10', 'amount' => '12.5000', 'reference' => 'INV-77'])
        ->and(json_encode($row))->not->toContain('SENTINEL');
});

// ------------------------------------------------------------------ AC-16: the amount

it('takes only a decimal string of at most four places and fourteen integer digits, positive, refusing the rest invalid_amount or amount_not_positive (AC-16)', function (mixed $amount, string $expected) {
    $x = qexWorld();
    $category = qexCategory($x);
    $before = qexSnapshot();

    [$outcome] = qexTry(fn () => qexRecord($x['recorder'], qexRecordBody($x, $category, ['amount' => $amount])));

    if ($expected === 'ok') {
        expect($outcome)->toBe('ok');

        return;
    }

    expect($outcome)->toBe($expected)
        ->and(qexSnapshot())->toBe($before);
})->with([
    'one unit' => ['1', 'ok'],
    'four places' => ['0.0001', 'ok'],
    'trailing zeros' => ['12.5000', 'ok'],
    'fourteen integer digits' => ['12345678901234', 'ok'],
    'fifteen integer digits' => ['123456789012345', 'invalid_amount@amount'],
    'float' => [12.5, 'invalid_amount@amount'],
    'whole float' => [5.0, 'invalid_amount@amount'],
    'integer' => [5, 'invalid_amount@amount'],
    'zero integer' => [0, 'invalid_amount@amount'],
    'null' => [null, 'invalid_amount@amount'],
    'boolean' => [true, 'invalid_amount@amount'],
    'array' => [['5'], 'invalid_amount@amount'],
    'empty' => ['', 'invalid_amount@amount'],
    'negative' => ['-1', 'invalid_amount@amount'],
    'negative zero' => ['-0', 'invalid_amount@amount'],
    'plus sign' => ['+5', 'invalid_amount@amount'],
    'exponent' => ['1e3', 'invalid_amount@amount'],
    'upper exponent' => ['1E3', 'invalid_amount@amount'],
    'thousands separator' => ['1,000.00', 'invalid_amount@amount'],
    'comma decimal' => ['1,5', 'invalid_amount@amount'],
    'leading space' => [' 5', 'invalid_amount@amount'],
    'trailing space' => ['5 ', 'invalid_amount@amount'],
    'trailing newline' => ["5\n", 'invalid_amount@amount'],
    'leading dot' => ['.5', 'invalid_amount@amount'],
    'trailing dot' => ['5.', 'invalid_amount@amount'],
    'five places' => ['1.00001', 'invalid_amount@amount'],
    'five places of zero' => ['0.00000', 'invalid_amount@amount'],
    'leading zero' => ['01', 'invalid_amount@amount'],
    'two zeros' => ['00', 'invalid_amount@amount'],
    'hex' => ['0x10', 'invalid_amount@amount'],
    'letters' => ['abc', 'invalid_amount@amount'],
    'arabic-indic digit' => ['٣', 'invalid_amount@amount'],
    'full-width digit' => ['５', 'invalid_amount@amount'],
    'null byte' => ["5\0", 'invalid_amount@amount'],
    'zero' => ['0', 'amount_not_positive@amount'],
    'zero one place' => ['0.0', 'amount_not_positive@amount'],
    'zero four places' => ['0.0000', 'amount_not_positive@amount'],
]);

it('judges a zero amount before the reference and the description, and an amount shape before a zero (AC-16, AC-19)', function () {
    $x = qexWorld();
    $category = qexCategory($x);

    expect(qexTry(fn () => qexRecord($x['recorder'], qexRecordBody($x, $category, ['amount' => '0', 'reference' => str_repeat('r', 101), 'description' => ''])))[0])->toBe('amount_not_positive@amount')
        ->and(qexTry(fn () => qexRecord($x['recorder'], qexRecordBody($x, $category, ['amount' => '0.00000', 'description' => ''])))[0])->toBe('invalid_amount@amount')
        ->and(qexTry(fn () => qexRecord($x['recorder'], qexRecordBody($x, $category, ['reference' => str_repeat('r', 101), 'description' => ''])))[0])->toBe('validation@reference');
});

it('keeps an amount exactly: it is stored and returned as a four-place string, never a float (AC-16)', function () {
    $x = qexWorld();
    $category = qexCategory($x);

    foreach (['0.0001' => '0.0001', '0.1' => '0.1000', '33.3333' => '33.3333', '123456789.1234' => '123456789.1234', '7' => '7.0000'] as $in => $out) {
        $view = qexRecord($x['recorder'], qexRecordBody($x, $category, ['amount' => (string) $in]));

        expect($view->amount)->toBe($out)
            ->and(qexTry(fn () => qexRecord($x['recorder'], qexRecordBody($x, $category, ['expense_id' => $view->expenseId, 'amount' => (string) $in])))[1])->toBeNull();
    }
});

// ------------------------------------------------------------------ AC-15: the date

it('takes a real strict Y-m-d, never defaults to today, and consults no fiscal period (AC-15)', function (mixed $date, bool $accepted) {
    $x = qexWorld();
    $category = qexCategory($x);
    $before = qexSnapshot();
    $body = qexRecordBody($x, $category, ['expense_date' => $date]);

    if ($date === '__absent__') {
        unset($body['expense_date']);
    }

    [$outcome] = qexTry(fn () => qexRecord($x['recorder'], $body));

    if ($accepted) {
        expect($outcome)->toBe('ok');

        return;
    }

    expect($outcome)->toBe('invalid_date@expense_date')
        ->and(qexSnapshot())->toBe($before);
})->with([
    'a leap day' => ['2024-02-29', true],
    'a far future date outside every fiscal period' => ['2099-12-31', true],
    'a far past date outside every fiscal period' => ['1999-01-01', true],
    'the 30th of February' => ['2026-02-30', false],
    'a non-leap 29th of February' => ['2025-02-29', false],
    'unpadded' => ['2026-1-1', false],
    'a date-time' => ['2026-01-01 10:00:00', false],
    'an ISO date-time' => ['2026-01-01T00:00:00', false],
    'compact' => ['20260101', false],
    'month 13' => ['2026-13-01', false],
    'month 0' => ['2026-00-10', false],
    'zero date' => ['0000-00-00', false],
    'leading space' => [' 2026-01-01', false],
    'trailing newline' => ["2026-01-01\n", false],
    'slashes' => ['2026/01/01', false],
    'empty' => ['', false],
    'null' => [null, false],
    'absent' => ['__absent__', false],
    'integer' => [20260101, false],
    'array' => [['2026-01-01'], false],
]);

// ------------------------------------------------------------------ AC-14: the branch

it('requires a branch: absent or null is validation, a non-ULID invalid_branch, an unknown or deleted one unknown_reference, an inactive one is accepted (AC-14)', function () {
    $x = qexWorld();
    $category = qexCategory($x);
    $inactive = strtoupper(AccessSeed::branch(false));
    $deleted = strtoupper(AccessSeed::branch());
    FinanceSeed::connection()->table('branches')->where('id', $deleted)->update(['deleted_at' => FinanceSeed::NOW]);
    $before = qexSnapshot();

    $cases = [
        'null' => [['branch_id' => null], 'validation@branch_id'],
        'not a ULID' => [['branch_id' => 'abc'], 'invalid_branch@branch_id'],
        'integer' => [['branch_id' => 5], 'invalid_branch@branch_id'],
        'empty string' => [['branch_id' => ''], 'invalid_branch@branch_id'],
        'trailing newline' => [['branch_id' => $x['branch']."\n"], 'invalid_branch@branch_id'],
        'array' => [['branch_id' => [$x['branch']]], 'invalid_branch@branch_id'],
        'unknown' => [['branch_id' => strtoupper((string) Str::ulid())], 'unknown_reference@branch_id'],
        'soft-deleted' => [['branch_id' => $deleted], 'unknown_reference@branch_id'],
    ];

    foreach ($cases as $label => [$over, $expected]) {
        expect(qexTry(fn () => qexRecord($x['recorder'], qexRecordBody($x, $category, $over)))[0])->toBe($expected, $label);
    }

    $absent = qexRecordBody($x, $category);
    unset($absent['branch_id']);

    expect(qexTry(fn () => qexRecord($x['recorder'], $absent))[0])->toBe('validation@branch_id')
        ->and(qexSnapshot())->toBe($before);

    // An inactive branch is live, and a lower-case id is folded.
    expect(qexRecord($x['recorder'], qexRecordBody($x, $category, ['branch_id' => $inactive]))->branchId)->toBe($inactive)
        ->and(qexRecord($x['recorder'], qexRecordBody($x, $category, ['branch_id' => strtolower($x['branch2'])]))->branchId)->toBe($x['branch2']);
});

// ------------------------------------------------------------------ AC-13: the category

it('refuses a missing, malformed, unknown, deleted or inactive category, each naming category_id, and a lower-case id is folded (AC-13)', function () {
    $x = qexWorld();
    $live = qexCategory($x, 'LIVE');
    $gone = qexCategory($x, 'GONE', ['deleted_at' => FinanceSeed::NOW]);
    $off = qexCategory($x, 'OFF', ['is_active' => false]);
    $before = qexSnapshot();

    $cases = [
        'null' => [null, 'validation@category_id'],
        'malformed' => ['abc', 'validation@category_id'],
        'integer' => [7, 'validation@category_id'],
        'trailing newline' => [$live."\n", 'validation@category_id'],
        'unknown' => [strtoupper((string) Str::ulid()), 'expense_category_not_found@category_id'],
        'deleted' => [$gone, 'expense_category_not_live@category_id'],
        'inactive' => [$off, 'expense_category_inactive@category_id'],
    ];

    foreach ($cases as $label => [$id, $expected]) {
        [$outcome, $thrown] = qexTry(fn () => qexRecord($x['recorder'], qexRecordBody($x, $live, ['category_id' => $id])));

        expect($outcome)->toBe($expected, $label);

        if (str_starts_with($expected, 'expense_category_')) {
            expect(qexContext($thrown))->toBe(['category_id' => $id], $label);
        }
    }

    expect(qexSnapshot())->toBe($before)
        ->and(qexRecord($x['recorder'], qexRecordBody($x, $live, ['category_id' => strtolower($live)]))->categoryId)->toBe($live);
});

// ------------------------------------------------------------------ AC-12: the expense id

it('refuses an absent, null or malformed expense_id invalid_expense_id, on record and on every operation naming an expense (AC-12)', function () {
    $x = qexWorld();
    $category = qexCategory($x);
    $before = qexSnapshot();

    foreach ([null, '', 'abc', 5, ['x'], strtoupper((string) Str::ulid())."\n", str_repeat('A', 27)] as $bad) {
        $label = json_encode($bad);

        expect(qexTry(fn () => qexRecord($x['recorder'], qexRecordBody($x, $category, ['expense_id' => $bad])))[0])->toBe('invalid_expense_id@expense_id', 'record '.$label)
            ->and(qexTry(fn () => qexApprove($x['approver'], $bad))[0])->toBe('invalid_expense_id@expense_id', 'approve '.$label)
            ->and(qexTry(fn () => qexReject($x['approver'], $bad))[0])->toBe('invalid_expense_id@expense_id', 'reject '.$label)
            ->and(qexTry(fn () => qexCancel($x['canceller'], $bad))[0])->toBe('invalid_expense_id@expense_id', 'cancel '.$label);
    }

    $absent = qexRecordBody($x, $category);
    unset($absent['expense_id']);

    expect(qexTry(fn () => qexRecord($x['recorder'], $absent))[0])->toBe('invalid_expense_id@expense_id')
        ->and(qexSnapshot())->toBe($before);
});

// ------------------------------------------------------------------ AC-17: text

it('trims the reference and description, stores a blank reference as null, and refuses over-length or control text validation (AC-17)', function () {
    $x = qexWorld();
    $category = qexCategory($x);

    $view = qexRecord($x['recorder'], qexRecordBody($x, $category, ['reference' => "  \u{00A0} ", 'description' => ' d ']));
    expect($view->reference)->toBeNull()
        ->and($view->description)->toBe('d');

    expect(qexRecord($x['recorder'], qexRecordBody($x, $category, ['reference' => null]))->reference)->toBeNull()
        ->and(qexRecord($x['recorder'], qexRecordBody($x, $category, ['reference' => str_repeat('é', 100), 'description' => str_repeat('é', 500)]))->reference)->toBe(str_repeat('é', 100));

    $before = qexSnapshot();

    foreach ([
        [['reference' => str_repeat('é', 101)], 'validation@reference'],
        [['reference' => "a\tb"], 'validation@reference'],
        [['reference' => 5], 'validation@reference'],
        [['reference' => ['x']], 'validation@reference'],
        [['reference' => "a\xff"], 'validation@reference'],
        [['description' => str_repeat('é', 501)], 'validation@description'],
        [['description' => ''], 'validation@description'],
        [['description' => " \t "], 'validation@description'],
        [['description' => null], 'validation@description'],
        [['description' => 5], 'validation@description'],
        [['description' => "line\nbreak"], 'validation@description'],
    ] as [$over, $expected]) {
        expect(qexTry(fn () => qexRecord($x['recorder'], qexRecordBody($x, $category, $over)))[0])->toBe($expected, json_encode($over));
    }

    $absent = qexRecordBody($x, $category);
    unset($absent['description']);

    expect(qexTry(fn () => qexRecord($x['recorder'], $absent))[0])->toBe('validation@description')
        ->and(qexSnapshot())->toBe($before);
});

// ------------------------------------------------------------------ AC-18: unknown keys

it('refuses every key a record does not define, naming all of them, whether or not other fields are wrong (AC-18)', function () {
    $x = qexWorld();
    $category = qexCategory($x);
    $keys = ['id', 'number', 'status', 'recorded_by', 'approved_by', 'account_id', 'journal_entry_id', 'tax_group_id', 'tax_amount', 'total', 'currency', 'exchange_rate', 'supplier_id', 'employee_id', 'customer_id', 'is_billable', 'items', 'lines', 'attachments', 'receipt', 'payment_account_id'];
    $before = qexSnapshot();

    $body = ['expense_id' => 'bad', 'amount' => 'bad'];

    foreach ($keys as $key) {
        $body[$key] = ['x'];
    }

    [$outcome, $thrown] = qexTry(fn () => qexRecord($x['recorder'], $body));

    expect($outcome)->toBe('unknown_field@id')
        ->and(qexContext($thrown)['fields'])->toBe($keys)
        ->and(qexSnapshot())->toBe($before);

    foreach ($keys as $key) {
        expect(qexTry(fn () => qexRecord($x['recorder'], qexRecordBody($x, $category, [$key => 'x'])))[0])->toBe('unknown_field@'.$key, $key);
    }
});

it('reports the first failing check of a record in the spec order: key, actor, unknown keys, id, category shape, branch, date, amount, reference, description (AC-19)', function () {
    $x = qexWorld();
    $category = qexCategory($x);
    $all = ['extra' => 1, 'expense_id' => 'bad', 'category_id' => 'bad', 'branch_id' => null, 'expense_date' => 'bad', 'amount' => '0', 'reference' => str_repeat('r', 101), 'description' => ''];
    $fixed = ['expense_id' => strtoupper((string) Str::ulid()), 'category_id' => $category, 'branch_id' => $x['branch'], 'expense_date' => '2026-03-10', 'amount' => '5', 'reference' => 'ok', 'description' => 'ok'];
    $expected = ['extra' => 'unknown_field@extra', 'expense_id' => 'invalid_expense_id@expense_id', 'category_id' => 'validation@category_id', 'branch_id' => 'validation@branch_id', 'expense_date' => 'invalid_date@expense_date', 'amount' => 'amount_not_positive@amount', 'reference' => 'validation@reference', 'description' => 'validation@description'];

    $body = $all;

    foreach ($expected as $field => $reason) {
        expect(qexTry(fn () => qexRecord($x['recorder'], $body))[0])->toBe($reason, 'while '.$field.' is the first bad field');

        if ($field === 'extra') {
            unset($body['extra']);
        } else {
            $body[$field] = $fixed[$field];
        }
    }

    // The key is judged before everything: a caller holding only another key is refused whatever the body.
    expect(qexTry(fn () => qexRecord($x['approver'], $all))[0])->toBe('not_permitted@-')
        ->and(qexTry(fn () => qexRecord(null, $all))[0])->toBe('not_permitted@-')
        ->and(qexTry(fn () => qexRecord('not-a-ulid', $all))[0])->toBe('not_permitted@-')
        ->and(qexTry(fn () => qexRecord(strtoupper((string) Str::ulid()), $all))[0])->toBe('not_permitted@-');

    // Shape errors come before the category's state: a malformed branch beats an inactive category.
    $off = qexCategory($x, 'OFF', ['is_active' => false]);
    expect(qexTry(fn () => qexRecord($x['recorder'], qexRecordBody($x, $off, ['branch_id' => 'bad'])))[0])->toBe('invalid_branch@branch_id')
        // And the category's state comes before the branch's existence.
        ->and(qexTry(fn () => qexRecord($x['recorder'], qexRecordBody($x, $off, ['branch_id' => strtoupper((string) Str::ulid())])))[0])->toBe('expense_category_inactive@category_id');
});

// ------------------------------------------------------------------ AC-20, AC-21: idempotency by id

it('answers the same id and payload as a replay in its present state, and refuses every single-field difference idempotency_conflict (AC-20, AC-21)', function () {
    $x = qexWorld();
    $category = qexCategory($x, 'RENT');
    $category2 = qexCategory($x, 'FUEL');
    $body = qexRecordBody($x, $category, ['reference' => 'INV-1']);
    $first = qexRecord($x['recorder'], $body);

    // Same content in other spellings is the same payload.
    $replay = qexRecord($x['recorder'], [...$body, 'expense_id' => strtolower($body['expense_id']), 'amount' => '25.0000', 'reference' => ' INV-1 ', 'description' => '  '.$body['description'].' ']);
    expect($replay->replayed)->toBeTrue()
        ->and([...$replay->toArray(), 'replayed' => false])->toBe($first->toArray());

    $before = qexSnapshot();

    foreach ([
        'category' => ['category_id' => $category2],
        'branch' => ['branch_id' => $x['branch2']],
        'date' => ['expense_date' => '2026-03-11'],
        'amount' => ['amount' => '25.0001'],
        'reference' => ['reference' => 'INV-2'],
        'reference dropped' => ['reference' => null],
        'description' => ['description' => 'Something else'],
    ] as $label => $over) {
        [$outcome, $thrown] = qexTry(fn () => qexRecord($x['recorder'], [...$body, ...$over]));

        expect($outcome)->toBe('idempotency_conflict@expense_id', $label)
            ->and(qexContext($thrown))->toBe(['expense_id' => $body['expense_id']], $label);
    }

    expect(qexSnapshot())->toBe($before);

    // Another actor replaying with the key is answered too; the actor is not compared.
    expect(qexRecord($x['recorderApprover'], $body)->replayed)->toBeTrue()
        // Without the key: not_permitted before the look-up.
        ->and(qexTry(fn () => qexRecord($x['viewer'], $body))[0])->toBe('not_permitted@-')
        ->and(qexTry(fn () => qexRecord($x['viewer'], [...$body, 'amount' => '9']))[0])->toBe('not_permitted@-');
});

it('still answers the replay after the category was deactivated or deleted and the branch removed, and with the expense in whatever status it reached (AC-20)', function () {
    $x = qexWorld();
    $category = qexCategory($x, 'RENT');
    $branch = strtoupper(AccessSeed::branch());
    $body = qexRecordBody($x, $category, ['branch_id' => $branch]);
    qexRecord($x['recorder'], $body);

    FinanceSeed::connection()->table('expense_categories')->where('id', $category)->update(['is_active' => false]);
    expect(qexRecord($x['recorder'], $body)->replayed)->toBeTrue();

    FinanceSeed::connection()->table('expense_categories')->where('id', $category)->update(['deleted_at' => FinanceSeed::NOW]);
    FinanceSeed::connection()->table('branches')->where('id', $branch)->update(['deleted_at' => FinanceSeed::NOW]);
    expect(qexRecord($x['recorder'], $body)->replayed)->toBeTrue();

    qexApprove($x['approver'], $body['expense_id']);
    $view = qexRecord($x['recorder'], $body);

    expect($view->replayed)->toBeTrue()
        ->and($view->status)->toBe('approved')
        ->and($view->approvedBy)->toBe($x['approver']);
});

it('makes two expenses of two requests of equal content under different ids, and never de-duplicates by content (AC-21)', function () {
    $x = qexWorld();
    $category = qexCategory($x);
    $one = qexRecordBody($x, $category);
    $two = [...$one, 'expense_id' => strtoupper((string) Str::ulid())];

    expect(qexRecord($x['recorder'], $one)->replayed)->toBeFalse()
        ->and(qexRecord($x['recorder'], $two)->replayed)->toBeFalse()
        ->and(FinanceSeed::connection()->table('expenses')->count())->toBe(2);
});

it('answers a record whose id exists as another expense of another category the same way: by its own payload (AC-21)', function () {
    $x = qexWorld();
    $category = qexCategory($x);
    $other = qexCategory($x, 'OTHER');
    $a = qexRecord($x['recorder'], qexRecordBody($x, $category));

    expect(qexTry(fn () => qexRecord($x['recorder'], qexRecordBody($x, $other, ['expense_id' => $a->expenseId])))[0])->toBe('idempotency_conflict@expense_id');
});
