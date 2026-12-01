<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features\RevokeLeave;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Leave\Features\RevokeLeave\RevokeLeave;
use Flexipos\Hr\Leave\Features\RevokeLeave\RevokeLeaveHandler;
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
| T-044 plan step 15 - RevokeLeave (AC-52, AC-54, AC-47, AC-64)
|--------------------------------------------------------------------------
|
| The approved request is three rostered days, 2026-12-07 to 2026-12-09; the
| clock is moved to before it, to its first day, to its second and to after it.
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
 * @param  array<string, string>  $w
 */
function leaveRvApproved(array $w): string
{
    $id = World::pending($w);

    World::approve($id, $w);

    return $id;
}

it('revokes leave that has not started, is under way or is over, restoring the days, and keeps the note off the audit row (AC-52)', function (string $now) {
    $w = World::make();
    $id = leaveRvApproved($w);

    expect(World::figures($w)['taken'])->toBe(3.0);

    LeaveSeed::fixClock($now);
    World::revoke($id, $w, 'Cover is needed urgently.');

    expect(World::figures($w))->toBe(['entitled' => 10.0, 'adjusted' => 0.0, 'taken' => 0.0, 'pending' => 0.0, 'available' => 10.0])
        ->and(World::kinds($id))->toBe(['hold', 'take', 'release', 'restore'])
        ->and(World::row($id))->toMatchArray([
            'status' => 'cancelled', 'cancelled_by' => $w['approver'], 'cancelled_at' => $now,
            'cancel_note' => 'Cover is needed urgently.', 'decision_note' => null,
        ])
        ->and(LeaveLedgerCheck::mismatches())->toBe([]);

    $restore = LeaveSeed::connection()->table('leave_ledger_entries')->where('kind', 'restore')->sole();

    expect((float) $restore->days)->toBe(3.0)
        ->and($restore->request_id)->toBe($id);

    $revoked = array_values(array_filter(HrSeed::audit(), fn (array $row): bool => $row['action'] === 'leave_revoked'));

    expect($revoked)->toHaveCount(1)
        ->and($revoked[0]['subject_id'])->toBe($id)
        ->and(json_decode((string) $revoked[0]['before'], true)['status'])->toBe('approved')
        ->and(json_decode((string) $revoked[0]['after'], true)['status'])->toBe('cancelled')
        ->and(json_encode($revoked[0]))->not->toContain('Cover is needed');
})->with([
    'before it starts' => ['2026-11-12 09:00:00.000'],
    'on its first day' => ['2026-12-07 09:00:00.000'],
    'under way' => ['2026-12-08 09:00:00.000'],
    'over' => ['2026-12-20 09:00:00.000'],
]);

it('refuses the employee, the person who filed the request, and accepts a third person (AC-52, AC-47)', function () {
    $w = World::make();
    $free = LeaveSeed::type('RV-F'.uniqid(), ['requires_balance' => false, 'counts_as' => 'calendar_day']);
    $filer = LeaveSeed::actor('rv-filer'.uniqid(), [LeavePermissions::APPROVE], $w['branch']);
    $own = LeaveSeed::request($w['approver'], $free, $w['branch'], ['status' => 'approved']);
    $filed = LeaveSeed::request($w['employee'], $free, $w['branch'], ['status' => 'approved', 'requested_by' => $filer, 'from_date' => '2026-12-21', 'to_date' => '2026-12-21', 'days' => '1.0000']);

    HrRefusals::expect(HrRefusal::SelfApproval, fn () => World::revoke($own, $w));
    HrRefusals::expect(HrRefusal::SelfApproval, fn () => World::revoke($filed, $w, 'Cover is needed.', $filer));

    expect(World::row($own)['status'])->toBe('approved')
        ->and(World::row($filed)['status'])->toBe('approved');

    World::revoke($filed, $w);
    World::revoke($own, $w, 'Cover is needed.', $w['other']);

    expect(World::row($filed)['status'])->toBe('cancelled')
        ->and(World::row($own)['status'])->toBe('cancelled');
});

it('lets the approver of the leave revoke it: neither the requester nor the employee (AC-52)', function () {
    $w = World::make();
    $id = leaveRvApproved($w);

    World::revoke($id, $w, 'Cover is needed.', $w['approver']);

    expect(World::row($id)['status'])->toBe('cancelled');
});

it('refuses a request that is not approved as not_approved (AC-52)', function (string $status) {
    $w = World::make();
    $id = World::pending($w);

    LeaveSeed::connection()->table('leave_requests')->where('id', $id)->update(['status' => $status]);

    $refused = HrRefusals::expect(HrRefusal::NotApproved, fn () => World::revoke($id, $w));

    expect($refused->field)->toBe('request_id');
})->with(['pending', 'rejected', 'cancelled']);

it('refuses a second revocation and writes nothing (AC-52)', function () {
    $w = World::make();
    $id = leaveRvApproved($w);

    World::revoke($id, $w);

    $counts = LeaveRequestWorld::counts();

    HrRefusals::expect(HrRefusal::NotApproved, fn () => World::revoke($id, $w, 'Cover is needed.', $w['other']));

    expect(LeaveRequestWorld::counts())->toBe($counts);
});

it('refuses a payroll-locked day in the range as day_locked, and succeeds after unlock; others\' or outside days do not block (AC-54)', function () {
    $w = World::make();
    $other = LeaveSeed::employee('rv-other'.uniqid());
    $id = leaveRvApproved($w);
    AttendanceSeed::day($other, '2026-12-08', ['is_locked' => true]);
    AttendanceSeed::day($w['employee'], '2026-12-10', ['is_locked' => true]);
    $inside = AttendanceSeed::dayUpdate($w['employee'], '2026-12-09', ['is_locked' => true]);

    $refused = HrRefusals::expect(HrRefusal::DayLocked, fn () => World::revoke($id, $w));

    expect($refused->field)->toBe('request_id')
        ->and(World::row($id)['status'])->toBe('approved')
        ->and(World::kinds($id))->toBe(['hold', 'take', 'release']);

    AttendanceSeed::connection()->table('attendance_days')->where('id', $inside)->update(['is_locked' => false]);
    World::revoke($id, $w);

    expect(World::row($id)['status'])->toBe('cancelled');
});

it('refuses a missing or short note naming decision_note (AC-52)', function (mixed $note) {
    $w = World::make();
    $id = leaveRvApproved($w);

    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => app(RevokeLeaveHandler::class)->handle(
        new RevokeLeave($id, $w['branch'], $note, $w['approver']),
    ));

    expect($refused->field)->toBe('decision_note')
        ->and(World::row($id)['status'])->toBe('approved');
})->with([[null], [''], ['ab'], [str_repeat('n', 501)]]);

it('revokes the leave of an employee who has left: it reads no standing (AC-52)', function (string $change) {
    $w = World::make();
    $id = leaveRvApproved($w);

    LeaveSeed::connection()->table('employees')->where('id', $w['employee'])->update($change === 'deleted' ? ['deleted_at' => LeaveSeed::NOW] : ['status' => $change]);

    World::revoke($id, $w);

    expect(World::row($id)['status'])->toBe('cancelled');
})->with(['suspended', 'resigned', 'deleted']);

it('writes no ledger entry for a type without a balance (AC-39)', function () {
    $w = World::make(['requires_balance' => false]);
    $id = leaveRvApproved($w);

    World::revoke($id, $w);

    expect(World::row($id)['status'])->toBe('cancelled')
        ->and(World::kinds($id))->toBe([]);
});

it('refuses a holder at another branch, a malformed branch and an unknown or malformed request (AC-11)', function () {
    $w = World::make();
    $id = leaveRvApproved($w);
    $elsewhere = LeaveSeed::actor('rv-elsewhere'.uniqid(), [LeavePermissions::APPROVE], LeaveSeed::branch());

    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::revoke($id, $w, 'Cover is needed.', $elsewhere));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::revoke($id, $w, 'Cover is needed.', null, 'not-a-branch'));
    HrRefusals::expect(HrRefusal::NotFound, fn () => World::revoke('01HZZZZZZZZZZZZZZZZZZZZZZZ', $w));
    HrRefusals::expect(HrRefusal::Validation, fn () => World::revoke('nope', $w));

    expect(World::row($id)['status'])->toBe('approved');
});

it('persists neither the status, the restore nor the audit row when the audit write fails after them (AC-64)', function () {
    $w = World::make();
    $id = leaveRvApproved($w);
    $counts = LeaveRequestWorld::counts();
    $figures = World::figures($w);

    expect(fn () => HrFailingAudit::during(fn () => World::revoke($id, $w)))->toThrow(RuntimeException::class)
        ->and(World::row($id)['status'])->toBe('approved')
        ->and(LeaveRequestWorld::counts())->toBe($counts)
        ->and(World::figures($w))->toBe($figures);

    World::revoke($id, $w);

    expect(World::row($id)['status'])->toBe('cancelled');
});

it('locks the employee and the approver ascending after one plain read, then the request, with the approver below and above (Ruling 4)', function (bool $approverFirst) {
    $first = LeaveSeed::employee('rv-first'.uniqid());
    $second = LeaveSeed::employee('rv-second'.uniqid());

    expect($first < $second)->toBeTrue();

    $w = World::make();
    $approver = $approverFirst ? $first : $second;
    $employee = $approverFirst ? $second : $first;

    LeaveSeed::grant($approver, [LeavePermissions::APPROVE], $w['branch']);

    $free = LeaveSeed::type('RV-F'.uniqid(), ['requires_balance' => false, 'counts_as' => 'calendar_day']);
    $request = LeaveSeed::request($employee, $free, $w['branch'], ['status' => 'approved', 'requested_by' => $employee]);

    $log = AttendanceLockProbe::during(fn () => World::revoke($request, $w, 'Cover is needed.', $approver));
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
    'the approver\'s id below the employee\'s' => [true],
    'the approver\'s id above the employee\'s' => [false],
]);
