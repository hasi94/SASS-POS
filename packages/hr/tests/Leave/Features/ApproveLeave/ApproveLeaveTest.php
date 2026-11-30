<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features\ApproveLeave;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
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
| T-044 plan step 14 - ApproveLeave (AC-46 to AC-48, AC-54, AC-17, AC-64)
|--------------------------------------------------------------------------
|
| The request is three rostered days, 2026-12-07 to 2026-12-09, made through the
| real RequestLeave handler against ten funded days, so before approval pending
| is 3, taken 0 and available 7.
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

it('turns the hold into a taking and leaves available unchanged, with one audit row without a note (AC-46)', function () {
    $w = World::make();
    $id = World::pending($w);

    expect(World::figures($w))->toBe(['entitled' => 10.0, 'adjusted' => 0.0, 'taken' => 0.0, 'pending' => 3.0, 'available' => 7.0]);

    LeaveSeed::fixClock('2026-11-11 10:00:00.000');
    World::approve($id, $w);

    expect(World::figures($w))->toBe(['entitled' => 10.0, 'adjusted' => 0.0, 'taken' => 3.0, 'pending' => 0.0, 'available' => 7.0])
        ->and(World::kinds($id))->toBe(['hold', 'take', 'release'])
        ->and(World::row($id))->toMatchArray([
            'status' => 'approved', 'decided_by' => $w['approver'], 'decided_at' => '2026-11-11 10:00:00.000',
            'updated_at' => '2026-11-11 10:00:00.000', 'decision_note' => null, 'cancelled_by' => null,
        ])
        ->and(LeaveLedgerCheck::mismatches())->toBe([]);

    $take = LeaveSeed::connection()->table('leave_ledger_entries')->where('kind', 'take')->sole();
    $release = LeaveSeed::connection()->table('leave_ledger_entries')->where('kind', 'release')->sole();

    expect((float) $take->days)->toBe(-3.0)
        ->and((float) $release->days)->toBe(3.0)
        ->and($take->created_by)->toBe($w['approver']);

    $audit = HrSeed::audit();
    $approved = array_values(array_filter($audit, fn (array $row): bool => $row['action'] === 'leave_approved'));

    expect($approved)->toHaveCount(1)
        ->and($approved[0]['subject_type'])->toBe('leave_request')
        ->and($approved[0]['subject_id'])->toBe($id)
        ->and($approved[0]['actor_id'])->toBe($w['approver'])
        ->and(json_decode((string) $approved[0]['before'], true)['status'])->toBe('pending')
        ->and(json_decode((string) $approved[0]['after'], true)['status'])->toBe('approved');
});

it('refuses a second approval as not_pending and writes nothing (AC-46)', function () {
    $w = World::make();
    $id = World::pending($w);

    World::approve($id, $w);

    $before = [LeaveRequestWorld::counts(), World::figures($w)];

    $refused = HrRefusals::expect(HrRefusal::NotPending, fn () => World::approve($id, $w, $w['other']));

    expect($refused->field)->toBe('request_id')
        ->and([LeaveRequestWorld::counts(), World::figures($w)])->toBe($before);
});

it('refuses the employee and the person who filed the request, and accepts a third person (AC-47)', function () {
    $w = World::make();
    $employeeApprover = LeaveSeed::actor('dc-self'.uniqid(), [LeavePermissions::APPROVE], $w['branch']);
    $filer = LeaveSeed::actor('dc-filer'.uniqid(), [LeavePermissions::APPROVE], $w['branch']);

    $free = LeaveSeed::type('DC-F'.uniqid(), ['requires_balance' => false, 'counts_as' => 'calendar_day']);

    // Fixtures: one request of the approver's own, one filed for the employee by a manager who may also approve.
    $own = LeaveSeed::request($employeeApprover, $free, $w['branch']);
    $filed = LeaveSeed::request($w['employee'], $free, $w['branch'], ['requested_by' => $filer, 'from_date' => '2026-12-21', 'to_date' => '2026-12-21', 'days' => '1.0000']);

    HrRefusals::expect(HrRefusal::SelfApproval, fn () => World::approve($own, $w, $employeeApprover));
    HrRefusals::expect(HrRefusal::SelfApproval, fn () => World::approve($filed, $w, $filer));

    expect(World::row($own)['status'])->toBe('pending')
        ->and(World::row($filed)['status'])->toBe('pending');

    // A different manager approves the same request, and a third person approves the approver's own.
    World::approve($filed, $w, $w['approver']);
    World::approve($own, $w, $w['other']);

    expect(World::row($filed)['status'])->toBe('approved')
        ->and(World::row($own)['status'])->toBe('approved');
});

it('refuses a holder at another branch as not_permitted, and a company-wide holder passes at any branch (AC-47, AC-11)', function () {
    $w = World::make();
    $elsewhere = LeaveSeed::actor('dc-elsewhere'.uniqid(), [LeavePermissions::APPROVE], LeaveSeed::branch());
    $wide = LeaveSeed::actor('dc-wide'.uniqid(), [LeavePermissions::APPROVE]);
    $id = World::pending($w);

    foreach ([null, 'not-a-branch', LeaveSeed::branch()] as $branch) {
        $refused = HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::approve($id, $w, $elsewhere, $branch ?? ''));

        expect($refused->context)->toBe(['permission' => LeavePermissions::APPROVE]);
    }

    // The right branch for the request, asked of a holder who has only another one.
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::approve($id, $w, $elsewhere));

    // A holder at the stated branch who states another branch than the request's: not permitted, and nothing changes.
    $stated = LeaveSeed::branch();
    $both = LeaveSeed::actor('dc-both'.uniqid(), [LeavePermissions::APPROVE]);

    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::approve($id, $w, $both, $stated));

    expect(World::row($id)['status'])->toBe('pending');

    World::approve($id, $w, $wide);

    expect(World::row($id)['status'])->toBe('approved');
});

it('returns the earlier of two adjacent refusals, for every pair (AC-48)', function () {
    $w = World::make();
    $id = World::pending($w);
    $ghost = '01HZZZZZZZZZZZZZZZZZZZZZZZ';

    // permission, then shape
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::approve('not-an-id', $w, LeaveSeed::nobody()));

    // shape, then the request existing
    HrRefusals::expect(HrRefusal::Validation, fn () => World::approve('not-an-id', $w));
    HrRefusals::expect(HrRefusal::NotFound, fn () => World::approve($ghost, $w));

    // the request existing, then its branch: an approver at the wrong branch, for a request that exists, is not permitted
    $elsewhere = LeaveSeed::actor('dc-elsewhere'.uniqid(), [LeavePermissions::APPROVE]);
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::approve($id, $w, $elsewhere, LeaveSeed::branch()));

    // branch, then pending: a request already decided, asked at the wrong branch
    LeaveSeed::connection()->table('leave_requests')->where('id', $id)->update(['status' => 'rejected']);
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::approve($id, $w, $elsewhere, LeaveSeed::branch()));

    // pending, then the third-person rule: the approver is the employee, and the request is not pending
    $self = LeaveSeed::request($w['approver'], $w['calendar'], $w['branch'], ['status' => 'approved', 'from_date' => '2026-12-21', 'to_date' => '2026-12-21']);
    HrRefusals::expect(HrRefusal::NotPending, fn () => World::approve($self, $w));

    // the third-person rule, then the employee standing: the approver is the employee
    $mine = LeaveSeed::request($w['approver'], $w['calendar'], $w['branch'], ['from_date' => '2026-12-28', 'to_date' => '2026-12-28']);
    HrRefusals::expect(HrRefusal::SelfApproval, fn () => World::approve($mine, $w));
});

it('returns the employee gone before the employee not acting, and not acting before the overlap and the lock (AC-48)', function () {
    $w = World::make();
    $id = World::pending($w);
    $planted = LeaveSeed::request($w['employee'], $w['calendar'], $w['branch'], ['from_date' => '2026-12-08', 'to_date' => '2026-12-08', 'days' => '1.0000']);
    AttendanceSeed::day($w['employee'], '2026-12-07', ['is_locked' => true]);

    // locked and overlapping and suspended and deleted: the employee gone comes first.
    LeaveSeed::connection()->table('employees')->where('id', $w['employee'])->update(['status' => 'suspended', 'deleted_at' => LeaveSeed::NOW]);
    HrRefusals::expect(HrRefusal::NotFound, fn () => World::approve($id, $w));

    LeaveSeed::connection()->table('employees')->where('id', $w['employee'])->update(['deleted_at' => null]);
    HrRefusals::expect(HrRefusal::EmployeeNotActive, fn () => World::approve($id, $w));

    LeaveSeed::connection()->table('employees')->where('id', $w['employee'])->update(['status' => 'active']);
    HrRefusals::expect(HrRefusal::Overlap, fn () => World::approve($id, $w));

    LeaveSeed::connection()->table('leave_requests')->where('id', $planted)->update(['status' => 'cancelled']);
    HrRefusals::expect(HrRefusal::DayLocked, fn () => World::approve($id, $w));

    AttendanceSeed::connection()->table('attendance_days')->update(['is_locked' => false]);
    World::approve($id, $w);

    expect(World::row($id)['status'])->toBe('approved');
});

it('judges the overlap against the employee\'s other active requests: a rejected, a cancelled or an abutting one does not block (AC-48, D-44)', function (string $status, int $from, int $to, bool $blocks) {
    $w = World::make();
    $id = World::pending($w);
    LeaveSeed::request($w['employee'], $w['calendar'], $w['branch'], [
        'status' => $status, 'from_date' => '2026-12-'.str_pad((string) $from, 2, '0', STR_PAD_LEFT), 'to_date' => '2026-12-'.str_pad((string) $to, 2, '0', STR_PAD_LEFT),
    ]);

    if ($blocks) {
        $refused = HrRefusals::expect(HrRefusal::Overlap, fn () => World::approve($id, $w));

        expect($refused->field)->toBe('request_id')
            ->and(World::row($id)['status'])->toBe('pending')
            ->and(World::kinds($id))->toBe(['hold']);

        return;
    }

    World::approve($id, $w);

    expect(World::row($id)['status'])->toBe('approved');
})->with([
    'a pending request over one date' => ['pending', 9, 9, true],
    'an approved request over two dates' => ['approved', 8, 10, true],
    'a rejected request over the same dates' => ['rejected', 7, 9, false],
    'a cancelled request over the same dates' => ['cancelled', 7, 9, false],
    'a pending request that only abuts the range' => ['pending', 10, 11, false],
]);

it('does not re-check the balance: a balance adjusted below the held amount does not stop an approval (AC-48, D-20)', function () {
    $w = World::make();
    $id = World::pending($w);

    LeaveSeed::entry($w['employee'], $w['type'], 'adjustment', '-8.0000', ['note' => 'Correction']);
    LeaveSeed::connection()->table('leave_balances')->where('leave_type_id', $w['type'])->update(['adjusted' => '-8.0000', 'available' => '-1.0000']);

    World::approve($id, $w);

    expect(World::row($id)['status'])->toBe('approved')
        ->and(World::figures($w)['available'])->toBe(-1.0)
        ->and(World::figures($w)['taken'])->toBe(3.0)
        ->and(LeaveLedgerCheck::mismatches())->toBe([]);
});

it('accepts a late approval after the dates began, and works on a request made under a type since deactivated (AC-48, AC-17)', function () {
    $w = World::make();
    $id = World::pending($w);

    LeaveSeed::fixClock('2026-12-08 09:00:00.000');
    LeaveSeed::connection()->table('leave_types')->where('id', $w['type'])->update(['is_active' => false]);

    World::approve($id, $w);

    expect(World::row($id)['status'])->toBe('approved')
        ->and(World::figures($w)['taken'])->toBe(3.0);
});

it('leaves a soft-deleted employee\'s request pending, refuses to approve it, and lets it be rejected (AC-48, AC-49)', function () {
    $w = World::make();
    $id = World::pending($w);

    LeaveSeed::connection()->table('employees')->where('id', $w['employee'])->update(['deleted_at' => LeaveSeed::NOW]);

    HrRefusals::expect(HrRefusal::NotFound, fn () => World::approve($id, $w));

    expect(World::row($id)['status'])->toBe('pending');

    World::reject($id, $w);

    expect(World::row($id)['status'])->toBe('rejected');
});

it('refuses on a payroll-locked day in the range and succeeds after unlock; another employee\'s or an outside locked day does not block (AC-54)', function () {
    $w = World::make();
    $other = LeaveSeed::employee('dc-other-emp'.uniqid());
    $id = World::pending($w);
    AttendanceSeed::day($other, '2026-12-08', ['is_locked' => true]);
    AttendanceSeed::day($w['employee'], '2026-12-10', ['is_locked' => true]);
    $inside = AttendanceSeed::day($w['employee'], '2026-12-08', ['is_locked' => true]);

    $refused = HrRefusals::expect(HrRefusal::DayLocked, fn () => World::approve($id, $w));

    expect($refused->field)->toBe('request_id')
        ->and(World::row($id)['status'])->toBe('pending')
        ->and(World::kinds($id))->toBe(['hold']);

    AttendanceSeed::connection()->table('attendance_days')->where('id', $inside)->update(['is_locked' => false]);

    World::approve($id, $w);

    expect(World::row($id)['status'])->toBe('approved');
});

it('writes no ledger entry for a type without a balance and still approves (AC-39)', function () {
    $w = World::make(['requires_balance' => false]);
    $id = World::pending($w);

    World::approve($id, $w);

    expect(World::row($id)['status'])->toBe('approved')
        ->and(World::kinds($id))->toBe([])
        ->and(LeaveSeed::count('leave_ledger_entries'))->toBe(1);
});

it('refuses an unknown request and a malformed id, and never reads the target before the permission (AC-11)', function () {
    $w = World::make();

    HrRefusals::expect(HrRefusal::NotFound, fn () => World::approve('01HZZZZZZZZZZZZZZZZZZZZZZZ', $w));
    HrRefusals::expect(HrRefusal::Validation, fn () => World::approve('nope', $w));

    $refused = HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::approve('nope', $w, LeaveSeed::actor('dc-viewer'.uniqid(), [LeavePermissions::VIEW, LeavePermissions::REQUEST])));

    expect($refused->context)->toBe(['permission' => LeavePermissions::APPROVE]);
});

it('persists neither the status, the ledger entries, the balance nor the audit row when the audit write fails after them (AC-64)', function () {
    $w = World::make();
    $id = World::pending($w);
    $counts = LeaveRequestWorld::counts();
    $figures = World::figures($w);

    expect(fn () => HrFailingAudit::during(fn () => World::approve($id, $w)))->toThrow(RuntimeException::class)
        ->and(World::row($id)['status'])->toBe('pending')
        ->and(LeaveRequestWorld::counts())->toBe($counts)
        ->and(World::figures($w))->toBe($figures);

    World::approve($id, $w);

    expect(World::row($id)['status'])->toBe('approved')
        ->and(LeaveRequestWorld::counts()['leave_ledger_entries'])->toBe($counts['leave_ledger_entries'] + 2);
});

it('locks the employee and the approver ascending after one plain read, then the request, with the approver below and above (Ruling 4)', function (bool $approverFirst) {
    $first = LeaveSeed::employee('dc-first'.uniqid());
    $second = LeaveSeed::employee('dc-second'.uniqid());

    expect($first < $second)->toBeTrue();

    $w = World::make();
    $approver = $approverFirst ? $first : $second;
    $employee = $approverFirst ? $second : $first;

    LeaveSeed::grant($approver, [LeavePermissions::APPROVE], $w['branch']);

    $free = LeaveSeed::type('DC-F'.uniqid(), ['requires_balance' => false, 'counts_as' => 'calendar_day']);
    $request = LeaveSeed::request($employee, $free, $w['branch'], ['requested_by' => $employee, 'from_date' => '2026-12-21', 'to_date' => '2026-12-21', 'days' => '1.0000']);

    $log = AttendanceLockProbe::during(fn () => World::approve($request, $w, $approver));
    $inside = AttendanceLockProbe::inTransaction($log);

    // The one discovery read comes before the transaction and is not a locking read.
    $before = array_slice($log, 0, (int) array_search(AttendanceLockProbe::BEGIN, $log, true));
    $reads = array_values(array_filter($before, fn (string $sql): bool => str_contains($sql, '"leave_requests"')));

    expect($reads)->toHaveCount(1)
        ->and($reads[0])->not->toContain(LockMarkingGrammar::FOR_UPDATE)
        ->and($inside[0])->toContain('"employees"')->and($inside[0])->toContain(LockMarkingGrammar::FOR_UPDATE)->and($inside[0])->toContain($first)
        ->and($inside[1])->toContain('"employees"')->and($inside[1])->toContain(LockMarkingGrammar::FOR_UPDATE)->and($inside[1])->toContain($second)
        // W-2: the type is read, shared, right after the employee lock and before the request is locked, so a type writer
        // (the type row exclusively, then the requests that name it) and this decision meet at the type, never in a cycle.
        ->and($inside[2])->toContain('"leave_types"')->and($inside[2])->toContain(LockMarkingGrammar::SHARED)->and($inside[2])->toContain($free)
        ->and($inside[3])->toContain('"leave_requests"')->and($inside[3])->toContain(LockMarkingGrammar::FOR_UPDATE);

    foreach (['leave_ledger_entries', 'leave_balances', 'attendance_days'] as $table) {
        $at = AttendanceLockProbe::firstOn($inside, $table);

        expect([$table => $at === null || $at >= 4])->toBe([$table => true]);
    }

    // The type is read once: it is not read again after the request is locked.
    expect(count(array_filter($inside, static fn (string $sql): bool => str_contains($sql, 'from "leave_types"'))))->toBe(1);
})->with([
    'the approver\'s id below the employee\'s' => [true],
    'the approver\'s id above the employee\'s' => [false],
]);
