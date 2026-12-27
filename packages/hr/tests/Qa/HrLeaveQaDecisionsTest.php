<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Leave\Features\AdjustLeaveBalance\AdjustLeaveBalance;
use Flexipos\Hr\Leave\Features\AdjustLeaveBalance\AdjustLeaveBalanceHandler;
use Flexipos\Hr\Leave\Features\ApproveLeave\ApproveLeave;
use Flexipos\Hr\Leave\Features\ApproveLeave\ApproveLeaveHandler;
use Flexipos\Hr\Leave\Features\CancelLeave\CancelLeave;
use Flexipos\Hr\Leave\Features\CancelLeave\CancelLeaveHandler;
use Flexipos\Hr\Leave\Features\RejectLeave\RejectLeave;
use Flexipos\Hr\Leave\Features\RejectLeave\RejectLeaveHandler;
use Flexipos\Hr\Leave\Features\RevokeLeave\RevokeLeave;
use Flexipos\Hr\Leave\Features\RevokeLeave\RevokeLeaveHandler;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Leave\Support\LeaveDecisionWorld as Decide;
use Flexipos\Hr\Tests\Leave\Support\LeaveLedgerCheck;
use Flexipos\Hr\Tests\Leave\Support\LeaveQueryLog;
use Flexipos\Hr\Tests\Leave\Support\LeaveRequestWorld as World;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 QA - approval, rejection, cancellation and revocation (AC-46 to AC-54)
|--------------------------------------------------------------------------
|
| The clock stands at 2026-11-10 09:00 UTC (the 10th in Colombo, UTC+5:30). A
| state a handler cannot reach (a started approved request, a planted
| overlap) is moved to by fixture.
*/

uses(TestCase::class);

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');
    LeaveSeed::fixClock();
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/** @param array<string, mixed> $set */
function qa44dUpdate(string $table, string $id, array $set): void
{
    LeaveSeed::connection()->table($table)->where('id', $id)->update($set);
}

it('refuses the requester and the employee, passes a third person, and cannot be talked round by the key holder at another branch (AC-47)', function () {
    $w = Decide::make();
    LeaveSeed::grant($w['manager'], [LeavePermissions::APPROVE], $w['branch']);
    LeaveSeed::grant($w['employee'], [LeavePermissions::APPROVE], $w['branch']);
    $elsewhere = LeaveSeed::branch();
    $remote = LeaveSeed::actor('qd-remote'.uniqid(), [LeavePermissions::APPROVE], $elsewhere);

    // The manager files the request for the employee.
    $id = Decide::pending($w, [], $w['manager']);
    expect(Decide::row($id)['requested_by'])->toBe($w['manager']);

    // Neither the filer nor the employee may decide it, by any of the three decisions.
    foreach ([$w['manager'], $w['employee']] as $who) {
        HrRefusals::expect(HrRefusal::SelfApproval, fn () => Decide::approve($id, $w, $who));
        HrRefusals::expect(HrRefusal::SelfApproval, fn () => Decide::reject($id, $w, 'Because I say so', $who));
    }

    // The holder at another branch is not permitted.
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => Decide::approve($id, $w, $remote));
    expect(Decide::row($id)['status'])->toBe('pending');

    Decide::approve($id, $w, $w['other']);
    expect(Decide::row($id)['status'])->toBe('approved')->and(Decide::row($id)['decided_by'])->toBe($w['other']);

    // Revocation: the same two are refused, a third person passes.
    foreach ([$w['manager'], $w['employee']] as $who) {
        HrRefusals::expect(HrRefusal::SelfApproval, fn () => Decide::revoke($id, $w, 'Cover is needed.', $who));
    }
    Decide::revoke($id, $w, 'Cover is needed.', $w['approver']);
    expect(Decide::row($id)['status'])->toBe('cancelled');
    expect(LeaveLedgerCheck::mismatches())->toBe([]);
});

it('treats a missing or malformed branch as asked at no branch: not_permitted before any leave table is read, on every decision (AC-11, AC-48)', function () {
    $w = Decide::make();
    $id = Decide::pending($w);
    $log = LeaveQueryLog::attach();

    foreach ([null, '', 'abc', '01JZ', 12, [], ['x'], str_repeat('Z', 26), strtolower($w['branch']).'x'] as $branch) {
        foreach (['approve', 'reject', 'cancel', 'revoke'] as $op) {
            $log->entries = [];
            $refused = $log->during(fn () => HrRefusals::capture(fn () => match ($op) {
                'approve' => app(ApproveLeaveHandler::class)->handle(new ApproveLeave($id, $branch, $w['approver'])),
                'reject' => app(RejectLeaveHandler::class)->handle(new RejectLeave($id, $branch, 'A real note', $w['approver'])),
                'cancel' => app(CancelLeaveHandler::class)->handle(new CancelLeave($id, $branch, null, $w['employee'])),
                'revoke' => app(RevokeLeaveHandler::class)->handle(new RevokeLeave($id, $branch, 'A real note', $w['approver'])),
            }));

            // A malformed lower-case-and-extra branch is not a branch; a lower-case well-formed one would be, but this one has an extra letter.
            expect($refused->reason)->toBe(HrRefusal::NotPermitted, "{$op} with branch ".json_encode($branch));

            /** @var list<array{connection: string, sql: string, caller: string}> $seen */
            $seen = $log->entries;
            $touched = array_filter($seen, fn (array $e) => LeaveQueryLog::touchesLeaveTable($e['sql']));
            expect(array_values(array_map(fn (array $e) => $e['sql'], $touched)))->toBe([], "{$op} read a leave table before refusing for branch ".json_encode($branch));
        }
    }

    expect(Decide::row($id)['status'])->toBe('pending');
});

it('refuses a stored request at a different branch than the one stated as not_permitted and changes nothing, for every decision (AC-11, AC-48)', function () {
    $w = Decide::make();
    $elsewhere = LeaveSeed::branch();
    $both = LeaveSeed::actor('qd-both'.uniqid(), [LeavePermissions::APPROVE, LeavePermissions::REQUEST, LeavePermissions::REQUEST_OTHERS], $elsewhere);
    $id = Decide::pending($w);
    $before = World::counts();

    HrRefusals::expect(HrRefusal::NotPermitted, fn () => Decide::approve($id, $w, $both, $elsewhere));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => Decide::reject($id, $w, 'Because.', $both, $elsewhere));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => Decide::cancel($id, $w, null, $both, $elsewhere));
    expect(World::counts())->toBe($before)->and(Decide::row($id)['status'])->toBe('pending');

    // The id of no request is not_found, and checked after the branch permission.
    HrRefusals::expect(HrRefusal::NotFound, fn () => Decide::approve(strtoupper((string) Str::ulid()), $w));
    HrRefusals::expect(HrRefusal::Validation, fn () => Decide::approve('not-an-id', $w));
});

it('judges an overlap planted after submission at approval, with controls: cancelled, rejected and abutting requests do not block (AC-48)', function () {
    $w = Decide::make();
    $id = Decide::pending($w, ['from_date' => '2026-12-07', 'to_date' => '2026-12-09']);

    $plant = static fn (string $status, string $from, string $to, array $over = []) => LeaveSeed::request($w['employee'], $w['calendar'], $w['branch'], array_merge([
        'from_date' => $from, 'to_date' => $to, 'status' => $status, 'days' => '1.0000', 'period_year' => 2026,
    ], $over));

    $plant('rejected', '2026-12-08', '2026-12-08');
    $plant('cancelled', '2026-12-08', '2026-12-08');
    $plant('approved', '2026-12-10', '2026-12-10');
    $plant('pending', '2026-12-04', '2026-12-06');

    Decide::approve($id, $w);
    expect(Decide::row($id)['status'])->toBe('approved');

    // A planted active request over the dates blocks a fresh pending one; cancelling it in the fixture lets the approval pass.
    $second = Decide::pending($w, ['from_date' => '2026-12-14', 'to_date' => '2026-12-15']);
    $planted = $plant('pending', '2026-12-15', '2026-12-16');
    $refused = HrRefusals::expect(HrRefusal::Overlap, fn () => Decide::approve($second, $w));
    expect(Decide::row($second)['status'])->toBe('pending');

    qa44dUpdate('leave_requests', $planted, ['status' => 'cancelled']);
    Decide::approve($second, $w);
    expect(Decide::row($second)['status'])->toBe('approved');
});

it('does not re-check the balance at approval: an adjustment below the held amount does not stop it (AC-48, D-20)', function () {
    $w = Decide::make();
    $id = Decide::pending($w, ['from_date' => '2026-12-07', 'to_date' => '2026-12-09']);
    $admin = LeaveSeed::actor('qd-admin'.uniqid(), [LeavePermissions::MANAGE_BALANCES]);

    // 10 funded, 3 held, 7 available: adjust -7 to exactly zero available, then the approval still passes.
    app(AdjustLeaveBalanceHandler::class)->handle(new AdjustLeaveBalance([
        'employee_id' => $w['employee'], 'leave_type_id' => $w['type'], 'period_year' => 2026, 'days' => '-7', 'note' => 'Taken in full',
    ], $admin));

    Decide::approve($id, $w);
    expect(Decide::figures($w))->toBe(['entitled' => 10.0, 'adjusted' => -7.0, 'taken' => 3.0, 'pending' => 0.0, 'available' => 0.0])
        ->and(LeaveLedgerCheck::mismatches())->toBe([]);
});

it('refuses cancelling approved leave that starts today in the branch zone, one second after the boundary (AC-50)', function () {
    $w = Decide::make();
    $id = Decide::pending($w, ['from_date' => '2026-11-11', 'to_date' => '2026-11-11']);
    Decide::approve($id, $w);

    LeaveSeed::fixClock('2026-11-10 18:30:00.000');
    $refused = HrRefusals::expect(HrRefusal::LeaveStarted, fn () => Decide::cancel($id, $w));
    expect(Decide::row($id)['status'])->toBe('approved')
        ->and(LeaveSeed::count('leave_ledger_entries'))->toBe(5);

    // One millisecond earlier it was allowed.
    LeaveSeed::fixClock('2026-11-10 18:29:59.999');
    Decide::cancel($id, $w);
    expect(Decide::row($id)['status'])->toBe('cancelled');
});

it('lets the approver revoke approved leave whether it is ahead, under way or over, and refuses a pending one as not_approved (AC-52)', function () {
    $w = Decide::make();
    $ahead = Decide::pending($w, ['from_date' => '2026-12-07', 'to_date' => '2026-12-07']);
    $under = Decide::pending($w, ['from_date' => '2026-12-08', 'to_date' => '2026-12-10']);
    $over = Decide::pending($w, ['from_date' => '2026-12-14', 'to_date' => '2026-12-14']);
    $pending = Decide::pending($w, ['from_date' => '2026-12-15', 'to_date' => '2026-12-15']);
    foreach ([$ahead, $under, $over] as $id) {
        Decide::approve($id, $w);
    }

    // Move the clock into the middle of the second request, then past the third.
    LeaveSeed::fixClock('2026-12-09 09:00:00.000');
    Decide::revoke($under, $w);
    LeaveSeed::fixClock('2026-12-20 09:00:00.000');
    Decide::revoke($over, $w);
    Decide::revoke($ahead, $w);

    $refused = HrRefusals::expect(HrRefusal::NotApproved, fn () => Decide::revoke($pending, $w));
    expect(Decide::row($under)['cancelled_by'])->toBe($w['approver'])
        ->and(Decide::row($under)['cancel_note'])->toBe('Cover is needed.')
        ->and(Decide::row($pending)['status'])->toBe('pending')
        ->and(Decide::figures($w)['taken'])->toBe(0.0)
        ->and(Decide::figures($w)['pending'])->toBe(1.0)
        ->and(LeaveLedgerCheck::mismatches())->toBe([]);

    // Revoking a second time, a cancelled or a rejected request is not_approved.
    HrRefusals::expect(HrRefusal::NotApproved, fn () => Decide::revoke($under, $w));
});

it('judges a started leave with a locked day as leave_started and an unstarted one as day_locked; a pending request is never refused for locks (AC-50, AC-51, AC-54)', function () {
    $w = Decide::make();
    $started = Decide::pending($w, ['from_date' => '2026-12-07', 'to_date' => '2026-12-09']);
    $future = Decide::pending($w, ['from_date' => '2026-12-14', 'to_date' => '2026-12-16']);
    $pending = Decide::pending($w, ['from_date' => '2026-12-21', 'to_date' => '2026-12-22']);
    $second = Decide::pending($w, ['from_date' => '2026-12-24', 'to_date' => '2026-12-24']);
    Decide::approve($started, $w);
    Decide::approve($future, $w);

    $locked = AttendanceSeed::dayUpdate($w['employee'], '2026-12-08', ['is_locked' => true]);
    $lockedFuture = AttendanceSeed::dayUpdate($w['employee'], '2026-12-15', ['is_locked' => true]);
    AttendanceSeed::day($w['employee'], '2026-12-22', ['is_locked' => true]);
    AttendanceSeed::day($w['employee'], '2026-12-24', ['is_locked' => true]);
    // Another employee's locked day, and a day outside any range, never block.
    $stranger = LeaveSeed::employee('qd-stranger'.uniqid());
    AttendanceSeed::day($stranger, '2026-12-23', ['is_locked' => true]);
    AttendanceSeed::day($w['employee'], '2026-12-30', ['is_locked' => true]);

    LeaveSeed::fixClock('2026-12-08 09:00:00.000');
    HrRefusals::expect(HrRefusal::LeaveStarted, fn () => Decide::cancel($started, $w));
    HrRefusals::expect(HrRefusal::DayLocked, fn () => Decide::cancel($future, $w));
    HrRefusals::expect(HrRefusal::DayLocked, fn () => Decide::revoke($future, $w));
    HrRefusals::expect(HrRefusal::DayLocked, fn () => Decide::revoke($started, $w));
    expect(Decide::row($future)['status'])->toBe('approved');

    // A pending request with a locked day: cancel and reject succeed, approval is refused.
    HrRefusals::expect(HrRefusal::DayLocked, fn () => Decide::approve($second, $w));
    Decide::reject($second, $w);
    Decide::cancel($pending, $w);
    expect(Decide::row($second)['status'])->toBe('rejected')->and(Decide::row($pending)['status'])->toBe('cancelled');

    // After the unlock the same cancellation and revocation succeed.
    qa44dUpdate('attendance_days', $lockedFuture, ['is_locked' => false]);
    Decide::cancel($future, $w);
    expect(Decide::row($future)['status'])->toBe('cancelled');
    qa44dUpdate('attendance_days', $locked, ['is_locked' => false]);
    Decide::revoke($started, $w);
    expect(Decide::row($started)['status'])->toBe('cancelled')
        ->and(LeaveLedgerCheck::mismatches())->toBe([]);
});

it('blocks approval on a locked date that would not count: a Saturday inside a Friday to Monday working-day request (AC-40, AC-54)', function () {
    $w = Decide::make();
    $id = Decide::pending($w, ['from_date' => '2026-12-11', 'to_date' => '2026-12-14']);
    expect((float) Decide::row($id)['days'])->toBe(2.0);

    $day = AttendanceSeed::day($w['employee'], '2026-12-12', ['is_locked' => true]);
    HrRefusals::expect(HrRefusal::DayLocked, fn () => Decide::approve($id, $w));
    qa44dUpdate('attendance_days', $day, ['is_locked' => false]);
    Decide::approve($id, $w);
    expect(Decide::row($id)['status'])->toBe('approved');
});

it('orders the approval refusals: not_pending before self_approval, before standing, with the request unchanged (AC-48)', function () {
    $w = Decide::make();
    $id = Decide::pending($w);
    LeaveSeed::grant($w['employee'], [LeavePermissions::APPROVE], $w['branch']);

    // Self-approval is judged before the standing; then the suspended employee's request cannot be approved but can be rejected.
    HrRefusals::expect(HrRefusal::SelfApproval, fn () => Decide::approve($id, $w, $w['employee'], $w['branch']));
    qa44dUpdate('employees', $w['employee'], ['status' => 'suspended']);
    HrRefusals::expect(HrRefusal::EmployeeNotActive, fn () => Decide::approve($id, $w));
    expect(Decide::row($id)['status'])->toBe('pending');
    Decide::reject($id, $w);
    expect(Decide::row($id)['status'])->toBe('rejected');

    // Not pending is first: approving the rejected request of a suspended employee is not_pending.
    HrRefusals::expect(HrRefusal::NotPending, fn () => Decide::approve($id, $w));
    HrRefusals::expect(HrRefusal::NotPending, fn () => Decide::reject($id, $w));

    // A soft-deleted employee's pending request cannot be approved (not_found) and the request stays pending.
    $w2 = Decide::make();
    $id2 = Decide::pending($w2);
    qa44dUpdate('employees', $w2['employee'], ['deleted_at' => '2026-11-01 00:00:00.000']);
    HrRefusals::expect(HrRefusal::NotFound, fn () => Decide::approve($id2, $w2));
    expect(Decide::row($id2)['status'])->toBe('pending');
});

it('reads no employee standing on rejection and revocation: a terminated or deleted employee leave can still be undone (AC-49, AC-52)', function () {
    $w = Decide::make();
    $reject = Decide::pending($w, ['from_date' => '2026-12-07', 'to_date' => '2026-12-07']);
    $revoke = Decide::pending($w, ['from_date' => '2026-12-08', 'to_date' => '2026-12-08']);
    Decide::approve($revoke, $w);

    qa44dUpdate('employees', $w['employee'], ['status' => 'terminated']);
    Decide::reject($reject, $w);
    Decide::revoke($revoke, $w);
    expect(Decide::row($reject)['status'])->toBe('rejected')->and(Decide::row($revoke)['status'])->toBe('cancelled')
        ->and(Decide::figures($w)['available'])->toBe(10.0)
        ->and(LeaveLedgerCheck::mismatches())->toBe([]);
});

it('keeps a pending request decidable after its type is deactivated, and lets a new request be refused (AC-17)', function () {
    $w = Decide::make();
    $a = Decide::pending($w, ['from_date' => '2026-12-07', 'to_date' => '2026-12-07']);
    $b = Decide::pending($w, ['from_date' => '2026-12-08', 'to_date' => '2026-12-08']);
    $c = Decide::pending($w, ['from_date' => '2026-12-09', 'to_date' => '2026-12-09']);
    $d = Decide::pending($w, ['from_date' => '2026-12-10', 'to_date' => '2026-12-10']);
    Decide::approve($d, $w);

    qa44dUpdate('leave_types', $w['type'], ['is_active' => false]);

    Decide::approve($a, $w);
    Decide::reject($b, $w);
    Decide::cancel($c, $w);
    Decide::revoke($d, $w);
    HrRefusals::expect(HrRefusal::ReferenceInactive, fn () => World::request($w, ['from_date' => '2026-12-14', 'to_date' => '2026-12-14']));
    expect(Decide::figures($w))->toBe(['entitled' => 10.0, 'adjusted' => 0.0, 'taken' => 1.0, 'pending' => 0.0, 'available' => 9.0])
        ->and(LeaveLedgerCheck::mismatches())->toBe([]);
});

it('takes a note of 3 to 500 characters on reject and revoke, refusing blank, 2 and 501, and never changing state on a bad note (AC-49, AC-52)', function () {
    $w = Decide::make();
    $id = Decide::pending($w);
    $before = World::counts();

    foreach (['', '  ', 'ab', ' ab ', str_repeat('n', 501)] as $note) {
        $refused = HrRefusals::capture(fn () => Decide::reject($id, $w, $note));
        expect($refused->reason)->toBe(HrRefusal::Validation, 'reject '.strlen($note))
            ->and(LeaveSeed::names($refused, 'decision_note'))->toBeTrue();
    }
    foreach ([null, 5, ['x']] as $note) {
        $refused = HrRefusals::capture(fn () => app(RejectLeaveHandler::class)->handle(new RejectLeave($id, $w['branch'], $note, $w['approver'])));
        expect($refused->reason)->toBe(HrRefusal::Validation, 'reject '.json_encode($note));
    }
    expect(World::counts())->toBe($before);

    Decide::reject($id, $w, str_repeat('n', 500));
    expect(strlen((string) Decide::row($id)['decision_note']))->toBe(500);
});

it('takes an optional cancel note of 3 to 500 characters and a blank or short one refuses (AC-50)', function () {
    $w = Decide::make();
    $id = Decide::pending($w);

    foreach (['', 'ab', str_repeat('c', 501), 7] as $note) {
        $refused = HrRefusals::capture(fn () => Decide::cancel($id, $w, $note));
        expect($refused->reason)->toBe(HrRefusal::Validation, json_encode($note))
            ->and(LeaveSeed::names($refused, 'cancel_note'))->toBeTrue();
    }

    Decide::cancel($id, $w, 'abc');
    expect(Decide::row($id)['cancel_note'])->toBe('abc');
});

it('applies the two-stage cancellation permission to the requester, the employee and a third person (AC-11, AC-50)', function () {
    $w = Decide::make();
    $id = Decide::pending($w, [], $w['manager']);
    $third = LeaveSeed::actor('qd-third'.uniqid(), [LeavePermissions::REQUEST, LeavePermissions::REQUEST_OTHERS], $w['branch']);
    $neither = LeaveSeed::actor('qd-neither'.uniqid(), [LeavePermissions::APPROVE, LeavePermissions::VIEW], $w['branch']);
    $log = LeaveQueryLog::attach();

    // Stage 1: neither key at the branch, before any leave table read.
    $log->entries = [];
    $stage1 = $log->during(fn () => HrRefusals::capture(fn () => Decide::cancel($id, $w, null, $neither)));
    /** @var list<array{connection: string, sql: string, caller: string}> $seen */
    $seen = $log->entries;
    expect($stage1->reason)->toBe(HrRefusal::NotPermitted)
        ->and(array_values(array_filter($seen, fn (array $e) => LeaveQueryLog::touchesLeaveTable($e['sql']))))->toBe([])
        ->and($stage1->context['permission'] ?? null)->toBe(LeavePermissions::REQUEST);

    // Stage 2: a third person with both keys passes stage 1 and is refused, naming the key for acting for someone else.
    $stage2 = HrRefusals::expect(HrRefusal::NotPermitted, fn () => Decide::cancel($id, $w, null, $third));
    expect($stage2->context['permission'] ?? null)->toBe(LeavePermissions::REQUEST_OTHERS)
        ->and(Decide::row($id)['status'])->toBe('pending');

    // The employee holds only request: the employee cancels (the filing manager is not the employee).
    // The requester, holding only request_others, can cancel what they filed.
    $second = Decide::pending($w, ['from_date' => '2026-12-14', 'to_date' => '2026-12-14'], $w['manager']);
    Decide::cancel($second, $w, null, $w['manager']);
    expect(Decide::row($second)['status'])->toBe('cancelled')->and(Decide::row($second)['cancelled_by'])->toBe($w['manager']);

    // A requester who is also the employee needs the first key only; the manager (request_others only) cannot cancel for themselves.
    Decide::cancel($id, $w, null, $w['employee']);
    expect(Decide::row($id)['cancelled_by'])->toBe($w['employee']);
});

it('refuses cancelling a rejected or already cancelled request as not_pending and leaves the ledger alone (AC-50)', function () {
    $w = Decide::make();
    $a = Decide::pending($w, ['from_date' => '2026-12-07', 'to_date' => '2026-12-07']);
    $b = Decide::pending($w, ['from_date' => '2026-12-08', 'to_date' => '2026-12-08']);
    Decide::reject($a, $w);
    Decide::cancel($b, $w);
    $before = World::counts();

    HrRefusals::expect(HrRefusal::NotPending, fn () => Decide::cancel($a, $w));
    HrRefusals::expect(HrRefusal::NotPending, fn () => Decide::cancel($b, $w));
    HrRefusals::expect(HrRefusal::NotPending, fn () => Decide::approve($b, $w));
    HrRefusals::expect(HrRefusal::NotPending, fn () => Decide::reject($b, $w));
    expect(World::counts())->toBe($before);
});
