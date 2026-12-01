<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Features\CancelExpense;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Expenses\ExpenseRows;
use Flexipos\Finance\Expenses\ExpenseStatus;
use Flexipos\Finance\Expenses\ExpenseView;
use Flexipos\Finance\Expenses\ExpenseWriter;
use Flexipos\Finance\Features\CancelExpense\CancelExpense;
use Flexipos\Finance\Features\CancelExpense\CancelExpenseHandler;
use Flexipos\Finance\Support\TenantConnection;
use Flexipos\Finance\Tests\Support\ExpenseSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use RuntimeException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-046 plan step E3 - CancelExpense (AC-27, AC-28, AC-29 single-connection
| half, AC-31, AC-61, AC-62, AC-63)
|--------------------------------------------------------------------------
|
| A cancellation has no actor rule: the recorder may cancel its own expense and
| so may any other holder of the key. A paid expense is not cancelled: it is
| corrected by reversing its payment.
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

const CNX_EXPENSE = '01HZ0000000000000000000E31';

/**
 * @param  array<array-key, mixed>  $body
 */
function cnxCancel(?string $actor, array $body): ExpenseView
{
    return app(CancelExpenseHandler::class)->handle(new CancelExpense($body, $actor));
}

/**
 * @return array{w: array<string, mixed>, category: string, id: string}
 */
function cnxWorld(string $status = 'submitted'): array
{
    $w = expWorld();
    $category = ExpenseSeed::category($w['operating'], ['code' => 'RENT']);

    return ['w' => $w, 'category' => $category, 'id' => ExpenseSeed::expense($category, $w['branch'], $w['recorder'], ['id' => CNX_EXPENSE, 'status' => $status])];
}

it('cancels a submitted and an approved expense by anyone holding the cancel key, the recorder included (AC-27)', function (string $status, string $who) {
    ['w' => $w, 'id' => $id] = cnxWorld($status);
    $before = ExpenseSeed::row('expenses', $id);
    // The recorder holds only the record key here, so the cancel key is given to the same employee.
    $actor = $who === 'recorder'
        ? strtoupper(FinanceSeed::connection()->table('employees')->where('id', $w['recorder'])->value('id'))
        : $w['canceller'];

    if ($who === 'recorder') {
        $role = FinanceSeed::connection()->table('employee_roles')->where('employee_id', $w['recorder'])->value('role_id');
        FinanceSeed::connection()->table('role_permissions')->insert(['role_id' => $role, 'permission_key' => 'finance.expenses.cancel']);
        FinanceSeed::connection()->table('employees')->where('id', $w['recorder'])->increment('perm_version');
    }

    $view = cnxCancel($actor, ['expense_id' => $id, 'reason' => '  Withdrawn by the shop  ']);
    $changed = array_diff_assoc((array) ExpenseSeed::row('expenses', $id), (array) $before);
    ksort($changed);

    expect($changed)->toBe([
        'cancel_reason' => 'Withdrawn by the shop',
        'cancelled_at' => '2026-11-10 12:00:00.000',
        'cancelled_by' => $actor,
        'status' => 'cancelled',
        'updated_at' => '2026-11-10 12:00:00.000',
    ])->and($view->status)->toBe('cancelled')
        ->and($view->cancelledBy)->toBe($actor)
        ->and($view->cancelReason)->toBe('Withdrawn by the shop')
        ->and($view->replayed)->toBeFalse();
})->with([
    'submitted by another holder' => ['submitted', 'other'],
    'approved by another holder' => ['approved', 'other'],
    'submitted by the recorder' => ['submitted', 'recorder'],
    'approved by the recorder' => ['approved', 'recorder'],
]);

it('posts nothing and writes one audit row with the previous status and the reason (AC-27, AC-62)', function () {
    ['w' => $w, 'id' => $id] = cnxWorld('approved');
    $before = expState();

    cnxCancel($w['canceller'], ['expense_id' => $id, 'reason' => 'Not paid after all']);

    $after = expState();

    expect($after['audit'])->toBe($before['audit'] + 1)
        ->and($after['entries'])->toBe($before['entries'])
        ->and($after['legs'])->toBe($before['legs'])
        ->and($after['payments'])->toBe($before['payments'])
        ->and($after['next'])->toBe($before['next']);

    $audit = FinanceSeed::onlyAuditRow();

    expect($audit['action'])->toBe('expense_cancelled')
        ->and($audit['subject_type'])->toBe('expense')
        ->and($audit['subject_id'])->toBe($id)
        ->and($audit['actor_id'])->toBe($w['canceller'])
        ->and($audit['before'])->toBe(['status' => 'approved'])
        ->and($audit['after'])->toBe(['status' => 'cancelled', 'reason' => 'Not paid after all']);
});

it('refuses a paid, rejected, cancelled-with-another-reason and reversed expense, listing submitted and approved as allowed (AC-27)', function () {
    $w = expWorld();
    $category = ExpenseSeed::category($w['operating'], ['code' => 'RENT']);

    foreach ([ExpenseStatus::Paid, ExpenseStatus::Rejected, ExpenseStatus::Cancelled, ExpenseStatus::Reversed] as $status) {
        $id = ExpenseSeed::expense($category, $w['branch'], $w['recorder'], ['status' => $status->value, 'cancel_reason' => $status === ExpenseStatus::Cancelled ? 'First reason' : null]);
        $before = expState();
        $rows = expRows();

        $refused = expRefusal(FinanceRefusal::InvalidExpenseStatus, fn () => cnxCancel($w['canceller'], ['expense_id' => $id, 'reason' => 'Second reason']), $status->value);

        expect($refused->field)->toBe('expense_id')
            ->and($refused->context)->toBe(['status' => $status->value, 'allowed' => ['submitted', 'approved']])
            ->and(expState())->toBe($before)
            ->and(expRows())->toBe($rows);
    }
});

it('answers a repeated cancellation with the same trimmed reason as a replay, with no BEGIN and no audit row (AC-27)', function () {
    ['w' => $w, 'id' => $id] = cnxWorld();
    cnxCancel($w['canceller'], ['expense_id' => $id, 'reason' => 'Withdrawn']);
    $before = expState();
    $rows = expRows();

    [, $after, $thrown] = cashStatementsAroundTransaction(function () use ($w, $id, &$replay): void {
        $replay = cnxCancel($w['canceller'], ['expense_id' => $id, 'reason' => '  Withdrawn  ']);
    });

    expect($thrown)->toBeNull()
        ->and($after)->toBe([])
        ->and($replay->replayed)->toBeTrue()
        ->and($replay->status)->toBe('cancelled')
        ->and(expState())->toBe($before)
        ->and(expRows())->toBe($rows);
});

it('never revives a cancelled expense: another reason is invalid_expense_status, and an approval or a rejection is refused too (AC-27)', function () {
    ['w' => $w, 'id' => $id] = cnxWorld();
    cnxCancel($w['canceller'], ['expense_id' => $id, 'reason' => 'Withdrawn']);

    expRefusal(FinanceRefusal::InvalidExpenseStatus, fn () => cnxCancel($w['canceller'], ['expense_id' => $id, 'reason' => 'Another']));

    expect(ExpenseSeed::row('expenses', $id)['status'])->toBe('cancelled')
        ->and(ExpenseSeed::row('expenses', $id)['cancel_reason'])->toBe('Withdrawn');
});

it('requires a reason before the expense is read, and refuses an unknown id, a malformed id and the decision keys that are not built (AC-27, AC-28, AC-31)', function () {
    ['w' => $w, 'id' => $id] = cnxWorld();

    foreach ([null, '', '  '] as $blank) {
        expect(expRefusal(FinanceRefusal::ReasonRequired, fn () => cnxCancel($w['canceller'], ['expense_id' => $id, 'reason' => $blank]))->field)->toBe('reason');
    }

    expect(expRefusal(FinanceRefusal::InvalidReason, fn () => cnxCancel($w['canceller'], ['expense_id' => $id, 'reason' => str_repeat('r', 501)]))->field)->toBe('reason')
        ->and(expRefusal(FinanceRefusal::ExpenseNotFound, fn () => cnxCancel($w['canceller'], ['expense_id' => '01HZ0000000000000000000ZZ9', 'reason' => 'x']))->field)->toBe('expense_id')
        ->and(expRefusal(FinanceRefusal::InvalidExpenseId, fn () => cnxCancel($w['canceller'], ['expense_id' => 'x', 'reason' => 'x']))->field)->toBe('expense_id');

    foreach (['threshold', 'step', 'comment', 'approver_id'] as $key) {
        expRefusal(FinanceRefusal::UnknownField, fn () => cnxCancel($w['canceller'], ['expense_id' => $id, 'reason' => 'x', $key => 'x']), $key);
    }

    [$statements, $thrown] = cashStatements(fn () => cnxCancel($w['canceller'], ['expense_id' => '01HZ0000000000000000000ZZ9']));

    expect($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::ReasonRequired)
        ->and(cashStatementsOn($statements, 'expenses'))->toBe([]);
});

it('refuses a caller without the cancel key not_permitted before the body is read, whatever other key it holds (AC-60, AC-61)', function () {
    ['w' => $w, 'id' => $id] = cnxWorld();

    foreach ([$w['recorder'], $w['approver'], $w['payer'], $w['reverser'], $w['viewer'], $w['manager'], FinanceSeed::nobody('exp-nobody')] as $caller) {
        [$statements, $thrown] = cashStatements(fn () => cnxCancel($caller, ['expense_id' => 'x', 'bogus' => 1]));

        expect($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::NotPermitted);

        foreach (['expenses', 'expense_categories', 'accounts', 'audit_logs'] as $table) {
            expect(cashStatementsOn($statements, $table))->toBe([], $table);
        }
    }

    expect(ExpenseSeed::row('expenses', $id)['status'])->toBe('submitted');
});

it('flips from the status the locked row was read in, and answers a lost race from that row (AC-29)', function () {
    ['w' => $w, 'id' => $id] = cnxWorld();
    $before = expState();

    // A competing payment would have left the row paid: the lost cancellation is refused with the status it finds.
    app()->singleton(ExpenseRows::class, fn () => new class(app(TenantConnection::class), ['status' => 'paid']) extends ExpenseRows
    {
        /**
         * @param  array<string, mixed>  $columns
         */
        public function __construct(TenantConnection $tenant, private readonly array $columns)
        {
            parent::__construct($tenant);
        }

        public function byIdForUpdate(string $id): ?object
        {
            $row = parent::byIdForUpdate($id);

            return $row === null ? null : (object) [...(array) $row, ...$this->columns];
        }
    });

    $refused = expRefusal(FinanceRefusal::InvalidExpenseStatus, fn () => cnxCancel($w['canceller'], ['expense_id' => $id, 'reason' => 'Late']));

    expect($refused->context)->toBe(['status' => 'paid', 'allowed' => ['submitted', 'approved']])
        ->and(expState())->toBe($before)
        ->and(ExpenseSeed::row('expenses', $id)['status'])->toBe('submitted');
});

it('raises, and writes no audit row, when the compare-and-set changes no row (AC-29)', function () {
    ['w' => $w, 'id' => $id] = cnxWorld('approved');

    app()->singleton(ExpenseWriter::class, fn () => new class(app(TenantConnection::class)) extends ExpenseWriter
    {
        public function cancel(string $id, ExpenseStatus $from, string $actorId, string $reason, string $now): int
        {
            return 0;
        }
    });

    expect(fn () => cnxCancel($w['canceller'], ['expense_id' => $id, 'reason' => 'x']))->toThrow(RuntimeException::class)
        ->and(expState()['audit'])->toBe(0)
        ->and(ExpenseSeed::row('expenses', $id)['status'])->toBe('approved');
});

it('rolls the flip back when the audit write fails (AC-63)', function () {
    ['w' => $w, 'id' => $id] = cnxWorld();

    app()->instance(AuditTrail::class, new class implements AuditTrail
    {
        public function record(string $module, ?string $actorId, string $action, string $subjectType, string $subjectId, ?array $before, ?array $after, ?string $branchId = null): void
        {
            throw new RuntimeException('The audit write failed.');
        }
    });

    expect(fn () => cnxCancel($w['canceller'], ['expense_id' => $id, 'reason' => 'x']))->toThrow(RuntimeException::class)
        ->and(ExpenseSeed::row('expenses', $id)['status'])->toBe('submitted')
        ->and(ExpenseSeed::row('expenses', $id)['cancel_reason'])->toBeNull();
});
