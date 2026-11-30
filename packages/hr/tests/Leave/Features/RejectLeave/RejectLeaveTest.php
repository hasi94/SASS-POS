<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features\RejectLeave;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Leave\Features\RejectLeave\RejectLeave;
use Flexipos\Hr\Leave\Features\RejectLeave\RejectLeaveHandler;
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
| T-044 plan step 14 - RejectLeave (AC-49, AC-47, AC-17, AC-64)
|--------------------------------------------------------------------------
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

it('rejects with a note: the hold is released, the balance returns to its starting value, and the audit row has no note (AC-49)', function () {
    $w = World::make();
    $start = World::figures($w);
    $id = World::pending($w);

    expect(World::figures($w)['available'])->toBe(7.0);

    LeaveSeed::fixClock('2026-11-11 10:00:00.000');
    World::reject($id, $w, 'Peak week for the shop floor.');

    expect(World::figures($w))->toBe($start)
        ->and(World::kinds($id))->toBe(['hold', 'release'])
        ->and(World::row($id))->toMatchArray([
            'status' => 'rejected', 'decided_by' => $w['approver'], 'decided_at' => '2026-11-11 10:00:00.000',
            'decision_note' => 'Peak week for the shop floor.', 'cancelled_by' => null, 'cancel_note' => null,
        ])
        ->and(LeaveLedgerCheck::mismatches())->toBe([]);

    $rejected = array_values(array_filter(HrSeed::audit(), fn (array $row): bool => $row['action'] === 'leave_rejected'));

    expect($rejected)->toHaveCount(1)
        ->and($rejected[0]['subject_id'])->toBe($id)
        ->and(json_decode((string) $rejected[0]['after'], true)['status'])->toBe('rejected')
        ->and(json_encode($rejected[0]))->not->toContain('Peak week');
});

it('lets the same dates be requested again as a new request after a rejection (AC-49)', function () {
    $w = World::make();
    $id = World::pending($w);

    HrRefusals::expect(HrRefusal::Overlap, fn () => World::pending($w));

    World::reject($id, $w);

    expect(World::row(World::pending($w))['status'])->toBe('pending')
        ->and(World::figures($w)['available'])->toBe(7.0);
});

it('refuses a missing, short or long note naming decision_note, and a request that is not pending (AC-49)', function (mixed $note) {
    $w = World::make();
    $id = World::pending($w);

    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => app(RejectLeaveHandler::class)->handle(
        new RejectLeave($id, $w['branch'], $note, $w['approver']),
    ));

    expect($refused->field)->toBe('decision_note')
        ->and(World::row($id)['status'])->toBe('pending');
})->with([[null], [''], ['  '], ['ab'], [str_repeat('n', 501)], [7]]);

it('accepts the note bounds, three and five hundred characters after trimming (AC-49)', function () {
    $w = World::make();
    $a = World::pending($w);
    $b = World::pending($w, ['from_date' => '2026-12-14', 'to_date' => '2026-12-14']);

    World::reject($a, $w, '  abc  ');
    World::reject($b, $w, str_repeat('n', 500));

    expect(World::row($a)['decision_note'])->toBe('abc')
        ->and(strlen((string) World::row($b)['decision_note']))->toBe(500);
});

it('refuses a request that is not pending as not_pending, and the second rejection writes nothing (AC-49)', function () {
    $w = World::make();
    $id = World::pending($w);

    World::reject($id, $w);

    $counts = LeaveRequestWorld::counts();

    HrRefusals::expect(HrRefusal::NotPending, fn () => World::reject($id, $w, 'Again.', $w['other']));

    expect(LeaveRequestWorld::counts())->toBe($counts);
});

it('refuses the employee and the person who filed the request, and accepts another approver (AC-47)', function () {
    $w = World::make();
    $free = LeaveSeed::type('RJ-F'.uniqid(), ['requires_balance' => false, 'counts_as' => 'calendar_day']);
    $filer = LeaveSeed::actor('rj-filer'.uniqid(), [LeavePermissions::APPROVE], $w['branch']);
    $own = LeaveSeed::request($w['approver'], $free, $w['branch']);
    $filed = LeaveSeed::request($w['employee'], $free, $w['branch'], ['requested_by' => $filer, 'from_date' => '2026-12-21', 'to_date' => '2026-12-21', 'days' => '1.0000']);

    HrRefusals::expect(HrRefusal::SelfApproval, fn () => World::reject($own, $w));
    HrRefusals::expect(HrRefusal::SelfApproval, fn () => World::reject($filed, $w, 'Not yours to decide.', $filer));

    World::reject($filed, $w);

    expect(World::row($filed)['status'])->toBe('rejected')
        ->and(World::row($own)['status'])->toBe('pending');
});

it('refuses a holder at another branch, a missing or malformed branch, and an unknown or malformed request (AC-11)', function () {
    $w = World::make();
    $id = World::pending($w);
    $elsewhere = LeaveSeed::actor('rj-elsewhere'.uniqid(), [LeavePermissions::APPROVE], LeaveSeed::branch());

    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::reject($id, $w, 'Not this week.', $elsewhere));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::reject($id, $w, 'Not this week.', null, 'not-a-branch'));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::reject($id, $w, 'Not this week.', $w['approver'], LeaveSeed::branch()));
    HrRefusals::expect(HrRefusal::NotFound, fn () => World::reject('01HZZZZZZZZZZZZZZZZZZZZZZZ', $w));
    HrRefusals::expect(HrRefusal::Validation, fn () => World::reject('nope', $w));

    expect(World::row($id)['status'])->toBe('pending');
});

it('rejects the request of a leaver: it reads no employee standing (AC-49)', function (string $change) {
    $w = World::make();
    $id = World::pending($w);

    LeaveSeed::connection()->table('employees')->where('id', $w['employee'])->update(match ($change) {
        'deleted' => ['deleted_at' => LeaveSeed::NOW],
        default => ['status' => $change],
    });

    World::reject($id, $w);

    expect(World::row($id)['status'])->toBe('rejected')
        ->and(World::figures($w)['available'])->toBe(10.0);
})->with(['suspended', 'resigned', 'terminated', 'deleted']);

it('is never refused for a payroll-locked day, and works under a deactivated type (AC-49, AC-17, AC-54)', function () {
    $w = World::make();
    $id = World::pending($w);

    AttendanceSeed::day($w['employee'], '2026-12-08', ['is_locked' => true]);
    LeaveSeed::connection()->table('leave_types')->where('id', $w['type'])->update(['is_active' => false]);

    World::reject($id, $w);

    expect(World::row($id)['status'])->toBe('rejected');
});

it('writes no ledger entry for a type without a balance (AC-39)', function () {
    $w = World::make(['requires_balance' => false]);
    $id = World::pending($w);

    World::reject($id, $w);

    expect(World::row($id)['status'])->toBe('rejected')
        ->and(World::kinds($id))->toBe([]);
});

it('persists neither the status, the release nor the audit row when the audit write fails after them (AC-64)', function () {
    $w = World::make();
    $id = World::pending($w);
    $counts = LeaveRequestWorld::counts();
    $figures = World::figures($w);

    expect(fn () => HrFailingAudit::during(fn () => World::reject($id, $w)))->toThrow(RuntimeException::class)
        ->and(World::row($id)['status'])->toBe('pending')
        ->and(LeaveRequestWorld::counts())->toBe($counts)
        ->and(World::figures($w))->toBe($figures);

    World::reject($id, $w);

    expect(World::row($id)['status'])->toBe('rejected');
});

it('locks the employee and the approver ascending after one plain read, then the request, with the approver below and above (Ruling 4)', function (bool $approverFirst) {
    $first = LeaveSeed::employee('rj-first'.uniqid());
    $second = LeaveSeed::employee('rj-second'.uniqid());

    expect($first < $second)->toBeTrue();

    $w = World::make();
    $approver = $approverFirst ? $first : $second;
    $employee = $approverFirst ? $second : $first;

    LeaveSeed::grant($approver, [LeavePermissions::APPROVE], $w['branch']);

    $free = LeaveSeed::type('RJ-F'.uniqid(), ['requires_balance' => false, 'counts_as' => 'calendar_day']);
    $request = LeaveSeed::request($employee, $free, $w['branch'], ['requested_by' => $employee]);

    $log = AttendanceLockProbe::during(fn () => World::reject($request, $w, 'Not this week.', $approver));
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
