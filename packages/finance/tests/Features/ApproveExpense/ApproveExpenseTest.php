<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Features\ApproveExpense;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Expenses\ExpenseRows;
use Flexipos\Finance\Expenses\ExpenseStatus;
use Flexipos\Finance\Expenses\ExpenseView;
use Flexipos\Finance\Expenses\ExpenseWriter;
use Flexipos\Finance\Features\ApproveExpense\ApproveExpense;
use Flexipos\Finance\Features\ApproveExpense\ApproveExpenseHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Support\TenantConnection;
use Flexipos\Finance\Tests\Support\ExpenseSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use RuntimeException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-046 plan step E2 - ApproveExpense (AC-23, AC-24, AC-25, AC-28, AC-29
| single-connection half, AC-30, AC-31, AC-61, AC-62, AC-63)
|--------------------------------------------------------------------------
|
| The handler owns the transaction: every call is made outside one. Nothing is
| posted by an approval. The race half of AC-29 is `[ENGINE]`; the stand-in's
| half is the seam: an `ExpenseRows` whose locked read answers the row as it
| would be after a competing decision.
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

const APX_EXPENSE = '01HZ0000000000000000000E11';

/**
 * @param  array<array-key, mixed>  $body
 */
function apxApprove(?string $actor, array $body): ExpenseView
{
    return app(ApproveExpenseHandler::class)->handle(new ApproveExpense($body, $actor));
}

/**
 * A world and one expense, recorded by the recorder, in the given status.
 *
 * @return array{w: array<string, mixed>, category: string, id: string}
 */
function apxWorld(string $status = 'submitted'): array
{
    $w = expWorld();
    $category = ExpenseSeed::category($w['operating'], ['code' => 'RENT']);

    return ['w' => $w, 'category' => $category, 'id' => ExpenseSeed::expense($category, $w['branch'], $w['recorder'], ['id' => APX_EXPENSE, 'status' => $status])];
}

it('approves a submitted expense by compare-and-set: the status, the approver and the time, every other column untouched (AC-23)', function () {
    ['w' => $w, 'id' => $id] = apxWorld();
    $before = ExpenseSeed::row('expenses', $id);

    $view = apxApprove($w['approver'], ['expense_id' => $id]);
    $after = ExpenseSeed::row('expenses', $id);

    $changed = array_diff_assoc((array) $after, (array) $before);
    ksort($changed);

    expect($changed)->toBe([
        'approved_at' => '2026-11-10 12:00:00.000',
        'approved_by' => $w['approver'],
        'status' => 'approved',
        'updated_at' => '2026-11-10 12:00:00.000',
    ])->and($view->status)->toBe('approved')
        ->and($view->approvedBy)->toBe($w['approver'])
        ->and($view->approvedAt)->toBe('2026-11-10 12:00:00.000')
        ->and($view->recordedBy)->toBe($w['recorder'])
        ->and($view->replayed)->toBeFalse();
});

it('posts nothing: no entry, no movement, no payment, no number, one audit row with the exact after (AC-23, AC-30, AC-62)', function () {
    ['w' => $w, 'id' => $id] = apxWorld();
    $before = expState();

    apxApprove($w['approver'], ['expense_id' => $id]);

    $after = expState();

    expect($after['audit'])->toBe($before['audit'] + 1)
        ->and($after['entries'])->toBe($before['entries'])
        ->and($after['lines'])->toBe($before['lines'])
        ->and($after['legs'])->toBe($before['legs'])
        ->and($after['payments'])->toBe($before['payments'])
        ->and($after['expenses'])->toBe($before['expenses'])
        ->and($after['next'])->toBe($before['next']);

    $audit = FinanceSeed::onlyAuditRow();

    expect($audit['module'])->toBe('finance')
        ->and($audit['action'])->toBe('expense_approved')
        ->and($audit['subject_type'])->toBe('expense')
        ->and($audit['subject_id'])->toBe($id)
        ->and($audit['actor_id'])->toBe($w['approver'])
        ->and($audit['after'])->toBe(['status' => 'approved']);
});

it('refuses the recorder, with the approve key held, on every status, before the replay and the status (AC-24)', function () {
    $w = expWorld();
    $both = strtoupper(FinanceSeed::actor('exp-both', FinancePermissions::EXPENSES_RECORD, FinancePermissions::EXPENSES_APPROVE));
    $category = ExpenseSeed::category($w['operating'], ['code' => 'RENT']);

    foreach (ExpenseStatus::cases() as $status) {
        $id = ExpenseSeed::expense($category, $w['branch'], $both, ['status' => $status->value]);
        $before = expState();
        $rows = expRows();

        $refused = expRefusal(FinanceRefusal::SelfApprovalNotAllowed, fn () => apxApprove($both, ['expense_id' => $id]), $status->value);

        expect($refused->field)->toBe('expense_id')
            ->and(expState())->toBe($before)
            ->and(expRows())->toBe($rows);
    }

    // The admin holds every key and did not record these: it is not refused.
    $other = ExpenseSeed::expense($category, $w['branch'], $both);

    expect(apxApprove($w['actor'], ['expense_id' => $other])->status)->toBe('approved');
});

it('answers an approval of an approved expense as a replay, writing nothing, no BEGIN and no audit row (AC-25)', function () {
    ['w' => $w, 'id' => $id] = apxWorld();
    apxApprove($w['approver'], ['expense_id' => $id]);
    $before = expState();
    $rows = expRows();

    [, $after, $thrown] = cashStatementsAroundTransaction(function () use ($w, $id, &$replay): void {
        $replay = apxApprove($w['approver'], ['expense_id' => $id]);
    });

    expect($thrown)->toBeNull()
        ->and($after)->toBe([])
        ->and($replay->replayed)->toBeTrue()
        ->and($replay->status)->toBe('approved')
        ->and(expState())->toBe($before)
        ->and(expRows())->toBe($rows);

    // A different approver repeats the same decision: the same replay.
    expect(apxApprove($w['actor'], ['expense_id' => $id])->replayed)->toBeTrue();
});

it('refuses every other status invalid_expense_status with the status and the allowed list, writing nothing (AC-25)', function () {
    $w = expWorld();
    $category = ExpenseSeed::category($w['operating'], ['code' => 'RENT']);

    foreach ([ExpenseStatus::Rejected, ExpenseStatus::Paid, ExpenseStatus::Cancelled, ExpenseStatus::Reversed] as $status) {
        $id = ExpenseSeed::expense($category, $w['branch'], $w['recorder'], ['status' => $status->value]);
        $before = expState();
        $rows = expRows();

        $refused = expRefusal(FinanceRefusal::InvalidExpenseStatus, fn () => apxApprove($w['approver'], ['expense_id' => $id]), $status->value);

        expect($refused->field)->toBe('expense_id')
            ->and($refused->context)->toBe(['status' => $status->value, 'allowed' => ['submitted']])
            ->and(expState())->toBe($before)
            ->and(expRows())->toBe($rows);
    }
});

it('refuses an unknown id expense_not_found and a malformed one invalid_expense_id, and a body with any other key unknown_field (AC-12, AC-28)', function () {
    ['w' => $w, 'id' => $id] = apxWorld();

    expect(expRefusal(FinanceRefusal::ExpenseNotFound, fn () => apxApprove($w['approver'], ['expense_id' => '01HZ0000000000000000000ZZ9']))->field)->toBe('expense_id');

    foreach ([null, 'x', 7, "{$id}\n"] as $bad) {
        expect(expRefusal(FinanceRefusal::InvalidExpenseId, fn () => apxApprove($w['approver'], ['expense_id' => $bad]))->field)->toBe('expense_id');
    }

    foreach (['reason', 'threshold', 'step', 'comment', 'approver_id', 'status'] as $key) {
        $refused = expRefusal(FinanceRefusal::UnknownField, fn () => apxApprove($w['approver'], ['expense_id' => $id, $key => 'x']), $key);

        expect($refused->context['fields'] ?? null)->toBe([$key]);
    }
});

it('judges the key first, then the body, then the expense: the order of AC-31', function () {
    ['w' => $w, 'id' => $id] = apxWorld();

    // A caller without the key is refused on the key whatever the body and whatever the expense.
    foreach ([$w['recorder'], $w['viewer'], $w['payer'], FinanceSeed::nobody('exp-nobody')] as $caller) {
        [$statements, $thrown] = cashStatements(fn () => apxApprove($caller, ['expense_id' => 'x', 'bogus' => 1]));

        expect($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::NotPermitted);

        foreach (['expenses', 'expense_categories', 'accounts', 'audit_logs'] as $table) {
            expect(cashStatementsOn($statements, $table))->toBe([], $table);
        }
    }

    // The body is judged before the expense is read: a malformed id beside an unknown key is refused on the key.
    expect(expRefusal(FinanceRefusal::UnknownField, fn () => apxApprove($w['approver'], ['expense_id' => 'x', 'bogus' => 1]))->reason)->toBe(FinanceRefusal::UnknownField);

    // The recorder who holds the key is refused as such before the status, which is also wrong.
    $both = strtoupper(FinanceSeed::actor('exp-both', FinancePermissions::EXPENSES_APPROVE));
    $mine = ExpenseSeed::expense(ExpenseSeed::category($w['operating'], ['code' => 'FUEL']), $w['branch'], $both, ['status' => 'paid']);

    expect(expRefusal(FinanceRefusal::SelfApprovalNotAllowed, fn () => apxApprove($both, ['expense_id' => $mine]))->reason)->toBe(FinanceRefusal::SelfApprovalNotAllowed)
        ->and(ExpenseSeed::row('expenses', $id)['status'])->toBe('submitted');
});

it('locks the expense row and nothing else: the first statement after BEGIN is its read, and no other table is read for a lock (AC-29, plan Ruling 11)', function () {
    ['w' => $w, 'id' => $id] = apxWorld();

    [$before, $after, $thrown] = cashStatementsAroundTransaction(fn () => apxApprove($w['approver'], ['expense_id' => $id]));

    expect($thrown)->toBeNull()
        ->and(preg_match('/^select .* from "expenses" where "id" = \?/', $after[0]))->toBe(1)
        ->and(cashStatementsOn($before, 'expenses'))->toHaveCount(1);

    // The view read after the flip reads the payment row plainly; a lock is taken on no other table.
    foreach (['accounts', 'financial_accounts', 'journal_entries', 'journal_lines', 'bank_transactions', 'number_sequences'] as $table) {
        expect(cashStatementsOn($after, $table))->toBe([], $table);
    }
});

/**
 * Binds an `ExpenseRows` whose **locked** read answers the row as a competing decision would have left it.
 *
 * @param  array<string, mixed>  $columns
 */
function apxLockedAs(array $columns): void
{
    app()->singleton(ExpenseRows::class, fn () => new class(app(TenantConnection::class), $columns) extends ExpenseRows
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
}

it('answers a request that lost a race to the same decision as a replay, and to another as invalid_expense_status, from the locked row (AC-29)', function () {
    ['w' => $w, 'id' => $id] = apxWorld();
    $before = expState();

    apxLockedAs(['status' => 'approved']);

    $replay = apxApprove($w['approver'], ['expense_id' => $id]);

    expect($replay->replayed)->toBeTrue()->and(expState())->toBe($before);

    foreach (['rejected', 'cancelled'] as $status) {
        apxLockedAs(['status' => $status]);

        $refused = expRefusal(FinanceRefusal::InvalidExpenseStatus, fn () => apxApprove($w['approver'], ['expense_id' => $id]), $status);

        expect($refused->context['status'] ?? null)->toBe($status)->and(expState())->toBe($before);
    }

    expect(ExpenseSeed::row('expenses', $id)['status'])->toBe('submitted');
});

it('raises, and writes no audit row, when the compare-and-set changes no row (AC-29)', function () {
    ['w' => $w, 'id' => $id] = apxWorld();

    app()->singleton(ExpenseWriter::class, fn () => new class(app(TenantConnection::class)) extends ExpenseWriter
    {
        public function approve(string $id, string $actorId, string $now): int
        {
            return 0;
        }
    });

    expect(fn () => apxApprove($w['approver'], ['expense_id' => $id]))->toThrow(RuntimeException::class)
        ->and(expState()['audit'])->toBe(0)
        ->and(ExpenseSeed::row('expenses', $id)['status'])->toBe('submitted');
});

it('rolls the flip back when the audit write fails (AC-63)', function () {
    ['w' => $w, 'id' => $id] = apxWorld();

    app()->instance(AuditTrail::class, new class implements AuditTrail
    {
        public function record(string $module, ?string $actorId, string $action, string $subjectType, string $subjectId, ?array $before, ?array $after, ?string $branchId = null): void
        {
            throw new RuntimeException('The audit write failed.');
        }
    });

    expect(fn () => apxApprove($w['approver'], ['expense_id' => $id]))->toThrow(RuntimeException::class)
        ->and(ExpenseSeed::row('expenses', $id)['status'])->toBe('submitted')
        ->and(ExpenseSeed::row('expenses', $id)['approved_by'])->toBeNull();
});

it('lets an approval go through whatever the category and the amount are: no threshold, no step (AC-28)', function () {
    $w = expWorld();
    $off = ExpenseSeed::category($w['operating'], ['code' => 'OFF', 'is_active' => false]);
    $big = ExpenseSeed::expense($off, $w['branch'], $w['recorder'], ['amount' => '99999999.0000']);

    expect(apxApprove($w['approver'], ['expense_id' => $big])->status)->toBe('approved');
});
