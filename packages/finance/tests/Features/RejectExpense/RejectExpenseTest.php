<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Features\RejectExpense;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Expenses\ExpenseRows;
use Flexipos\Finance\Expenses\ExpenseStatus;
use Flexipos\Finance\Expenses\ExpenseView;
use Flexipos\Finance\Expenses\ExpenseWriter;
use Flexipos\Finance\Features\RejectExpense\RejectExpense;
use Flexipos\Finance\Features\RejectExpense\RejectExpenseHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Support\TenantConnection;
use Flexipos\Finance\Tests\Support\ExpenseSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use RuntimeException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-046 plan step E2 - RejectExpense (AC-24, AC-26, AC-28, AC-29
| single-connection half, AC-31, AC-61, AC-62, AC-63)
|--------------------------------------------------------------------------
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

const RJX_EXPENSE = '01HZ0000000000000000000E21';

/**
 * @param  array<array-key, mixed>  $body
 */
function rjxReject(?string $actor, array $body): ExpenseView
{
    return app(RejectExpenseHandler::class)->handle(new RejectExpense($body, $actor));
}

/**
 * @return array{w: array<string, mixed>, category: string, id: string}
 */
function rjxWorld(string $status = 'submitted'): array
{
    $w = expWorld();
    $category = ExpenseSeed::category($w['operating'], ['code' => 'RENT']);

    return ['w' => $w, 'category' => $category, 'id' => ExpenseSeed::expense($category, $w['branch'], $w['recorder'], ['id' => RJX_EXPENSE, 'status' => $status])];
}

it('rejects a submitted expense: the status, the rejecter, the time and the trimmed reason, every other column untouched (AC-26)', function () {
    ['w' => $w, 'id' => $id] = rjxWorld();
    $before = ExpenseSeed::row('expenses', $id);

    $view = rjxReject($w['approver'], ['expense_id' => $id, 'reason' => '  Not a business cost  ']);
    $changed = array_diff_assoc((array) ExpenseSeed::row('expenses', $id), (array) $before);
    ksort($changed);

    expect($changed)->toBe([
        'rejected_at' => '2026-11-10 12:00:00.000',
        'rejected_by' => $w['approver'],
        'rejected_reason' => 'Not a business cost',
        'status' => 'rejected',
        'updated_at' => '2026-11-10 12:00:00.000',
    ])->and($view->status)->toBe('rejected')
        ->and($view->rejectedBy)->toBe($w['approver'])
        ->and($view->rejectedAt)->toBe('2026-11-10 12:00:00.000')
        ->and($view->rejectedReason)->toBe('Not a business cost')
        ->and($view->approvedBy)->toBeNull()
        ->and($view->replayed)->toBeFalse();
});

it('posts nothing and writes one audit row with the status and the reason (AC-26, AC-62)', function () {
    ['w' => $w, 'id' => $id] = rjxWorld();
    $before = expState();

    rjxReject($w['approver'], ['expense_id' => $id, 'reason' => 'Not needed']);

    $after = expState();

    expect($after['audit'])->toBe($before['audit'] + 1)
        ->and($after['entries'])->toBe($before['entries'])
        ->and($after['legs'])->toBe($before['legs'])
        ->and($after['payments'])->toBe($before['payments'])
        ->and($after['next'])->toBe($before['next']);

    $audit = FinanceSeed::onlyAuditRow();

    expect($audit['action'])->toBe('expense_rejected')
        ->and($audit['subject_type'])->toBe('expense')
        ->and($audit['subject_id'])->toBe($id)
        ->and($audit['actor_id'])->toBe($w['approver'])
        ->and($audit['after'])->toBe(['status' => 'rejected', 'reason' => 'Not needed']);
});

it('requires a reason: missing, null or blank is reason_required, and a long or control-character one invalid_reason, judged before the expense is read (AC-26, AC-31)', function () {
    ['w' => $w, 'id' => $id] = rjxWorld();

    $missing = expRefusal(FinanceRefusal::ReasonRequired, fn () => rjxReject($w['approver'], ['expense_id' => $id]));

    expect($missing->field)->toBe('reason');

    foreach ([null, '', '   '] as $blank) {
        expect(expRefusal(FinanceRefusal::ReasonRequired, fn () => rjxReject($w['approver'], ['expense_id' => $id, 'reason' => $blank]))->field)->toBe('reason');
    }

    foreach ([str_repeat('r', 501), "a\0b", 5] as $bad) {
        expect(expRefusal(FinanceRefusal::InvalidReason, fn () => rjxReject($w['approver'], ['expense_id' => $id, 'reason' => $bad]))->field)->toBe('reason');
    }

    // The reason is judged before the expense is looked up: an unknown id with no reason is refused on the reason.
    [$statements, $thrown] = cashStatements(fn () => rjxReject($w['approver'], ['expense_id' => '01HZ0000000000000000000ZZ9']));

    expect($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::ReasonRequired)
        ->and(cashStatementsOn($statements, 'expenses'))->toBe([])
        ->and(ExpenseSeed::row('expenses', $id)['status'])->toBe('submitted');
});

it('refuses the recorder, with the approve key held, on every status, before the replay and the status (AC-24)', function () {
    $w = expWorld();
    $both = strtoupper(FinanceSeed::actor('exp-both', FinancePermissions::EXPENSES_RECORD, FinancePermissions::EXPENSES_APPROVE));
    $category = ExpenseSeed::category($w['operating'], ['code' => 'RENT']);

    foreach (ExpenseStatus::cases() as $status) {
        $id = ExpenseSeed::expense($category, $w['branch'], $both, ['status' => $status->value, 'rejected_reason' => $status === ExpenseStatus::Rejected ? 'Same' : null]);
        $before = expState();
        $rows = expRows();

        expRefusal(FinanceRefusal::SelfApprovalNotAllowed, fn () => rjxReject($both, ['expense_id' => $id, 'reason' => 'Same']), $status->value);

        expect(expState())->toBe($before)->and(expRows())->toBe($rows);
    }
});

it('answers a repeated rejection with the same trimmed reason as a replay, and another reason invalid_expense_status (AC-26)', function () {
    ['w' => $w, 'id' => $id] = rjxWorld();
    rjxReject($w['approver'], ['expense_id' => $id, 'reason' => 'Not needed']);
    $before = expState();
    $rows = expRows();

    [, $after, $thrown] = cashStatementsAroundTransaction(function () use ($w, $id, &$replay): void {
        $replay = rjxReject($w['actor'], ['expense_id' => $id, 'reason' => '  Not needed ']);
    });

    expect($thrown)->toBeNull()
        ->and($after)->toBe([])
        ->and($replay->replayed)->toBeTrue()
        ->and($replay->status)->toBe('rejected')
        ->and(expState())->toBe($before)
        ->and(expRows())->toBe($rows);

    $refused = expRefusal(FinanceRefusal::InvalidExpenseStatus, fn () => rjxReject($w['approver'], ['expense_id' => $id, 'reason' => 'Another reason']));

    expect($refused->context)->toBe(['status' => 'rejected', 'allowed' => ['submitted']])
        ->and(expState())->toBe($before);
});

it('refuses every status but submitted invalid_expense_status with the status and the allowed list (AC-26)', function () {
    $w = expWorld();
    $category = ExpenseSeed::category($w['operating'], ['code' => 'RENT']);

    foreach ([ExpenseStatus::Approved, ExpenseStatus::Paid, ExpenseStatus::Cancelled, ExpenseStatus::Reversed] as $status) {
        $id = ExpenseSeed::expense($category, $w['branch'], $w['recorder'], ['status' => $status->value]);
        $before = expState();
        $rows = expRows();

        $refused = expRefusal(FinanceRefusal::InvalidExpenseStatus, fn () => rjxReject($w['approver'], ['expense_id' => $id, 'reason' => 'Why']), $status->value);

        expect($refused->context)->toBe(['status' => $status->value, 'allowed' => ['submitted']])
            ->and(expState())->toBe($before)
            ->and(expRows())->toBe($rows);
    }
});

it('refuses a body naming a threshold, a step, a comment or an approver id, an unknown id and a malformed one (AC-12, AC-28)', function () {
    ['w' => $w, 'id' => $id] = rjxWorld();

    foreach (['threshold', 'step', 'comment', 'approver_id'] as $key) {
        expect(expRefusal(FinanceRefusal::UnknownField, fn () => rjxReject($w['approver'], ['expense_id' => $id, 'reason' => 'x', $key => 'x']), $key)->reason)->toBe(FinanceRefusal::UnknownField);
    }

    expect(expRefusal(FinanceRefusal::ExpenseNotFound, fn () => rjxReject($w['approver'], ['expense_id' => '01HZ0000000000000000000ZZ9', 'reason' => 'x']))->field)->toBe('expense_id')
        ->and(expRefusal(FinanceRefusal::InvalidExpenseId, fn () => rjxReject($w['approver'], ['expense_id' => 'x', 'reason' => 'x']))->field)->toBe('expense_id');
});

it('refuses a caller without the approve key not_permitted before the body is read, with no statement on a Finance table (AC-61)', function () {
    ['w' => $w, 'id' => $id] = rjxWorld();

    foreach ([$w['recorder'], $w['canceller'], $w['payer'], $w['viewer'], FinanceSeed::nobody('exp-nobody')] as $caller) {
        [$statements, $thrown] = cashStatements(fn () => rjxReject($caller, ['expense_id' => 'x', 'bogus' => 1]));

        expect($thrown instanceof FinanceRefused ? $thrown->reason : null)->toBe(FinanceRefusal::NotPermitted);

        foreach (['expenses', 'expense_categories', 'accounts', 'audit_logs'] as $table) {
            expect(cashStatementsOn($statements, $table))->toBe([], $table);
        }
    }

    expect(ExpenseSeed::row('expenses', $id)['status'])->toBe('submitted');
});

it('answers a request that lost a race from the locked row: the same rejection as a replay, any other status as invalid_expense_status (AC-29)', function () {
    ['w' => $w, 'id' => $id] = rjxWorld();
    $before = expState();

    app()->singleton(ExpenseRows::class, fn () => new class(app(TenantConnection::class), ['status' => 'rejected', 'rejected_reason' => 'Not needed']) extends ExpenseRows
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

    expect(rjxReject($w['approver'], ['expense_id' => $id, 'reason' => 'Not needed'])->replayed)->toBeTrue()
        ->and(expState())->toBe($before);

    expect(expRefusal(FinanceRefusal::InvalidExpenseStatus, fn () => rjxReject($w['approver'], ['expense_id' => $id, 'reason' => 'Another']))->context['status'] ?? null)->toBe('rejected')
        ->and(expState())->toBe($before);
});

it('raises, and writes no audit row, when the compare-and-set changes no row (AC-29)', function () {
    ['w' => $w, 'id' => $id] = rjxWorld();

    app()->singleton(ExpenseWriter::class, fn () => new class(app(TenantConnection::class)) extends ExpenseWriter
    {
        public function reject(string $id, string $actorId, string $reason, string $now): int
        {
            return 0;
        }
    });

    expect(fn () => rjxReject($w['approver'], ['expense_id' => $id, 'reason' => 'x']))->toThrow(RuntimeException::class)
        ->and(expState()['audit'])->toBe(0)
        ->and(ExpenseSeed::row('expenses', $id)['status'])->toBe('submitted');
});

it('rolls the flip back when the audit write fails (AC-63)', function () {
    ['w' => $w, 'id' => $id] = rjxWorld();

    app()->instance(AuditTrail::class, new class implements AuditTrail
    {
        public function record(string $module, ?string $actorId, string $action, string $subjectType, string $subjectId, ?array $before, ?array $after, ?string $branchId = null): void
        {
            throw new RuntimeException('The audit write failed.');
        }
    });

    expect(fn () => rjxReject($w['approver'], ['expense_id' => $id, 'reason' => 'x']))->toThrow(RuntimeException::class)
        ->and(ExpenseSeed::row('expenses', $id)['status'])->toBe('submitted')
        ->and(ExpenseSeed::row('expenses', $id)['rejected_reason'])->toBeNull();
});
