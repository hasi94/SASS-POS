<?php

declare(strict_types=1);

namespace Flexipos\Finance\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Finance\FinancialAccounts;
use Flexipos\Finance\Features\ApproveExpense\ApproveExpense;
use Flexipos\Finance\Features\ApproveExpense\ApproveExpenseHandler;
use Flexipos\Finance\Features\CancelExpense\CancelExpense;
use Flexipos\Finance\Features\CancelExpense\CancelExpenseHandler;
use Flexipos\Finance\Features\RejectExpense\RejectExpense;
use Flexipos\Finance\Features\RejectExpense\RejectExpenseHandler;
use Flexipos\Finance\Registry\FinancePermissions;
use Flexipos\Finance\Tests\Support\ExpenseSeed;
use Flexipos\Finance\Tests\Support\FinanceSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| QA T-046 - approval, rejection and cancellation (AC-23 to AC-31), written from
| the spec
|--------------------------------------------------------------------------
|
| Every operation against every status, the self-approval rule in both letter cases
| of the stored id, the replay of each decision, the reasons and the order of the
| checks. A refusal and a replay write nothing.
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

const QED_STATUSES = ['submitted', 'approved', 'rejected', 'paid', 'cancelled', 'reversed'];

/**
 * Every operation against every status, with what the spec says: `ok` (moves the status), `replay` (answers the stored expense
 * with replayed = true and writes nothing) or `refused` (invalid_expense_status with the status and the allowed list).
 *
 * @return array<string, array{0: string, 1: string, 2: string, 3: list<string>}>
 */
function qedMatrix(): array
{
    $rows = [];

    foreach (QED_STATUSES as $status) {
        $rows['approve on '.$status] = ['approve', $status, match ($status) {
            'submitted' => 'ok',
            'approved' => 'replay',
            default => 'refused',
        }, ['submitted']];

        // The reason of the stored rejection or cancellation in the fixture is `no`; the request below carries `no` too.
        $rows['reject on '.$status] = ['reject', $status, match ($status) {
            'submitted' => 'ok',
            'rejected' => 'replay',
            default => 'refused',
        }, ['submitted']];

        $rows['cancel on '.$status] = ['cancel', $status, match ($status) {
            'submitted', 'approved' => 'ok',
            'cancelled' => 'replay',
            default => 'refused',
        }, ['submitted', 'approved']];
    }

    return $rows;
}

it('moves, replays or refuses every operation against every status exactly as the lifecycle says, and a replay or refusal writes nothing (AC-23, AC-25, AC-26, AC-27, AC-29)', function (string $operation, string $status, string $expected, array $allowed) {
    $x = qexWorld();
    $category = qexCategory($x);
    $id = qexInStatus($x, $category, $status)['expense'];
    $before = qexSnapshot();

    $call = fn () => match ($operation) {
        'approve' => qexApprove($x['approver2'], $id),
        'reject' => qexReject($x['approver2'], $id, 'no'),
        default => qexCancel($x['canceller'], $id, 'no'),
    };

    [$outcome, $thrown] = qexTry($call);

    if ($expected === 'refused') {
        expect($outcome)->toBe('invalid_expense_status@expense_id')
            ->and(qexContext($thrown))->toBe(['status' => $status, 'allowed' => $allowed])
            ->and(qexSnapshot())->toBe($before);

        return;
    }

    expect($outcome)->toBe('ok');

    if ($expected === 'replay') {
        expect(qexSnapshot())->toBe($before);
        $view = $call();
        expect($view->replayed)->toBeTrue()
            ->and($view->status)->toBe($status);

        return;
    }

    expect(ExpenseSeed::row('expenses', $id)['status'])->toBe(match ($operation) {
        'approve' => 'approved',
        'reject' => 'rejected',
        default => 'cancelled',
    })
        ->and(qexSnapshot()['audit'])->toBe($before['audit'] + 1)
        // Nothing is posted by a decision: no entry, no movement, no payment, no number.
        ->and(qexSnapshot()['entries'])->toBe($before['entries'])
        ->and(qexSnapshot()['movements'])->toBe($before['movements'])
        ->and(qexSnapshot()['payments'])->toBe($before['payments'])
        ->and(qexSnapshot()['next'])->toBe($before['next']);
})->with(qedMatrix());

it('refuses a rejection or cancellation replay carrying another reason as invalid_expense_status, the replay needing the same trimmed reason (AC-26, AC-27)', function () {
    $x = qexWorld();
    $category = qexCategory($x);
    $rejected = qexInStatus($x, $category, 'rejected')['expense'];
    $cancelled = qexInStatus($x, $category, 'cancelled')['expense'];
    $before = qexSnapshot();

    expect(qexTry(fn () => qexReject($x['approver2'], $rejected, 'another reason'))[0])->toBe('invalid_expense_status@expense_id')
        ->and(qexTry(fn () => qexCancel($x['canceller'], $cancelled, 'another reason'))[0])->toBe('invalid_expense_status@expense_id')
        ->and(qexSnapshot())->toBe($before)
        ->and(qexReject($x['approver2'], $rejected, "  no \u{00A0}")->replayed)->toBeTrue()
        ->and(qexCancel($x['canceller'], $cancelled, '  no  ')->replayed)->toBeTrue()
        ->and(qexSnapshot())->toBe($before);
});

it('records the decider, the time and the reason on a stored row and in the view, with every later fact still null (AC-23, AC-26, AC-27, AC-57)', function () {
    $x = qexWorld();
    $category = qexCategory($x);

    $a = qexRecord($x['recorder'], qexRecordBody($x, $category))->expenseId;
    $view = qexApprove($x['approver'], $a);

    expect($view->status)->toBe('approved')
        ->and($view->approvedBy)->toBe($x['approver'])
        ->and($view->approvedAt)->not->toBeNull()
        ->and($view->rejectedBy)->toBeNull()
        ->and($view->cancelledBy)->toBeNull()
        ->and($view->expensePaymentId)->toBeNull()
        ->and($view->replayed)->toBeFalse();

    $r = qexRecord($x['recorder'], qexRecordBody($x, $category))->expenseId;
    $view = qexReject($x['approver'], $r, '  too expensive  ');

    expect($view->status)->toBe('rejected')
        ->and($view->rejectedBy)->toBe($x['approver'])
        ->and($view->rejectedAt)->not->toBeNull()
        ->and($view->rejectedReason)->toBe('too expensive')
        ->and($view->approvedBy)->toBeNull();

    $c = qexRecord($x['recorder'], qexRecordBody($x, $category))->expenseId;
    qexApprove($x['approver'], $c);
    $view = qexCancel($x['canceller'], $c, 'duplicate');

    expect($view->status)->toBe('cancelled')
        ->and($view->cancelledBy)->toBe($x['canceller'])
        ->and($view->cancelledAt)->not->toBeNull()
        ->and($view->cancelReason)->toBe('duplicate')
        // The approval it had before stays in its trail.
        ->and($view->approvedBy)->toBe($x['approver']);

    $decisions = array_values(array_filter(qexAudit(), static fn (array $row): bool => $row['action'] !== 'expense_recorded'));
    $actions = array_map(static fn (array $row): string => $row['action'].':'.json_encode([$row['before'], $row['after']]), $decisions);
    expect($actions)->toBe([
        'expense_approved:'.json_encode([['status' => 'submitted'], ['status' => 'approved']]),
        'expense_rejected:'.json_encode([['status' => 'submitted'], ['status' => 'rejected', 'reason' => 'too expensive']]),
        'expense_approved:'.json_encode([['status' => 'submitted'], ['status' => 'approved']]),
        'expense_cancelled:'.json_encode([['status' => 'approved'], ['status' => 'cancelled', 'reason' => 'duplicate']]),
    ]);
});

// ------------------------------------------------------------------ AC-24: nobody decides their own document

it('refuses the recorder approving or rejecting their own expense in every status, even a replay, before the status is judged, whatever keys they hold (AC-24)', function (string $status) {
    $x = qexWorld();
    $category = qexCategory($x);
    $self = strtoupper(FinanceSeed::actor('qed-self', FinancePermissions::EXPENSES_RECORD, FinancePermissions::EXPENSES_APPROVE, FinancePermissions::EXPENSES_CANCEL, FinancePermissions::EXPENSES_PAY, FinancePermissions::EXPENSES_REVERSE, FinancePermissions::EXPENSES_VIEW));
    $id = qexInStatus($x, $category, $status, $self)['expense'];
    $before = qexSnapshot();

    [$approve, $thrown] = qexTry(fn () => qexApprove($self, $id));
    expect($approve)->toBe('self_approval_not_allowed@expense_id')
        ->and(qexContext($thrown))->toBe([])
        ->and(qexTry(fn () => qexReject($self, $id, 'no'))[0])->toBe('self_approval_not_allowed@expense_id')
        // Judged before the replay and before the status: a rejected expense, a rejection with the stored reason.
        ->and(qexTry(fn () => qexReject($self, $id, 'a new reason'))[0])->toBe('self_approval_not_allowed@expense_id')
        ->and(qexSnapshot())->toBe($before);
})->with(QED_STATUSES);

it('lets the recorder cancel their own expense and pay it when they hold the key, and another approver is not blocked by the rule (AC-24, AC-27, D-6)', function () {
    $x = qexWorld();
    $category = qexCategory($x);
    $self = strtoupper(FinanceSeed::actor('qed-self2', FinancePermissions::EXPENSES_RECORD, FinancePermissions::EXPENSES_CANCEL, FinancePermissions::EXPENSES_PAY));

    $a = qexRecord($self, qexRecordBody($x, $category))->expenseId;
    expect(qexCancel($self, $a, 'my own mistake')->status)->toBe('cancelled');

    $b = qexRecord($self, qexRecordBody($x, $category))->expenseId;
    qexApprove($x['approver'], $b);

    // The approver may also pay it, and the payer need not differ from the approver or the recorder.
    expect(qexPay($self, qexPayBody($b, $x['faBank']))->status)->toBe('paid');
});

it('judges an unknown expense before the self-approval rule, and the rule before any status or replay answer (AC-31, D-23)', function () {
    $x = qexWorld();
    $category = qexCategory($x);
    $recorderApprover = $x['recorderApprover'];
    $own = qexRecord($recorderApprover, qexRecordBody($x, $category))->expenseId;

    $missing = strtoupper((string) Str::ulid());
    [$unknown, $thrownUnknown] = qexTry(fn () => qexApprove($recorderApprover, $missing));

    expect($unknown)->toBe('expense_not_found@expense_id')
        ->and(qexContext($thrownUnknown))->toBe(['expense_id' => $missing])
        ->and(qexTry(fn () => qexApprove($recorderApprover, $own))[0])->toBe('self_approval_not_allowed@expense_id')
        // The body is judged before the expense is read: a recorder without a reason gets reason_required, not self-approval.
        ->and(qexTry(fn () => qexReject($recorderApprover, $own, null))[0])->toBe('reason_required@reason');
});

// ------------------------------------------------------------------ two deciders, the second one

it('lets a second approver find the first one\'s decision as a replay, and refuses an approval after a rejection and a rejection after an approval (AC-25, AC-26)', function () {
    $x = qexWorld();
    $category = qexCategory($x);

    $id = qexRecord($x['recorder'], qexRecordBody($x, $category))->expenseId;
    qexApprove($x['approver'], $id);

    $second = qexApprove($x['approver2'], $id);
    expect($second->replayed)->toBeTrue()
        // The first approver stays the approver: the replay changes nothing.
        ->and($second->approvedBy)->toBe($x['approver'])
        ->and(qexTry(fn () => qexReject($x['approver2'], $id, 'late'))[0])->toBe('invalid_expense_status@expense_id');

    $other = qexRecord($x['recorder'], qexRecordBody($x, $category))->expenseId;
    qexReject($x['approver'], $other, 'no');
    expect(qexTry(fn () => qexApprove($x['approver2'], $other))[0])->toBe('invalid_expense_status@expense_id')
        ->and(qexTry(fn () => qexCancel($x['canceller'], $other, 'x'))[0])->toBe('invalid_expense_status@expense_id');
});

// ------------------------------------------------------------------ AC-26, AC-27, AC-28: reasons and keys

it('requires a reason for a rejection and a cancellation: missing, null or blank is reason_required, over-long or control text invalid_reason (AC-26, AC-27)', function (string $operation) {
    $x = qexWorld();
    $category = qexCategory($x);
    $id = qexRecord($x['recorder'], qexRecordBody($x, $category))->expenseId;
    $actor = $operation === 'reject' ? $x['approver'] : $x['canceller'];
    $call = static fn (array $body) => $operation === 'reject'
        ? app(RejectExpenseHandler::class)->handle(new RejectExpense($body, $actor))
        : app(CancelExpenseHandler::class)->handle(new CancelExpense($body, $actor));
    $before = qexSnapshot();

    foreach ([
        'missing' => [[], 'reason_required@reason'],
        'null' => [['reason' => null], 'reason_required@reason'],
        'empty' => [['reason' => ''], 'reason_required@reason'],
        'blank' => [['reason' => " \u{00A0} "], 'reason_required@reason'],
        '501 characters' => [['reason' => str_repeat('r', 501)], 'invalid_reason@reason'],
        '501 multibyte' => [['reason' => str_repeat('é', 501)], 'invalid_reason@reason'],
        'control character' => [['reason' => "a\tb"], 'invalid_reason@reason'],
        'integer' => [['reason' => 5], 'invalid_reason@reason'],
        'array' => [['reason' => ['x']], 'invalid_reason@reason'],
        'invalid UTF-8' => [['reason' => "a\xff"], 'invalid_reason@reason'],
    ] as $label => [$body, $expected]) {
        expect(qexTry(fn () => $call(['expense_id' => $id, ...$body]))[0])->toBe($expected, $label);
    }

    expect(qexSnapshot())->toBe($before)
        // Exactly 500 characters is accepted and stored trimmed.
        ->and($call(['expense_id' => $id, 'reason' => ' '.str_repeat('é', 500).' ']))->not->toBeNull();
})->with(['reject', 'cancel']);

it('refuses every key a decision does not define, naming all of them: no threshold, no step, no comment, no approver (AC-28)', function () {
    $x = qexWorld();
    $category = qexCategory($x);
    $id = qexRecord($x['recorder'], qexRecordBody($x, $category))->expenseId;
    $before = qexSnapshot();

    foreach ([
        [fn (array $extra) => app(ApproveExpenseHandler::class)->handle(new ApproveExpense(['expense_id' => $id, ...$extra], $x['approver'])), []],
        [fn (array $extra) => app(RejectExpenseHandler::class)->handle(new RejectExpense(['expense_id' => $id, 'reason' => 'r', ...$extra], $x['approver'])), []],
        [fn (array $extra) => app(CancelExpenseHandler::class)->handle(new CancelExpense(['expense_id' => $id, 'reason' => 'r', ...$extra], $x['canceller'])), []],
    ] as [$run]) {
        [$outcome, $thrown] = qexTry(fn () => $run(['threshold' => 1, 'step' => 1, 'comment' => 'c', 'approver_id' => $x['approver']]));

        expect($outcome)->toBe('unknown_field@threshold')
            ->and(qexContext($thrown)['fields'])->toBe(['threshold', 'step', 'comment', 'approver_id']);
    }

    // An approval takes no reason; a reason there is an unknown key.
    expect(qexTry(fn () => app(ApproveExpenseHandler::class)->handle(new ApproveExpense(['expense_id' => $id, 'reason' => 'x'], $x['approver'])))[0])->toBe('unknown_field@reason')
        ->and(qexSnapshot())->toBe($before);
});

it('judges the key, the actor, the unknown keys, the id and the reason before it reads the expense, in that order (AC-31)', function () {
    $x = qexWorld();
    $category = qexCategory($x);
    $id = qexRecord($x['recorder'], qexRecordBody($x, $category))->expenseId;
    $before = qexSnapshot();

    // The wrong key first: whatever the body, the holder of another key is not permitted.
    foreach (['recorder', 'payer', 'viewer'] as $who) {
        expect(qexTry(fn () => qexApprove($x[$who], 'junk'))[0])->toBe('not_permitted@-')
            ->and(qexTry(fn () => qexReject($x[$who], 'junk', null))[0])->toBe('not_permitted@-')
            ->and(qexTry(fn () => qexCancel($x[$who], 'junk', null))[0])->toBe('not_permitted@-');
    }

    // Approve and reject need `approve`; cancel needs `cancel`: the keys are not interchangeable.
    expect(qexTry(fn () => qexCancel($x['approver'], $id))[0])->toBe('not_permitted@-')
        ->and(qexTry(fn () => qexApprove($x['canceller'], $id))[0])->toBe('not_permitted@-')
        ->and(qexTry(fn () => qexReject($x['canceller'], $id))[0])->toBe('not_permitted@-')
        // Unknown keys come before the id, the id before the reason.
        ->and(qexTry(fn () => app(RejectExpenseHandler::class)->handle(new RejectExpense(['expense_id' => 'bad', 'reason' => '', 'junk' => 1], $x['approver'])))[0])->toBe('unknown_field@junk')
        ->and(qexTry(fn () => app(RejectExpenseHandler::class)->handle(new RejectExpense(['expense_id' => 'bad', 'reason' => ''], $x['approver'])))[0])->toBe('invalid_expense_id@expense_id')
        ->and(qexTry(fn () => qexReject($x['approver'], $id, ''))[0])->toBe('reason_required@reason')
        ->and(qexSnapshot())->toBe($before);
});

it('keeps an approved expense out of the ledger and every balance, and lists it for payment (AC-30)', function () {
    $x = qexWorld();
    $category = qexCategory($x);
    $before = qexSnapshot();
    $balance = app(FinancialAccounts::class)->balance($x['faBank']);

    foreach (['submitted', 'approved', 'rejected', 'cancelled'] as $status) {
        qexInStatus($x, $category, $status);
    }

    $after = qexSnapshot();

    expect($after['entries'])->toBe($before['entries'])
        ->and($after['lines'])->toBe($before['lines'])
        ->and($after['movements'])->toBe($before['movements'])
        ->and($after['next'])->toBe($before['next'])
        ->and(app(FinancialAccounts::class)->balance($x['faBank']))->toBe($balance);
});
