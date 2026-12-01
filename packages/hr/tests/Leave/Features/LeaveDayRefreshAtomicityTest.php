<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Attendance\Rows\DayRows;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceClockWorld;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceLeaveWorld;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceLockProbe;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Attendance\Support\LockMarkingGrammar;
use Flexipos\Hr\Tests\Leave\Support\LeaveDecisionWorld as World;
use Flexipos\Hr\Tests\Leave\Support\LeaveQueryLog;
use Flexipos\Hr\Tests\Leave\Support\LeaveRequestWorld;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Support\HrFailingAudit;
use Flexipos\Hr\Tests\Support\HrRefusals;
use RuntimeException;
use Tests\TestCase;
use Throwable;

/*
|--------------------------------------------------------------------------
| T-045 plan step 8 - the refresh is part of the decision (AC-30, AC-32, AC-47
| construction, AC-49, AC-52, lesson 4)
|--------------------------------------------------------------------------
|
| The status change, the ledger entries, the day refresh and the audit row are
| one transaction, with the refresh after the request's status update and before
| the audit row. A failure anywhere rolls all of it back; a refresh that cannot
| compute a day fails the decision with an error, not a refusal. Order does not
| matter between an approval and a clock event. The decision needs the leave key
| and no attendance key.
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
 * What a decision writes, as one value to compare before and after: the leave rows, the day rows, the punches and the audit rows.
 *
 * @return array<string, mixed>
 */
function ldaState(): array
{
    return [
        'counts' => LeaveRequestWorld::counts(),
        'requests' => LeaveSeed::snapshot('leave_requests'),
        'ledger' => LeaveSeed::snapshot('leave_ledger_entries'),
        'balances' => LeaveSeed::snapshot('leave_balances'),
        'days' => AttendanceSeed::snapshot('attendance_days'),
        'overtime' => AttendanceSeed::snapshot('overtime_records'),
        'audit' => LeaveSeed::snapshot('audit_logs'),
    ];
}

/**
 * Approve the request and give the world an approved one, as a decision a later case can undo.
 *
 * @param  array<string, string>  $w
 */
function ldaApproved(array $w, string $from = '2026-12-07', string $to = '2026-12-09'): string
{
    $id = World::pending($w, ['from_date' => $from, 'to_date' => $to]);

    World::approve($id, $w);

    return $id;
}

it('rolls the whole decision back when the audit row fails after the day rows were written, and persists all without the failure (AC-30)', function () {
    $w = World::make();
    $id = World::pending($w);
    $before = ldaState();

    // A failing audit trail records the row and then throws: the day rows were written before it, so they must go too.
    expect(fn () => HrFailingAudit::during(fn () => World::approve($id, $w)))->toThrow(RuntimeException::class, 'forced failure');

    expect(ldaState())->toBe($before)
        ->and(World::row($id)['status'])->toBe('pending')
        ->and(AttendanceSeed::count('attendance_days'))->toBe(0);

    // Control: the same approval without the failure persists the status, the ledger, the audit row and the three days.
    World::approve($id, $w);

    expect(World::row($id)['status'])->toBe('approved')
        ->and(array_keys(AttendanceLeaveWorld::rows($w['employee'])))->toBe(['2026-12-07', '2026-12-08', '2026-12-09'])
        ->and(LeaveSeed::count('audit_logs'))->toBe($before['counts']['audit_logs'] + 1);
});

it('rolls back an approved cancellation and a revocation the same way: the request stays approved and the days stay (AC-30)', function (string $decision) {
    $w = World::make();
    $id = ldaApproved($w);
    $before = ldaState();

    $run = fn () => $decision === 'cancel' ? World::cancel($id, $w) : World::revoke($id, $w);

    expect(fn () => HrFailingAudit::during($run))->toThrow(RuntimeException::class, 'forced failure');

    expect(ldaState())->toBe($before)
        ->and(World::row($id)['status'])->toBe('approved')
        ->and(AttendanceSeed::count('attendance_days'))->toBe(3);

    // Control: without the failure the request is cancelled and the three future rows are removed.
    $run();

    expect(World::row($id)['status'])->toBe('cancelled')
        ->and(AttendanceSeed::count('attendance_days'))->toBe(0);
})->with([
    'the cancellation of approved leave' => ['cancel'],
    'a revocation' => ['revoke'],
]);

it('fails a decision closed, with an error and not a refusal, when the day gateway fails inside the refresh (AC-30)', function () {
    $w = World::make();
    $id = World::pending($w);
    $before = ldaState();

    app()->bind(DayRows::class, fn () => new class(app(TenantConnection::class)) extends DayRows
    {
        public function insert(array $row): void
        {
            throw new RuntimeException('forced failure inside the refresh');
        }
    });

    $caught = null;

    try {
        World::approve($id, $w);
    } catch (Throwable $thrown) {
        $caught = $thrown;
    }

    expect($caught)->toBeInstanceOf(RuntimeException::class)
        ->and($caught)->not->toBeInstanceOf(HrRefused::class)
        ->and($caught?->getMessage())->toBe('forced failure inside the refresh')
        ->and(ldaState())->toBe($before)
        ->and(World::row($id)['status'])->toBe('pending');
});

it('fails a decision closed when a day with punches sits at a branch whose zone cannot be read: no fallback zone (AC-30, D-20)', function () {
    $w = World::make();
    $id = World::pending($w);

    // A punch on a date of the request, at a branch that has no timezone left to read.
    $elsewhere = AttendanceSeed::branch();
    AttendanceSeed::punch($w['employee'], $elsewhere, 'clock_in', '2026-12-08T03:30:00Z', '2026-12-08');
    AttendanceSeed::connection()->table('branches')->where('id', $elsewhere)->update(['timezone' => '']);

    $before = ldaState();
    $caught = null;

    try {
        World::approve($id, $w);
    } catch (Throwable $thrown) {
        $caught = $thrown;
    }

    // An error, not a refusal; nothing persists; the request is as it was.
    expect($caught)->not->toBeNull()
        ->and($caught)->not->toBeInstanceOf(HrRefused::class)
        ->and(ldaState())->toBe($before)
        ->and(World::row($id)['status'])->toBe('pending');

    // Control: with the zone back the same approval succeeds.
    AttendanceSeed::connection()->table('branches')->where('id', $elsewhere)->update(['timezone' => 'Asia/Colombo']);
    World::approve($id, $w);

    expect(World::row($id)['status'])->toBe('approved')
        ->and(AttendanceLeaveWorld::row($w['employee'], '2026-12-08'))->toMatchArray(['status' => 'on_leave', 'needs_review' => 1, 'review_reason' => 'worked_on_leave']);
});

it('gives the same day whether the approval or the clock-in came first, in every column but its own, and another employee is unchanged (AC-32)', function () {
    $w = World::make();
    $branch = $w['branch'];
    $shift = $w['shift'];

    $second = LeaveSeed::actor('lda-second'.uniqid(), [LeavePermissions::REQUEST, AttendancePermissions::ATTENDANCE_CLOCK], $branch);
    $bystander = LeaveSeed::actor('lda-bystander'.uniqid(), [AttendancePermissions::ATTENDANCE_CLOCK], $branch);
    AttendanceSeed::grant($w['employee'], [AttendancePermissions::ATTENDANCE_CLOCK], $branch);
    AttendanceSeed::assignment($second, $shift, ['weekdays' => [1, 2, 3, 4, 5]]);
    AttendanceSeed::assignment($bystander, $shift, ['weekdays' => [1, 2, 3, 4, 5]]);
    LeaveRequestWorld::fund($second, $w['type'], '10.0000');

    $one = World::pending($w, ['from_date' => '2026-12-08', 'to_date' => '2026-12-08']);
    $two = LeaveRequestWorld::send(['employee_id' => $second, 'leave_type_id' => $w['type'], 'branch_id' => $branch, 'from_date' => '2026-12-08', 'to_date' => '2026-12-08'], $second)->id;

    $workDay = static function (string $worker) use ($branch): void {
        foreach (['clock_in' => '03:30', 'break_start' => '06:30', 'break_end' => '07:00', 'clock_out' => '11:30'] as $type => $time) {
            AttendanceClockWorld::at('2026-12-08T'.$time.':00Z');
            AttendanceClockWorld::send(AttendanceClockWorld::web($worker, $branch, $type), $worker);
        }
    };

    // First: the approval, then the day's punches. Second: the day's punches, then the approval.
    World::approve($one, $w);
    $workDay($w['employee']);
    $workDay($second);
    $workDay($bystander);

    $bystanderDay = AttendanceLeaveWorld::row($bystander, '2026-12-08');

    AttendanceClockWorld::at('2026-12-08T12:00:00Z');
    World::approve($two, $w);

    $a = AttendanceLeaveWorld::row($w['employee'], '2026-12-08');
    $b = AttendanceLeaveWorld::row($second, '2026-12-08');

    // Both are on leave and flagged, and everything but the request each names is the same row.
    expect($a)->toMatchArray(['status' => 'on_leave', 'needs_review' => 1, 'review_reason' => 'worked_on_leave', 'worked_minutes' => 450, 'leave_request_id' => $one])
        ->and($b)->toMatchArray(['status' => 'on_leave', 'needs_review' => 1, 'review_reason' => 'worked_on_leave', 'worked_minutes' => 450, 'leave_request_id' => $two])
        ->and(array_diff_key((array) $a, ['leave_request_id' => 0]))->toBe(array_diff_key((array) $b, ['leave_request_id' => 0]))
        // The colleague with no leave is untouched by either approval.
        ->and(AttendanceLeaveWorld::row($bystander, '2026-12-08'))->toBe($bystanderDay)
        ->and($bystanderDay)->toMatchArray(['leave_request_id' => null, 'needs_review' => 0]);
});

it('lets a holder of only the leave key complete an approval and a revocation, and refuses a holder of every attendance key (AC-49)', function () {
    $w = World::make();
    $only = LeaveSeed::actor('lda-only'.uniqid(), [LeavePermissions::APPROVE], $w['branch']);
    $everyAttendanceKey = LeaveSeed::actor('lda-att'.uniqid(), AttendanceSeed::allKeys(), $w['branch']);
    $id = World::pending($w);

    // Every attendance key and not the leave key: refused, with nothing written to leave or attendance.
    $before = ldaState();
    $refused = HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::approve($id, $w, $everyAttendanceKey));

    expect($refused->reason)->toBe(HrRefusal::NotPermitted)
        ->and(ldaState())->toBe($before);

    // The leave key alone is enough: the decision completes and the days refresh.
    World::approve($id, $w, $only);

    expect(World::row($id)['status'])->toBe('approved')
        ->and(array_keys(AttendanceLeaveWorld::rows($w['employee'])))->toBe(['2026-12-07', '2026-12-08', '2026-12-09']);

    $approved = ldaState();

    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::revoke($id, $w, 'Cover is needed.', $everyAttendanceKey));

    expect(ldaState())->toBe($approved);

    World::revoke($id, $w, 'Cover is needed.', $only);

    expect(World::row($id)['status'])->toBe('cancelled')
        ->and(AttendanceLeaveWorld::rows($w['employee']))->toBe([]);
});

it('changes no punch, void, correction or employee column in any decision, and accepts the clock events on a leave day (AC-52)', function () {
    $w = World::make();
    $id = World::pending($w);

    AttendanceSeed::grant($w['employee'], [AttendancePermissions::ATTENDANCE_CLOCK], $w['branch']);

    $in = AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-12-08T03:30:00Z', '2026-12-08');
    $correction = AttendanceSeed::correction($w['employee'], $w['branch'], $w['employee'], '2026-12-08');
    AttendanceSeed::void($in, $correction, $w['employee']);
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-12-08T04:00:00Z', '2026-12-08');

    $tables = static fn (): array => [
        'punches' => AttendanceSeed::snapshot('attendance_records'),
        'voids' => AttendanceSeed::connection()->table('attendance_record_voids')->get()->map(static fn (object $row): array => (array) $row)->all(),
        'corrections' => AttendanceSeed::snapshot('attendance_corrections'),
        'employees' => LeaveSeed::snapshot('employees'),
    ];

    $before = $tables();

    World::approve($id, $w);

    expect($tables())->toBe($before);

    World::revoke($id, $w);

    expect($tables())->toBe($before);

    // A clock event on an approved leave date is accepted, never refused for leave.
    $again = World::pending($w, ['from_date' => '2026-12-14', 'to_date' => '2026-12-14']);
    World::approve($again, $w);
    AttendanceClockWorld::at('2026-12-14T03:30:00Z');

    expect(AttendanceClockWorld::send(AttendanceClockWorld::web($w['employee'], $w['branch'], 'clock_in'), $w['employee'])->type)->toBe('clock_in')
        ->and(World::row($again)['status'])->toBe('approved');
});

it('refreshes the days when a soft-deleted employee\'s approved leave is revoked, and refuses to approve a soft-deleted employee\'s request before any day is written (AC-26, Q-10)', function () {
    $w = World::make();
    $approved = ldaApproved($w);
    $other = World::pending($w, ['from_date' => '2026-12-14', 'to_date' => '2026-12-15']);

    expect(array_keys(AttendanceLeaveWorld::rows($w['employee'])))->toBe(['2026-12-07', '2026-12-08', '2026-12-09']);

    LeaveSeed::connection()->table('employees')->where('id', $w['employee'])->update(['deleted_at' => '2026-11-11 00:00:00.000']);

    // Approval of the leaver's pending request: refused first, and no attendance statement is sent.
    $log = LeaveQueryLog::attach();
    $days = AttendanceSeed::snapshot('attendance_days');

    $log->during(fn () => HrRefusals::expect(HrRefusal::NotFound, fn () => World::approve($other, $w)));

    $writes = array_filter($log->entries, static fn (array $entry): bool => LeaveQueryLog::isWrite($entry['sql']) && LeaveQueryLog::touchesAttendanceTable($entry['sql']));

    expect(array_values($writes))->toBe([])
        ->and(AttendanceSeed::snapshot('attendance_days'))->toBe($days)
        ->and(World::row($other)['status'])->toBe('pending');

    // Revocation reads no standing: it is allowed and the leaver's days are refreshed as for anyone.
    World::revoke($approved, $w);

    expect(World::row($approved)['status'])->toBe('cancelled')
        ->and(AttendanceLeaveWorld::rows($w['employee']))->toBe([]);
});

it('refreshes after the request update with plain reads only and writes the audit row last, with the approver\'s id below and above the employee\'s (Ruling 7, AC-47 construction)', function (string $decision, bool $approverFirst) {
    $first = LeaveSeed::employee('lda-first'.uniqid());
    $second = LeaveSeed::employee('lda-second'.uniqid());

    expect($first < $second)->toBeTrue();

    $w = World::make();
    $approver = $approverFirst ? $first : $second;
    $employee = $approverFirst ? $second : $first;

    // The approver also filed the request for the employee, so a cancellation by the approver names two people to lock.
    LeaveSeed::grant($approver, [LeavePermissions::APPROVE, LeavePermissions::REQUEST_OTHERS], $w['branch']);
    LeaveSeed::grant($employee, [LeavePermissions::REQUEST], $w['branch']);

    $free = LeaveSeed::type('LDA-F'.uniqid(), ['requires_balance' => false, 'counts_as' => 'calendar_day']);
    $request = LeaveSeed::request($employee, $free, $w['branch'], [
        'status' => $decision === 'approve' ? 'pending' : 'approved', 'requested_by' => $decision === 'cancel' ? $approver : $employee,
        'from_date' => '2026-12-21', 'to_date' => '2026-12-22', 'days' => '2.0000',
    ]);
    LeaveSeed::requestDay($request, $employee, '2026-12-21');
    LeaveSeed::requestDay($request, $employee, '2026-12-22');

    if ($decision !== 'approve') {
        // Days the decision removes, so a write follows the reads.
        AttendanceSeed::day($employee, '2026-12-21', ['status' => 'on_leave']);
        AttendanceSeed::day($employee, '2026-12-22', ['status' => 'on_leave']);
    }

    $log = AttendanceLockProbe::during(fn () => match ($decision) {
        'approve' => World::approve($request, $w, $approver),
        'revoke' => World::revoke($request, $w, 'Cover is needed.', $approver),
        default => World::cancel($request, $w, null, $approver),
    });
    $inside = AttendanceLockProbe::inTransaction($log);

    // The two employee rows are locked first, ascending, as before (T-044 Ruling 4).
    expect($inside[0])->toContain('"employees"')->and($inside[0])->toContain(LockMarkingGrammar::FOR_UPDATE)->and($inside[0])->toContain($first)
        ->and($inside[1])->toContain('"employees"')->and($inside[1])->toContain(LockMarkingGrammar::FOR_UPDATE)->and($inside[1])->toContain($second);

    $update = null;

    foreach ($inside as $position => $sql) {
        if (str_starts_with($sql, 'update "leave_requests"')) {
            $update = $position;
        }
    }

    $audit = array_keys(array_filter($inside, static fn (string $sql): bool => str_starts_with($sql, 'insert into "audit_logs"')));

    // The audit insert is the last statement, and the request update is before it.
    expect($update)->not->toBeNull()
        ->and($audit)->toBe([count($inside) - 1])
        ->and((int) $update)->toBeLessThan($audit[0]);

    $touchesDays = static fn (string $sql): bool => str_contains($sql, '"attendance_days"');
    $beforeUpdate = array_slice($inside, 0, (int) $update);
    $refresh = array_slice($inside, (int) $update + 1, $audit[0] - (int) $update - 1);

    // Before the update the only statement on the day table is the locked-dates read (shared), never the refresh.
    $early = array_values(array_filter($beforeUpdate, $touchesDays));

    expect($early)->toHaveCount(1)
        ->and($early[0])->toContain(LockMarkingGrammar::SHARED)
        ->and(array_filter($beforeUpdate, static fn (string $sql): bool => str_contains($sql, '"leave_request_days"')))->toBe([]);

    // After it: the refresh reads the request's days and the day rows, and writes a day; none of these is a locking read.
    $late = array_values(array_filter($refresh, $touchesDays));

    expect($late)->not->toBe([])
        ->and(array_filter($refresh, static fn (string $sql): bool => str_contains($sql, '"leave_request_days"')))->not->toBe([])
        ->and(array_filter($late, static fn (string $sql): bool => ! str_starts_with($sql, 'select')))->not->toBe([]);

    foreach ($refresh as $sql) {
        // The decision re-reads its own request FOR UPDATE for the audit row (T-044); nothing else here locks.
        if (str_contains($sql, '"leave_requests"')) {
            continue;
        }

        expect($sql)->not->toContain(LockMarkingGrammar::FOR_UPDATE);
        expect($sql)->not->toContain(LockMarkingGrammar::SHARED);
    }
})->with([
    'approval, approver below' => ['approve', true],
    'approval, approver above' => ['approve', false],
    'approved cancellation, approver below' => ['cancel', true],
    'approved cancellation, approver above' => ['cancel', false],
    'revocation, approver below' => ['revoke', true],
    'revocation, approver above' => ['revoke', false],
]);
