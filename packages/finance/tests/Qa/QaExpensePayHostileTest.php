<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Finance\FinancialAccounts;
use Flexipos\Finance\Cash\Money;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| QA T-046 - paying an expense (AC-32 to AC-47), written from the spec
|--------------------------------------------------------------------------
|
| Each account kind, the overdraft boundary with an equal and a one-unit-over
| amount and an account that may go negative, every status of the expense, the
| account's state, the period gate, replay and conflict of each payload field, and
| the order of the checks. Every refusal and replay asserts that nothing was
| written, through one snapshot of the expense tables, the movements, the journal
| and the audit count.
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

function qepBalance(string $financialAccountId): string
{
    return app(FinancialAccounts::class)->balance($financialAccountId);
}

// ------------------------------------------------------------------ AC-43: the overdraft boundary, for each kind of account

it('pays exactly the whole balance from a bank account, a till and a petty cash box, leaving 0.0000, and refuses one unit more with both figures (AC-43)', function (string $account, string $balance, string $over) {
    $x = qexWorld();
    $category = qexCategory($x);
    $exact = qexApproved($x, $category, $balance);
    $above = qexApproved($x, $category, $over);

    $before = qexSnapshot();
    [$outcome, $thrown] = qexTry(fn () => qexPay($x['payer'], qexPayBody($above, $x[$account])));

    expect($outcome)->toBe('insufficient_balance@financial_account_id')
        ->and(qexContext($thrown))->toBe(['balance' => $balance, 'amount' => $over])
        ->and(qexSnapshot())->toBe($before)
        ->and(qepBalance($x[$account]))->toBe($balance);

    $view = qexPay($x['payer'], qexPayBody($exact, $x[$account]));

    expect($view->status)->toBe('paid')
        ->and(qepBalance($x[$account]))->toBe('0.0000');

    // Empty now: any further payment is refused, however small, with the balance at zero.
    $more = qexApproved($x, $category, '0.0001');

    expect(qexContext(qexTry(fn () => qexPay($x['payer'], qexPayBody($more, $x[$account])))[1]))->toBe(['balance' => '0.0000', 'amount' => '0.0001']);
})->with([
    'bank account' => ['faBank', '100.0000', '100.0001'],
    'till' => ['faTill', '50.0000', '50.0001'],
    'petty cash box' => ['faPetty', '30.0000', '30.0001'],
]);

it('lets an account that may go negative pay more than its balance and reads no balance for it (AC-43)', function () {
    $x = qexWorld();
    $category = qexCategory($x);
    FinanceSeed::connection()->table('financial_accounts')->where('id', $x['faPetty'])->update(['allow_negative' => true]);
    $id = qexApproved($x, $category, '75.5');

    $view = qexPay($x['payer'], qexPayBody($id, $x['faPetty']));

    expect($view->status)->toBe('paid')
        ->and(qepBalance($x['faPetty']))->toBe('-45.5000');
});

it('checks a future-dated payment against the all-dates balance, and lets a payment dated before the expense stand (AC-43, spec S-5)', function () {
    $x = qexWorld();
    $category = qexCategory($x);

    // The bank holds 100 from January: a payment dated in June is checked against today's all-dates figure.
    $future = qexApproved($x, $category, '100.0001', '2026-03-10');
    expect(qexTry(fn () => qexPay($x['payer'], qexPayBody($future, $x['faBank'], ['payment_date' => '2026-06-01'])))[0])->toBe('insufficient_balance@financial_account_id');

    // A payment dated before the expense's own date is accepted.
    $early = qexApproved($x, $category, '10', '2026-03-10');
    $view = qexPay($x['payer'], qexPayBody($early, $x['faBank'], ['payment_date' => '2026-02-01']));

    expect($view->paymentDate)->toBe('2026-02-01')
        ->and($view->expenseDate)->toBe('2026-03-10')
        ->and(qepBalance($x['faBank']))->toBe('90.0000');
});

// ------------------------------------------------------------------ AC-34: every status

it('pays only an approved expense: every other status is refused invalid_expense_status with the status and allowed approved (AC-34)', function (string $status) {
    $x = qexWorld();
    $category = qexCategory($x);
    $id = qexInStatus($x, $category, $status)['expense'];
    $before = qexSnapshot();

    [$outcome, $thrown] = qexTry(fn () => qexPay($x['payer'], qexPayBody($id, $x['faBank'])));

    expect($outcome)->toBe('invalid_expense_status@expense_id')
        ->and(qexContext($thrown))->toBe(['status' => $status, 'allowed' => ['approved']])
        ->and(qexSnapshot())->toBe($before);
})->with(['submitted', 'rejected', 'paid', 'cancelled', 'reversed']);

it('refuses a second payment of the same expense under a new payment id, before and after a reversal, and an unknown or malformed expense (AC-34, AC-37, AC-40)', function () {
    $x = qexWorld();
    $category = qexCategory($x);
    $flow = qexInStatus($x, $category, 'reversed');
    $before = qexSnapshot();

    expect(qexContext(qexTry(fn () => qexPay($x['payer'], qexPayBody($flow['expense'], $x['faBank'])))[1])['status'])->toBe('reversed')
        ->and(qexTry(fn () => qexPay($x['payer'], qexPayBody(strtoupper((string) Str::ulid()), $x['faBank'])))[0])->toBe('expense_not_found@expense_id')
        ->and(qexTry(fn () => qexPay($x['payer'], qexPayBody('bad', $x['faBank'])))[0])->toBe('invalid_expense_id@expense_id')
        ->and(qexSnapshot())->toBe($before);
});

// ------------------------------------------------------------------ AC-35: the financial account

it('refuses an unknown, deleted or inactive financial account naming financial_account_id with the id, and judges the expense first and the balance after (AC-35, AC-33)', function () {
    $x = qexWorld();
    $category = qexCategory($x);
    $id = qexApproved($x, $category, '500');
    $unknown = strtoupper((string) Str::ulid());
    $off = $x['faPetty'];
    $gone = $x['faTill'];
    FinanceSeed::connection()->table('financial_accounts')->where('id', $off)->update(['is_active' => false]);
    FinanceSeed::connection()->table('financial_accounts')->where('id', $gone)->update(['deleted_at' => FinanceSeed::NOW]);
    $before = qexSnapshot();

    foreach ([[$unknown, 'financial_account_not_found'], [$off, 'financial_account_inactive'], [$gone, 'financial_account_not_live']] as [$account, $reason]) {
        // The amount is 500 and no account holds it: the account's state is judged before the balance.
        [$outcome, $thrown] = qexTry(fn () => qexPay($x['payer'], qexPayBody($id, $account)));

        expect($outcome)->toBe($reason.'@financial_account_id')
            ->and(qexContext($thrown))->toBe(['financial_account_id' => $account]);
    }

    expect(qexSnapshot())->toBe($before);

    // The expense's status is judged before the account's state.
    $submitted = qexRecord($x['recorder'], qexRecordBody($x, $category))->expenseId;
    expect(qexTry(fn () => qexPay($x['payer'], qexPayBody($submitted, $unknown)))[0])->toBe('invalid_expense_status@expense_id')
        // An unknown expense is judged before the account.
        ->and(qexTry(fn () => qexPay($x['payer'], qexPayBody(strtoupper((string) Str::ulid()), $unknown)))[0])->toBe('expense_not_found@expense_id');
});

it('accepts any of the three account kinds, whatever the branches: a company-wide account pays a branch\'s expense and a branch account another branch\'s (AC-35, D-21)', function () {
    $x = qexWorld();
    $category = qexCategory($x);

    // The till belongs to the first branch; the expense is in the second.
    $second = qexRecord($x['recorder'], qexRecordBody($x, $category, ['branch_id' => $x['branch2'], 'amount' => '10']))->expenseId;
    qexApprove($x['approver'], $second);
    qexPay($x['payer'], qexPayBody($second, $x['faTill']));

    $third = qexRecord($x['recorder'], qexRecordBody($x, $category, ['branch_id' => $x['branch2'], 'amount' => '10']))->expenseId;
    qexApprove($x['approver'], $third);
    qexPay($x['payer'], qexPayBody($third, $x['faBank']));

    $lines = FinanceSeed::connection()->table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.entry_id')
        ->where('journal_entries.source_type', 'expense_payment')->orderBy('journal_entries.created_at')->orderBy('journal_entries.number')->orderBy('journal_lines.line_no')
        ->get(['journal_lines.line_no', 'journal_lines.branch_id', 'journal_lines.debit', 'journal_lines.credit']);

    // Line 1 carries the expense's branch; line 2 the account's own branch, none for a company-wide account.
    expect(array_map(static fn (object $l): array => [(int) $l->line_no, $l->branch_id], $lines->all()))->toBe([
        [1, $x['branch2']], [2, $x['branch']],
        [1, $x['branch2']], [2, null],
    ]);
});

// ------------------------------------------------------------------ AC-38: the period gate

it('returns the period gate refusal unchanged, writing nothing and leaving the expense approved: closed, soft-closed without the key, no period (AC-38)', function () {
    $x = qexWorld();
    $category = qexCategory($x);
    $id = qexApproved($x, $category, '10');
    $before = qexSnapshot();

    FinanceSeed::connection()->table('fiscal_periods')->where('id', $x['periods'][3])->update(['status' => 'closed']);
    foreach ([$x['payer'], $x['payerAdj']] as $actor) {
        expect(qexTry(fn () => qexPay($actor, qexPayBody($id, $x['faBank'])))[0])->toStartWith('period_closed@');
    }

    FinanceSeed::connection()->table('fiscal_periods')->where('id', $x['periods'][3])->update(['status' => 'soft_closed']);
    expect(qexTry(fn () => qexPay($x['payer'], qexPayBody($id, $x['faBank'])))[0])->toStartWith('period_soft_closed@');

    expect(qexTry(fn () => qexPay($x['payer'], qexPayBody($id, $x['faBank'], ['payment_date' => '2031-01-15'])))[0])->toStartWith('no_fiscal_period@')
        ->and(qexSnapshot())->toBe($before);

    // The expense key never grants a period permission, but the adjustment key does: the soft-closed period accepts it.
    expect(qexPay($x['payerAdj'], qexPayBody($id, $x['faBank']))->status)->toBe('paid');
});

// ------------------------------------------------------------------ AC-39, AC-40: replay and conflict

it('answers a replay with the stored payment after the period closed, the account was deactivated or the payment was reversed, writing nothing (AC-39, AC-40)', function () {
    $x = qexWorld();
    $category = qexCategory($x);
    $id = qexApproved($x, $category, '10');
    $body = qexPayBody($id, $x['faBank'], ['reference' => 'CHQ-1']);
    $first = qexPay($x['payer'], $body);
    $before = qexSnapshot();

    expect($first->replayed)->toBeFalse();

    $again = fn () => qexPay($x['payer'], [...$body, 'expense_payment_id' => strtolower($body['expense_payment_id']), 'reference' => '  CHQ-1 ']);
    $replay = $again();

    expect($replay->replayed)->toBeTrue()
        ->and([...$replay->toArray(), 'replayed' => false])->toBe($first->toArray())
        ->and(qexSnapshot())->toBe($before);

    FinanceSeed::connection()->table('fiscal_periods')->where('id', $x['periods'][3])->update(['status' => 'closed']);
    FinanceSeed::connection()->table('financial_accounts')->where('id', $x['faBank'])->update(['is_active' => false]);
    $before = qexSnapshot();

    expect($again()->replayed)->toBeTrue()
        ->and(qexSnapshot())->toBe($before);

    // Reverse it (the account and the period are reopened for the reversal), then replay the original request.
    FinanceSeed::connection()->table('fiscal_periods')->where('id', $x['periods'][3])->update(['status' => 'open']);
    FinanceSeed::connection()->table('financial_accounts')->where('id', $x['faBank'])->update(['is_active' => true]);
    qexReverse($x['reverser'], ['expense_payment_id' => $body['expense_payment_id'], 'reversal_date' => '2026-03-20', 'reason' => 'wrong bill']);
    $before = qexSnapshot();

    $cancelled = $again();
    expect($cancelled->replayed)->toBeTrue()
        ->and($cancelled->paymentStatus)->toBe('cancelled')
        ->and($cancelled->status)->toBe('reversed')
        ->and(qexSnapshot())->toBe($before)
        // Money never moves a second time: a new payment id for the reversed expense is refused.
        ->and(qexTry(fn () => qexPay($x['payer'], qexPayBody($id, $x['faBank'])))[0])->toBe('invalid_expense_status@expense_id');
});

it('refuses the same payment id with any one field different as idempotency_conflict naming expense_payment_id, and never answers it for another expense (AC-39)', function () {
    $x = qexWorld();
    $category = qexCategory($x);
    $a = qexApproved($x, $category, '10');
    $b = qexApproved($x, $category, '10');
    $body = qexPayBody($a, $x['faBank'], ['reference' => 'CHQ-1']);
    qexPay($x['payer'], $body);
    $before = qexSnapshot();

    foreach ([
        'expense' => ['expense_id' => $b],
        'account' => ['financial_account_id' => $x['faTill']],
        'date' => ['payment_date' => '2026-03-16'],
        'reference' => ['reference' => 'CHQ-2'],
        'reference dropped' => ['reference' => null],
    ] as $label => $over) {
        [$outcome, $thrown] = qexTry(fn () => qexPay($x['payer'], [...$body, ...$over]));

        expect($outcome)->toBe('idempotency_conflict@expense_payment_id', $label)
            ->and(qexContext($thrown))->toBe(['expense_payment_id' => $body['expense_payment_id']], $label);
    }

    expect(qexSnapshot())->toBe($before);

    // A blank reference and no reference are one payload.
    $c = qexApproved($x, $category, '10');
    $blank = qexPayBody($c, $x['faBank'], ['reference' => '   ']);
    qexPay($x['payer'], $blank);

    expect(qexPay($x['payer'], [...$blank, 'reference' => null])->replayed)->toBeTrue();
});

// ------------------------------------------------------------------ AC-32, AC-33: the body

it('refuses a body with an amount, a method, a description, a branch or any other key, naming all of them, before any state is read (AC-32)', function () {
    $x = qexWorld();
    $category = qexCategory($x);
    $id = qexApproved($x, $category, '10');
    $before = qexSnapshot();

    $keys = ['amount', 'method', 'description', 'branch_id', 'payer_id', 'status', 'journal_entry_id', 'bank_transaction_id', 'currency'];
    $extra = array_fill_keys($keys, 'x');

    [$outcome, $thrown] = qexTry(fn () => qexPay($x['payer'], [...qexPayBody('bad', 'bad'), ...$extra]));

    expect($outcome)->toBe('unknown_field@amount')
        ->and(qexContext($thrown)['fields'])->toBe($keys);

    foreach ($keys as $key) {
        expect(qexTry(fn () => qexPay($x['payer'], qexPayBody($id, $x['faBank'], [$key => '10'])))[0])->toBe('unknown_field@'.$key, $key);
    }

    expect(qexSnapshot())->toBe($before);
});

it('reports the first failing check of a payment: key, actor, unknown keys, payment id, expense id, account shape, date, reference, then state (AC-33)', function () {
    $x = qexWorld();
    $category = qexCategory($x);
    $id = qexApproved($x, $category, '10');
    $good = qexPayBody($id, $x['faBank'], ['reference' => 'ok']);
    $bad = ['extra' => 1, 'expense_payment_id' => 'bad', 'expense_id' => 'bad', 'financial_account_id' => 'bad', 'payment_date' => '2026-02-30', 'reference' => str_repeat('r', 101)];
    $expected = ['extra' => 'unknown_field@extra', 'expense_payment_id' => 'invalid_expense_payment_id@expense_payment_id', 'expense_id' => 'invalid_expense_id@expense_id', 'financial_account_id' => 'validation@financial_account_id', 'payment_date' => 'invalid_date@payment_date', 'reference' => 'validation@reference'];

    $body = $bad;

    foreach ($expected as $field => $reason) {
        expect(qexTry(fn () => qexPay($x['payer'], $body))[0])->toBe($reason, 'while '.$field.' is the first bad field');

        if ($field === 'extra') {
            unset($body['extra']);
        } else {
            $body[$field] = $good[$field];
        }
    }

    // Absent and null ids and dates, and a financial account that is not a string.
    foreach ([
        ['expense_payment_id', null, 'invalid_expense_payment_id@expense_payment_id'],
        ['expense_id', null, 'invalid_expense_id@expense_id'],
        ['financial_account_id', null, 'validation@financial_account_id'],
        ['financial_account_id', 5, 'validation@financial_account_id'],
        ['payment_date', null, 'invalid_date@payment_date'],
        ['payment_date', '2026-1-1', 'invalid_date@payment_date'],
        ['payment_date', '2026-03-15 10:00:00', 'invalid_date@payment_date'],
        ['reference', 5, 'validation@reference'],
        ['reference', "a\tb", 'validation@reference'],
    ] as [$field, $value, $reason]) {
        expect(qexTry(fn () => qexPay($x['payer'], [...$good, $field => $value]))[0])->toBe($reason, $field.' '.json_encode($value));
    }

    foreach (['expense_payment_id', 'expense_id', 'financial_account_id', 'payment_date'] as $field) {
        $absent = $good;
        unset($absent[$field]);

        expect(qexTry(fn () => qexPay($x['payer'], $absent))[0])->toBe($expected[$field], 'absent '.$field);
    }

    // The payment date is never defaulted to today and no fiscal period is needed for the shape checks.
    expect(qexSnapshot()['payments'])->toBe([]);
});

// ------------------------------------------------------------------ the ledger accounts at payment time

it('returns the chart or posting refusal unchanged when the category\'s account or the financial account\'s ledger account has since become unusable, leaving the expense approved (AC-35, AC-38)', function () {
    $x = qexWorld();
    $category = qexCategory($x);
    $id = qexApproved($x, $category, '10');
    $before = qexSnapshot();
    $connection = FinanceSeed::connection();

    foreach ([
        ['accounts', $x['operating'], ['is_active' => false]],
        ['accounts', $x['bank'], ['is_active' => false]],
        ['accounts', $x['operating'], ['deleted_at' => FinanceSeed::NOW]],
        ['accounts', $x['bank'], ['is_postable' => false]],
    ] as [$table, $row, $change]) {
        $original = (array) $connection->table($table)->where('id', $row)->first();
        $connection->table($table)->where('id', $row)->update($change);
        $before = qexSnapshot();

        [$outcome] = qexTry(fn () => qexPay($x['payer'], qexPayBody($id, $x['faBank'])));

        expect($outcome)->toStartWith('account_', json_encode($change))
            ->and(qexSnapshot())->toBe($before);

        $connection->table($table)->where('id', $row)->update(array_intersect_key($original, $change));
    }

    expect(qexPay($x['payer'], qexPayBody($id, $x['faBank']))->status)->toBe('paid');
});

it('posts the whole amount of the expense whatever its size, in the entry, the movement and the payment, never a request amount (AC-36, AC-37)', function () {
    $x = qexWorld();
    $category = qexCategory($x, 'RENT');
    FinanceSeed::connection()->table('financial_accounts')->where('id', $x['faBank'])->update(['allow_negative' => true]);

    foreach (['0.0001', '33.3333', '12345.6789'] as $amount) {
        $id = qexApproved($x, $category, $amount);
        $view = qexPay($x['payer'], qexPayBody($id, $x['faBank']));

        $entry = FinanceSeed::connection()->table('journal_entries')->where('id', $view->journalEntryId)->first();
        $movement = FinanceSeed::connection()->table('bank_transactions')->where('id', $view->bankTransactionId)->first();

        expect($view->amount)->toBe($amount)
            ->and(Money::stored($entry->total_debit))->toBe($amount)
            ->and(Money::stored($entry->total_credit))->toBe($amount)
            ->and(Money::stored($movement->amount))->toBe('-'.$amount)
            ->and($entry->description)->toBe('Expense payment RENT')
            ->and($movement->description)->toBe('Expense payment RENT')
            ->and($movement->status)->toBe('pending')
            ->and($movement->type)->toBe('expense_payment');
    }
});

it('moves the balance of the account and the expense account by exactly the amount, and a reversal returns it (AC-46, AC-49)', function () {
    $x = qexWorld();
    $category = qexCategory($x);
    $id = qexApproved($x, $category, '37.25');
    $accounts = app(FinancialAccounts::class);
    $paymentId = strtoupper((string) Str::ulid());

    qexPay($x['payer'], qexPayBody($id, $x['faTill'], ['expense_payment_id' => $paymentId]));

    expect($accounts->balance($x['faTill']))->toBe('12.7500')
        ->and($accounts->balance($x['faBank']))->toBe('100.0000')
        ->and($accounts->balance($x['faPetty']))->toBe('30.0000');

    qexReverse($x['reverser'], ['expense_payment_id' => $paymentId, 'reversal_date' => '2026-03-16', 'reason' => 'wrong']);

    expect($accounts->balance($x['faTill']))->toBe('50.0000');
});
