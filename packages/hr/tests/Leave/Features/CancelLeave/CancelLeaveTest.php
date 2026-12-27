<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features\CancelLeave;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Leave\Features\CancelLeave\CancelLeave;
use Flexipos\Hr\Leave\Features\CancelLeave\CancelLeaveHandler;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceLockProbe;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Attendance\Support\LockMarkingGrammar;
use Flexipos\Hr\Tests\Leave\Support\LeaveDecisionWorld as World;
use Flexipos\Hr\Tests\Leave\Support\LeaveLedgerCheck;
use Flexipos\Hr\Tests\Leave\Support\LeaveRequestWorld;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Support\HrFailingAudit;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use RuntimeException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 plan step 15 - CancelLeave (AC-50, AC-51, AC-11, AC-64)
|--------------------------------------------------------------------------
|
| The clock stands at Tuesday 2026-11-10 09:00 UTC, which is the same date in
| Asia/Colombo (UTC+05:30), the world's branch. Wednesday the 11th is tomorrow.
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

/**
 * Two rostered days starting tomorrow, approved.
 *
 * @param  array<string, string>  $w
 * @param  array<string, mixed>  $over
 */
function leaveCxApproved(array $w, array $over = []): string
{
    $id = World::pending($w, array_merge(['from_date' => '2026-11-11', 'to_date' => '2026-11-12'], $over));

    World::approve($id, $w);

    return $id;
}

it('cancels a pending request at any time, returns the hold and records who and when, without the note in the audit row (AC-50)', function () {
    $w = World::make();
    $start = World::figures($w);
    $id = World::pending($w);

    LeaveSeed::fixClock('2026-12-08 09:00:00.000');
    World::cancel($id, $w, 'Plans have changed.');

    expect(World::figures($w))->toBe($start)
        ->and(World::kinds($id))->toBe(['hold', 'release'])
        ->and(World::row($id))->toMatchArray([
            'status' => 'cancelled', 'cancelled_by' => $w['employee'], 'cancelled_at' => '2026-12-08 09:00:00.000',
            'cancel_note' => 'Plans have changed.', 'decided_by' => null, 'decision_note' => null,
        ])
        ->and(LeaveLedgerCheck::mismatches())->toBe([]);

    $cancelled = array_values(array_filter(HrSeed::audit(), fn (array $row): bool => $row['action'] === 'leave_cancelled'));

    expect($cancelled)->toHaveCount(1)
        ->and($cancelled[0]['subject_id'])->toBe($id)
        ->and(json_decode((string) $cancelled[0]['after'], true)['status'])->toBe('cancelled')
        ->and(json_encode($cancelled[0]))->not->toContain('Plans have changed');

    // Cancelled dates can be requested again (the clock goes back to before they began).
    LeaveSeed::fixClock();

    expect(World::pending($w) !== $id)->toBeTrue();
});

it('cancels approved leave that starts tomorrow with a restore, and refuses the same request starting today as leave_started (AC-50)', function () {
    $w = World::make();
    $tomorrow = leaveCxApproved($w);

    expect(World::figures($w)['taken'])->toBe(2.0);

    World::cancel($tomorrow, $w);

    expect(World::figures($w))->toBe(['entitled' => 10.0, 'adjusted' => 0.0, 'taken' => 0.0, 'pending' => 0.0, 'available' => 10.0])
        ->and(World::kinds($tomorrow))->toBe(['hold', 'take', 'release', 'restore'])
        ->and(World::row($tomorrow)['status'])->toBe('cancelled');

    $today = leaveCxApproved($w, ['from_date' => '2026-11-10', 'to_date' => '2026-11-10']);
    $counts = LeaveRequestWorld::counts();

    $refused = HrRefusals::expect(HrRefusal::LeaveStarted, fn () => World::cancel($today, $w));

    expect($refused->field)->toBe('request_id')
        ->and(LeaveRequestWorld::counts())->toBe($counts)
        ->and(World::row($today)['status'])->toBe('approved');

    // The same request one day earlier on the clock is cancelled.
    LeaveSeed::fixClock('2026-11-09 09:00:00.000');
    World::cancel($today, $w);

    expect(World::row($today)['status'])->toBe('cancelled')
        ->and(LeaveLedgerCheck::mismatches())->toBe([]);
});

it('moves the started boundary by one second at the branch\'s local midnight (AC-50, AC-66)', function () {
    $w = World::make();
    $id = leaveCxApproved($w);

    // Asia/Colombo is UTC+05:30: the 11th begins at 18:30 UTC on the 10th.
    LeaveSeed::fixClock('2026-11-10 18:30:00.000');

    HrRefusals::expect(HrRefusal::LeaveStarted, fn () => World::cancel($id, $w));

    LeaveSeed::fixClock('2026-11-10 18:29:59.000');
    World::cancel($id, $w);

    expect(World::row($id)['status'])->toBe('cancelled');
});

it('lets the filer cancel with request_others and the employee with request, each refused with only the other key (AC-50, Q-3)', function () {
    $w = World::make();
    $id = World::pending($w, [], $w['manager']);
    $employeeWithOthersOnly = LeaveSeed::actor('cx-others-only'.uniqid(), [LeavePermissions::REQUEST_OTHERS], $w['branch']);
    $filerWithOwnOnly = LeaveSeed::actor('cx-own-only'.uniqid(), [LeavePermissions::REQUEST], $w['branch']);

    // The filer must hold request_others; here the filer holds request only.
    LeaveSeed::connection()->table('leave_requests')->where('id', $id)->update(['requested_by' => $filerWithOwnOnly]);
    $refused = HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::cancel($id, $w, null, $filerWithOwnOnly));

    expect($refused->context)->toBe(['permission' => LeavePermissions::REQUEST_OTHERS]);

    // The employee must hold request; here the employee holds request_others only.
    $mine = LeaveSeed::request($employeeWithOthersOnly, $w['calendar'], $w['branch'], ['requested_by' => $employeeWithOthersOnly, 'from_date' => '2026-12-21', 'to_date' => '2026-12-21', 'days' => '1.0000']);
    $refused = HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::cancel($mine, $w, null, $employeeWithOthersOnly));

    expect($refused->context)->toBe(['permission' => LeavePermissions::REQUEST])
        ->and(World::row($id)['status'])->toBe('pending')
        ->and(World::row($mine)['status'])->toBe('pending');

    // The controls: the manager who filed it, and the employee, each with the right key, cancel.
    $again = World::pending($w, ['from_date' => '2026-12-14', 'to_date' => '2026-12-14'], $w['manager']);
    World::cancel($again, $w, null, $w['manager']);

    $second = World::pending($w, ['from_date' => '2026-12-15', 'to_date' => '2026-12-15'], $w['manager']);
    World::cancel($second, $w, null, $w['employee']);

    expect(World::row($again)['status'])->toBe('cancelled')
        ->and(World::row($second)['status'])->toBe('cancelled');
});

it('refuses a third person even holding both keys, at stage 2, and a holder of neither at stage 1 reading nothing (AC-50, AC-11, D-43)', function () {
    $w = World::make();
    $id = World::pending($w);
    $both = LeaveSeed::actor('cx-both'.uniqid(), [LeavePermissions::REQUEST, LeavePermissions::REQUEST_OTHERS], $w['branch']);
    $neither = LeaveSeed::actor('cx-neither'.uniqid(), [LeavePermissions::APPROVE, LeavePermissions::VIEW], $w['branch']);

    $refused = HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::cancel($id, $w, null, $both));

    expect($refused->context)->toBe(['permission' => LeavePermissions::REQUEST_OTHERS]);

    $statements = [];
    LeaveSeed::connection()->listen(function ($query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    $refused = HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::cancel($id, $w, null, $neither));

    expect($refused->context)->toBe(['permission' => LeavePermissions::REQUEST])
        ->and(array_values(array_filter($statements, fn (string $sql): bool => str_contains($sql, '"leave_'))))->toBe([])
        ->and(World::row($id)['status'])->toBe('pending');
});

it('refuses a rejected or cancelled request as not_pending (AC-50)', function (string $status) {
    $w = World::make();
    $id = World::pending($w);

    LeaveSeed::connection()->table('leave_requests')->where('id', $id)->update(['status' => $status]);

    $refused = HrRefusals::expect(HrRefusal::NotPending, fn () => World::cancel($id, $w));

    expect($refused->field)->toBe('request_id');
})->with(['rejected', 'cancelled']);

it('refuses a second cancellation and writes nothing, the unique key being only the backstop (AC-50)', function () {
    $w = World::make();
    $id = World::pending($w);

    World::cancel($id, $w);

    $counts = LeaveRequestWorld::counts();

    HrRefusals::expect(HrRefusal::NotPending, fn () => World::cancel($id, $w));

    expect(LeaveRequestWorld::counts())->toBe($counts);
});

it('refuses approved leave over a locked day as day_locked, never a pending request, and succeeds after unlock (AC-51)', function () {
    $w = World::make();
    $pending = World::pending($w, ['from_date' => '2026-12-14', 'to_date' => '2026-12-15']);
    $approved = leaveCxApproved($w);
    $locked = AttendanceSeed::dayUpdate($w['employee'], '2026-11-12', ['is_locked' => true]);
    AttendanceSeed::day($w['employee'], '2026-12-14', ['is_locked' => true]);

    $refused = HrRefusals::expect(HrRefusal::DayLocked, fn () => World::cancel($approved, $w));

    expect($refused->field)->toBe('request_id')
        ->and(World::row($approved)['status'])->toBe('approved');

    // A pending request has no payroll effect: its locked day does not stop it.
    World::cancel($pending, $w);

    expect(World::row($pending)['status'])->toBe('cancelled');

    AttendanceSeed::connection()->table('attendance_days')->where('id', $locked)->update(['is_locked' => false]);
    World::cancel($approved, $w);

    expect(World::row($approved)['status'])->toBe('cancelled');
});

it('judges leave_started before day_locked: a started approved request over a locked day is leave_started (AC-51, D-45)', function () {
    $w = World::make();
    $id = leaveCxApproved($w, ['from_date' => '2026-11-10', 'to_date' => '2026-11-10']);
    AttendanceSeed::dayUpdate($w['employee'], '2026-11-10', ['is_locked' => true]);

    HrRefusals::expect(HrRefusal::LeaveStarted, fn () => World::cancel($id, $w));
});

it('stores an optional note, accepts none, and refuses a short or long one naming cancel_note (AC-50)', function () {
    $w = World::make();
    $a = World::pending($w);
    $b = World::pending($w, ['from_date' => '2026-12-14', 'to_date' => '2026-12-14']);

    foreach (['ab', '  ', str_repeat('n', 501), 7] as $bad) {
        $refused = HrRefusals::expect(HrRefusal::Validation, fn () => World::cancel($a, $w, $bad));

        expect($refused->field)->toBe('cancel_note');
    }

    World::cancel($a, $w);
    World::cancel($b, $w, '  abc  ');

    expect(World::row($a)['cancel_note'])->toBeNull()
        ->and(World::row($b)['cancel_note'])->toBe('abc');
});

it('writes no ledger entry for a type without a balance (AC-39)', function () {
    $w = World::make(['requires_balance' => false]);
    $id = World::pending($w);

    World::cancel($id, $w);

    expect(World::row($id)['status'])->toBe('cancelled')
        ->and(World::kinds($id))->toBe([]);
});

it('cancels the pending request of an employee who has left: it reads no standing (AC-50)', function (string $change) {
    $w = World::make();
    $id = World::pending($w, [], $w['manager']);

    LeaveSeed::connection()->table('employees')->where('id', $w['employee'])->update($change === 'deleted' ? ['deleted_at' => LeaveSeed::NOW] : ['status' => $change]);

    World::cancel($id, $w, null, $w['manager']);

    expect(World::row($id)['status'])->toBe('cancelled');
})->with(['suspended', 'terminated', 'deleted']);

it('refuses a branch other than the request\'s, an unknown request and a malformed id (AC-50, AC-11)', function () {
    $w = World::make();
    $id = World::pending($w);
    $other = LeaveSeed::branch();
    $wide = LeaveSeed::actor('cx-wide'.uniqid(), [LeavePermissions::REQUEST]);

    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::cancel($id, $w, null, $w['employee'], $other));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::cancel($id, $w, null, $w['employee'], 'not-a-branch'));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::cancel($id, $w, null, $wide, $other));
    HrRefusals::expect(HrRefusal::NotFound, fn () => World::cancel('01HZZZZZZZZZZZZZZZZZZZZZZZ', $w));
    HrRefusals::expect(HrRefusal::Validation, fn () => World::cancel('nope', $w));

    expect(World::row($id)['status'])->toBe('pending');
});

it('persists neither the status, the reversal nor the audit row when the audit write fails after them (AC-64)', function () {
    $w = World::make();
    $id = leaveCxApproved($w);
    $counts = LeaveRequestWorld::counts();
    $figures = World::figures($w);

    expect(fn () => HrFailingAudit::during(fn () => World::cancel($id, $w)))->toThrow(RuntimeException::class)
        ->and(World::row($id)['status'])->toBe('approved')
        ->and(LeaveRequestWorld::counts())->toBe($counts)
        ->and(World::figures($w))->toBe($figures);

    World::cancel($id, $w);

    expect(World::row($id)['status'])->toBe('cancelled');
});

it('locks the employee and the actor ascending after one plain read, then the request, with the actor below and above (Ruling 4)', function (bool $actorFirst) {
    $first = LeaveSeed::employee('cx-first'.uniqid());
    $second = LeaveSeed::employee('cx-second'.uniqid());

    expect($first < $second)->toBeTrue();

    $w = World::make();
    $actor = $actorFirst ? $first : $second;
    $employee = $actorFirst ? $second : $first;

    LeaveSeed::grant($actor, [LeavePermissions::REQUEST_OTHERS], $w['branch']);

    $free = LeaveSeed::type('CX-F'.uniqid(), ['requires_balance' => false, 'counts_as' => 'calendar_day']);
    $request = LeaveSeed::request($employee, $free, $w['branch'], ['requested_by' => $actor]);

    $log = AttendanceLockProbe::during(fn () => app(CancelLeaveHandler::class)->handle(new CancelLeave($request, $w['branch'], null, $actor)));
    $inside = AttendanceLockProbe::inTransaction($log);
    $before = array_slice($log, 0, (int) array_search(AttendanceLockProbe::BEGIN, $log, true));
    $reads = array_values(array_filter($before, fn (string $sql): bool => str_contains($sql, '"leave_requests"')));

    expect($reads)->toHaveCount(1)
        ->and($reads[0])->not->toContain(LockMarkingGrammar::FOR_UPDATE)
        ->and($inside[0])->toContain('"employees"')->and($inside[0])->toContain(LockMarkingGrammar::FOR_UPDATE)->and($inside[0])->toContain($first)
        ->and($inside[1])->toContain('"employees"')->and($inside[1])->toContain(LockMarkingGrammar::FOR_UPDATE)->and($inside[1])->toContain($second)
        // W-2: the type, shared, before the request is locked (see the approval's probe).
        ->and($inside[2])->toContain('"leave_types"')->and($inside[2])->toContain(LockMarkingGrammar::SHARED)->and($inside[2])->toContain($free)
        ->and($inside[3])->toContain('"leave_requests"')->and($inside[3])->toContain(LockMarkingGrammar::FOR_UPDATE)
        ->and(count(array_filter($inside, static fn (string $sql): bool => str_contains($sql, 'from "leave_types"'))))->toBe(1);
})->with([
    'the actor\'s id below the employee\'s' => [true],
    'the actor\'s id above the employee\'s' => [false],
]);
