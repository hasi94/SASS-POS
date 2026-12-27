<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Finance\Expenses\ExpensePaymentRows;
use Flexipos\Finance\Expenses\ExpenseRows;
use Flexipos\Finance\Support\TenantConnection;
use Flexipos\Finance\Tests\Support\ExpenseSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| QA T-046 - a request that lost a race, through stand-in seams (AC-20, AC-29,
| AC-39, AC-41)
|--------------------------------------------------------------------------
|
| The stand-in has no second connection, so a race is staged by a rows class whose
| plain read of the first look answers what a loser saw before the winner committed.
| The winner's rows are committed beforehand. What the loser must then do is the
| spec's: answer the winner's expense as a replay or a conflict, never refuse for a
| state the winner changed, and never write.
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

/** Payment rows whose first `$blind` look-ups by id answer "none", as a loser's did before the winner committed. */
final class QsmBlindPayments extends ExpensePaymentRows
{
    public int $lookups = 0;

    public function __construct(TenantConnection $tenant, private readonly int $blind)
    {
        parent::__construct($tenant);
    }

    public function byIdUnlocked(string $id): ?object
    {
        $this->lookups++;

        return $this->lookups <= $this->blind ? null : parent::byIdUnlocked($id);
    }
}

/**
 * Expense rows whose first plain look-up by id answers a stale row: either none (a recording loser) or the row as it was
 * before the winner's decision (a decision loser). Every later read is the real one.
 */
final class QsmStaleExpenses extends ExpenseRows
{
    public int $lookups = 0;

    public function __construct(TenantConnection $tenant, private readonly ?string $staleStatus, private readonly bool $none)
    {
        parent::__construct($tenant);
    }

    public function byIdUnlocked(string $id): ?object
    {
        $this->lookups++;

        if ($this->lookups > 1) {
            return parent::byIdUnlocked($id);
        }

        if ($this->none) {
            return null;
        }

        $row = parent::byIdUnlocked($id);

        if ($row !== null && $this->staleStatus !== null) {
            $row->status = $this->staleStatus;
        }

        return $row;
    }
}

/** Expense rows whose locked read still shows the expense `approved`, as the loser saw it before the winner's payment committed. */
final class QsmStaleApprovedLock extends ExpenseRows
{
    public function byIdForUpdate(string $id): ?object
    {
        $row = parent::byIdForUpdate($id);

        if ($row !== null) {
            $row->status = 'approved';
        }

        return $row;
    }
}

// ------------------------------------------------------------------ AC-41: payment, the second look

it('answers a payment that lost a same-id race from the second look as a replay, even for the account\'s whole balance on an account that may not go negative, and as a conflict for another payload (AC-41)', function () {
    $x = qexWorld();
    $category = qexCategory($x);
    $id = qexApproved($x, $category, '100');
    $body = qexPayBody($id, $x['faBank'], ['reference' => 'CHQ-1']);
    $winner = qexPay($x['payer'], $body);
    $before = qexSnapshot();

    // The bank account now holds 0.0000 and the expense is paid: a loser that judged the state would be refused for both.
    $blind = new QsmBlindPayments(app(TenantConnection::class), 1);
    app()->singleton(ExpensePaymentRows::class, fn () => $blind);

    $loser = qexPay($x['payer'], $body);

    expect($blind->lookups)->toBe(2)
        ->and($loser->replayed)->toBeTrue()
        ->and([...$loser->toArray(), 'replayed' => false])->toBe($winner->toArray())
        ->and(qexSnapshot())->toBe($before);

    $blind = new QsmBlindPayments(app(TenantConnection::class), 1);
    app()->singleton(ExpensePaymentRows::class, fn () => $blind);

    expect(qexTry(fn () => qexPay($x['payer'], [...$body, 'reference' => 'CHQ-2']))[0])->toBe('idempotency_conflict@expense_payment_id')
        ->and(qexSnapshot())->toBe($before);
});

it('answers the winner before judging the status, the account or the balance, when the locked read of the loser still shows the expense approved and the account is empty (AC-41, AC-43)', function () {
    $x = qexWorld();
    $category = qexCategory($x);
    $id = qexApproved($x, $category, '100');
    $body = qexPayBody($id, $x['faBank'], ['reference' => 'CHQ-1']);
    $winner = qexPay($x['payer'], $body);
    $before = qexSnapshot();

    // The account holds 0.0000, may not go negative, and the loser sees an approved expense: only the second look, made before
    // the status and the balance are judged, can answer it.
    FinanceSeed::connection()->table('financial_accounts')->where('id', $x['faBank'])->update(['is_active' => false]);
    $blind = new QsmBlindPayments(app(TenantConnection::class), 1);
    app()->singleton(ExpensePaymentRows::class, fn () => $blind);
    app()->singleton(ExpenseRows::class, fn () => new QsmStaleApprovedLock(app(TenantConnection::class)));

    $loser = qexPay($x['payer'], $body);

    expect($loser->replayed)->toBeTrue()
        ->and([...$loser->toArray(), 'replayed' => false])->toBe($winner->toArray())
        ->and(qexSnapshot())->toBe($before);

    $blind = new QsmBlindPayments(app(TenantConnection::class), 1);
    app()->singleton(ExpensePaymentRows::class, fn () => $blind);

    expect(qexTry(fn () => qexPay($x['payer'], [...$body, 'payment_date' => '2026-03-16']))[0])->toBe('idempotency_conflict@expense_payment_id');
});

it('refuses a second payment of the same expense under another payment id for its status, even when its first look missed (AC-41)', function () {
    $x = qexWorld();
    $category = qexCategory($x);
    $id = qexApproved($x, $category, '10');
    qexPay($x['payer'], qexPayBody($id, $x['faBank']));
    $before = qexSnapshot();

    $blind = new QsmBlindPayments(app(TenantConnection::class), 5);
    app()->singleton(ExpensePaymentRows::class, fn () => $blind);

    [$outcome, $thrown] = qexTry(fn () => qexPay($x['payer'], qexPayBody($id, $x['faBank'])));

    expect($outcome)->toBe('invalid_expense_status@expense_id')
        ->and(qexContext($thrown))->toBe(['status' => 'paid', 'allowed' => ['approved']])
        ->and(qexSnapshot())->toBe($before);
});

// ------------------------------------------------------------------ AC-22: recording, the second look

it('answers a recording that lost a same-id race as a replay, though the category was deactivated after the winner, and as a conflict for another payload (AC-22, AC-20)', function () {
    $x = qexWorld();
    $category = qexCategory($x);
    $body = qexRecordBody($x, $category);
    $winner = qexRecord($x['recorder'], $body);
    FinanceSeed::connection()->table('expense_categories')->where('id', $category)->update(['is_active' => false]);
    $before = qexSnapshot();

    app()->singleton(ExpenseRows::class, fn () => new QsmStaleExpenses(app(TenantConnection::class), null, true));
    $loser = qexRecord($x['recorder'], $body);

    expect($loser->replayed)->toBeTrue()
        ->and([...$loser->toArray(), 'replayed' => false])->toBe($winner->toArray())
        ->and(qexSnapshot())->toBe($before);

    app()->singleton(ExpenseRows::class, fn () => new QsmStaleExpenses(app(TenantConnection::class), null, true));

    expect(qexTry(fn () => qexRecord($x['recorder'], [...$body, 'amount' => '26']))[0])->toBe('idempotency_conflict@expense_id')
        ->and(qexSnapshot())->toBe($before);
});

// ------------------------------------------------------------------ AC-29: decisions

it('judges the locked row again: an approval, rejection or cancellation whose first look saw a submitted expense answers what the winner left (AC-29, AC-31)', function (string $operation, string $winner, string $expected) {
    $x = qexWorld();
    $category = qexCategory($x);
    $id = qexRecord($x['recorder'], qexRecordBody($x, $category))->expenseId;

    // The winner decided first; the loser's look-up before the lock still shows `submitted`.
    match ($winner) {
        'approved' => qexApprove($x['approver'], $id),
        'rejected' => qexReject($x['approver'], $id, 'no'),
        'cancelled' => qexCancel($x['canceller'], $id, 'no'),
        'paid' => (function () use ($x, $id): void {
            qexApprove($x['approver'], $id);
            qexPay($x['payer'], qexPayBody($id, $x['faBank']));
        })(),
        default => throw new \InvalidArgumentException("Unknown winner [{$winner}]."),
    };

    $before = qexSnapshot();

    app()->singleton(ExpenseRows::class, fn () => new QsmStaleExpenses(app(TenantConnection::class), $operation === 'cancel' && $winner === 'paid' ? 'approved' : 'submitted', false));

    [$outcome] = qexTry(fn () => match ($operation) {
        'approve' => qexApprove($x['approver2'], $id),
        'reject' => qexReject($x['approver2'], $id, 'no'),
        default => qexCancel($x['canceller'], $id, 'no'),
    });

    expect($outcome)->toBe($expected)
        ->and(qexSnapshot())->toBe($before);
})->with([
    'approve after an approval is the same decision' => ['approve', 'approved', 'ok'],
    'approve after a rejection' => ['approve', 'rejected', 'invalid_expense_status@expense_id'],
    'approve after a cancellation' => ['approve', 'cancelled', 'invalid_expense_status@expense_id'],
    'reject after an approval' => ['reject', 'approved', 'invalid_expense_status@expense_id'],
    'reject after the same rejection' => ['reject', 'rejected', 'ok'],
    'cancel after the same cancellation' => ['cancel', 'cancelled', 'ok'],
    'cancel after a rejection' => ['cancel', 'rejected', 'invalid_expense_status@expense_id'],
    'cancel racing a payment' => ['cancel', 'paid', 'invalid_expense_status@expense_id'],
]);

it('lets a cancellation that read `approved` and found the row cancelled under the lock answer the winner, and never flips a row it did not read in that status (AC-29)', function () {
    $x = qexWorld();
    $category = qexCategory($x);
    $id = qexApproved($x, $category, '10');

    qexCancel($x['canceller'], $id, 'duplicate');
    app()->singleton(ExpenseRows::class, fn () => new QsmStaleExpenses(app(TenantConnection::class), 'approved', false));

    $before = qexSnapshot();
    $view = qexCancel($x['canceller'], $id, 'duplicate');

    expect($view->replayed)->toBeTrue()
        ->and($view->status)->toBe('cancelled')
        ->and(qexSnapshot())->toBe($before)
        ->and(ExpenseSeed::row('expenses', $id)['cancel_reason'])->toBe('duplicate');
});

/** Payment rows whose first look-up by id answers the payment as it was before the winner's reversal: `paid`. */
final class QsmStalePaymentStatus extends ExpensePaymentRows
{
    public int $lookups = 0;

    public function byIdUnlocked(string $id): ?object
    {
        $this->lookups++;
        $row = parent::byIdUnlocked($id);

        if ($this->lookups === 1 && $row !== null) {
            $row->status = 'paid';
        }

        return $row;
    }
}

// ------------------------------------------------------------------ AC-48, AC-53: reversal, the lost race

it('answers a reversal that lost a race as a replay when it repeats the winner\'s date and reason, and as already_reversed otherwise, never writing (AC-48, AC-50, AC-53)', function () {
    $x = qexWorld();
    $category = qexCategory($x);
    $id = qexApproved($x, $category, '10');
    $payment = strtoupper((string) Str::ulid());
    qexPay($x['payer'], qexPayBody($id, $x['faBank'], ['expense_payment_id' => $payment]));
    $winner = qexReverse($x['reverser'], ['expense_payment_id' => $payment, 'reversal_date' => '2026-03-20', 'reason' => 'mistake']);
    $before = qexSnapshot();

    // The loser's look-up before the lock still shows the payment paid; under its locks it is cancelled.
    app()->singleton(ExpensePaymentRows::class, fn () => new QsmStalePaymentStatus(app(TenantConnection::class)));
    $loser = qexReverse($x['reverser'], ['expense_payment_id' => $payment, 'reversal_date' => '2026-03-20', 'reason' => 'mistake']);

    expect($loser->replayed)->toBeTrue()
        ->and([...$loser->toArray(), 'replayed' => false])->toBe($winner->toArray())
        ->and(qexSnapshot())->toBe($before);

    app()->singleton(ExpensePaymentRows::class, fn () => new QsmStalePaymentStatus(app(TenantConnection::class)));

    foreach ([['reversal_date' => '2026-03-21', 'reason' => 'mistake'], ['reversal_date' => '2026-03-20', 'reason' => 'other']] as $over) {
        app()->singleton(ExpensePaymentRows::class, fn () => new QsmStalePaymentStatus(app(TenantConnection::class)));

        expect(qexTry(fn () => qexReverse($x['reverser'], ['expense_payment_id' => $payment, ...$over]))[0])->toBe('already_reversed@expense_payment_id');
    }

    expect(qexSnapshot())->toBe($before);
});
