<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Leave\Rows\RequestDayRows;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceClockWorld;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceCorrectionWorld;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceDayWorld;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceLeaveWorld;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Leave\Support\LeaveDecisionWorld as World;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-045 plan step 11 - every way a day is recalculated reads leave (AC-31,
| AC-18, AC-19)
|--------------------------------------------------------------------------
|
| A clock event, the automatic close of a stale session, an approved correction,
| the rebuild, and the leave decisions (approval, the cancellation of approved
| leave and revocation) each leave the day as deleting it and running the
| rebuild would. The flag of a worked-on-leave day clears by each existing
| resolution and by nothing else, and the two review reasons come in their order.
|
| The branch is Asia/Colombo (UTC+05:30): 03:30Z is 09:00 there. The shift is the
| decision world's (09:00 to 17:00, Monday to Friday). Requests are made at the
| clock 2026-11-10, and every other step names the instant it runs at.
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
 * The decision world, its employee given the keys to clock and to ask for a correction, and its approver the key to approve one.
 *
 * @return array<string, string>
 */
function altWorld(): array
{
    $w = World::make();

    AttendanceSeed::registerSettings();
    AttendanceSeed::grant($w['employee'], [AttendancePermissions::ATTENDANCE_CLOCK, AttendancePermissions::ATTENDANCE_REQUEST_CORRECTIONS], $w['branch']);
    AttendanceSeed::grant($w['approver'], [AttendancePermissions::ATTENDANCE_APPROVE_CORRECTIONS], $w['branch']);

    return $w;
}

/**
 * A whole day of working-day leave, requested at the clock 2026-11-10 and approved.
 *
 * @param  array<string, string>  $w
 */
function altApprovedDay(array $w, string $date): string
{
    $id = World::pending($w, ['from_date' => $date, 'to_date' => $date]);

    World::approve($id, $w);

    return $id;
}

/**
 * A clock event of the world's employee at an instant, through the handler.
 *
 * @param  array<string, string>  $w
 */
function altClock(array $w, string $type, string $instant): void
{
    AttendanceClockWorld::at($instant);
    AttendanceClockWorld::send(AttendanceClockWorld::web($w['employee'], $w['branch'], $type), $w['employee']);
}

/**
 * A correction through the handlers: requested by the employee, approved by the approver.
 *
 * @param  array<string, string>  $w
 * @param  list<array<string, string>>  $changes
 */
function altCorrect(array $w, string $date, array $changes, string $at): void
{
    AttendanceClockWorld::at($at);

    $made = AttendanceCorrectionWorld::request([
        'employee_id' => $w['employee'], 'branch_id' => $w['branch'], 'business_date' => $date, 'reason' => 'A correction.', 'changes' => $changes,
    ], $w['employee']);

    AttendanceCorrectionWorld::approve($made->id, $w['branch'], $w['approver']);
}

it('gives the stored row of each trigger as deleting the day and rebuilding it would: clock event, automatic close, correction, rebuild, approval, cancellation, revocation (AC-31)', function () {
    $w = altWorld();
    $employee = $w['employee'];
    $branch = $w['branch'];

    // Requests made while the dates are in the future; the whole days of the first four triggers approved at once.
    $clock = altApprovedDay($w, '2026-12-08');
    $close = altApprovedDay($w, '2026-12-09');
    $correction = altApprovedDay($w, '2026-12-11');
    $rebuild = altApprovedDay($w, '2026-12-14');
    $approval = World::pending($w, ['from_date' => '2026-12-15', 'to_date' => '2026-12-15']);
    $cancelled = altApprovedDay($w, '2026-12-16');
    $revoked = altApprovedDay($w, '2026-12-17');

    // 1. A clock event: a full day clocked on the whole-day leave date.
    altClock($w, 'clock_in', '2026-12-08T03:30:00Z');
    altClock($w, 'clock_out', '2026-12-08T11:30:00Z');

    // 2. The automatic close: a clock-in on the 9th, and the next day's clock-in closes the stale session.
    altClock($w, 'clock_in', '2026-12-09T03:30:00Z');
    altClock($w, 'clock_in', '2026-12-10T03:30:00Z');
    altClock($w, 'clock_out', '2026-12-10T11:30:00Z');

    // 3. An approved correction: the 11th has a clock-in and no clock-out; the correction adds the clock-out.
    AttendanceSeed::punch($employee, $branch, 'clock_in', '2026-12-11T03:30:00Z', '2026-12-11');
    altCorrect($w, '2026-12-11', [['op' => 'add', 'type' => 'clock_out', 'at' => '2026-12-11T11:30:00Z']], '2026-12-11T12:00:00Z');

    // 6. The cancellation of approved leave, before it starts. The two dates whose leave is taken away have been worked (later
    // punches than the events above, so no event is refused for its place), so their rows outlive the leave.
    foreach (['2026-12-16', '2026-12-17'] as $date) {
        AttendanceSeed::punch($employee, $branch, 'clock_in', $date.'T03:30:00Z', $date);
        AttendanceSeed::punch($employee, $branch, 'clock_out', $date.'T11:30:00Z', $date);
    }

    AttendanceSeed::fixClock('2026-12-12 03:00:00.000');
    World::cancel($cancelled, $w);

    // 4. The rebuild over a day whose row was overwritten: the 14th has no punch, and the row is junk.
    AttendanceSeed::fixClock('2026-12-20 03:00:00.000');
    AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $employee)->where('business_date', '2026-12-14')->update(['status' => 'present', 'worked_minutes' => 999, 'leave_request_id' => null, 'leave_paid_quantity' => 7]);
    AttendanceDayWorld::rebuild('2026-12-14', '2026-12-14', AttendanceLeaveWorld::rebuilder(), ['employee_id' => $employee]);

    // 5 and 7. An approval, and a revocation, at the later clock.
    World::approve($approval, $w);
    World::revoke($revoked, $w);

    $stored = AttendanceLeaveWorld::rows($employee);

    // What each trigger stored, before it is reproduced.
    expect($stored['2026-12-08'])->toMatchArray(['status' => 'on_leave', 'worked_minutes' => 480, 'needs_review' => 1, 'review_reason' => 'worked_on_leave', 'leave_request_id' => $clock])
        ->and($stored['2026-12-09'])->toMatchArray(['status' => 'on_leave', 'worked_minutes' => 0, 'needs_review' => 1, 'review_reason' => 'missed_clock_out', 'leave_request_id' => $close])
        ->and($stored['2026-12-11'])->toMatchArray(['status' => 'on_leave', 'worked_minutes' => 480, 'needs_review' => 1, 'review_reason' => 'worked_on_leave', 'leave_request_id' => $correction])
        ->and($stored['2026-12-14'])->toMatchArray(['status' => 'on_leave', 'worked_minutes' => 0, 'leave_request_id' => $rebuild, 'leave_paid_quantity' => '1.0000'])
        ->and($stored['2026-12-15'])->toMatchArray(['status' => 'on_leave', 'leave_request_id' => $approval])
        ->and($stored['2026-12-16'])->toMatchArray(['status' => 'present', 'leave_request_id' => null, 'leave_paid_quantity' => '0.0000', 'needs_review' => 0])
        ->and($stored['2026-12-17'])->toMatchArray(['status' => 'present', 'leave_request_id' => null, 'leave_paid_quantity' => '0.0000', 'needs_review' => 0]);

    // The seven triggers, each equal to its own reproduction.
    foreach (['2026-12-08', '2026-12-09', '2026-12-11', '2026-12-14', '2026-12-15', '2026-12-16', '2026-12-17'] as $date) {
        expect([$date => AttendanceLeaveWorld::reproduce($employee, $date)])->toBe([$date => []]);
    }
});

it('clears the worked_on_leave flag by revoking the leave and by a correction that voids the punches, and by nothing else (AC-18)', function () {
    $w = altWorld();
    $employee = $w['employee'];
    $branch = $w['branch'];

    $revoked = World::pending($w, ['from_date' => '2026-12-08', 'to_date' => '2026-12-08']);
    $voided = World::pending($w, ['from_date' => '2026-12-09', 'to_date' => '2026-12-09']);
    $changed = World::pending($w, ['from_date' => '2026-12-10', 'to_date' => '2026-12-10']);

    $punches = [];

    foreach (['2026-12-08', '2026-12-09', '2026-12-10'] as $date) {
        $punches[$date] = [
            'in' => AttendanceSeed::punch($employee, $branch, 'clock_in', $date.'T03:30:00Z', $date),
            'out' => AttendanceSeed::punch($employee, $branch, 'clock_out', $date.'T11:30:00Z', $date),
        ];
        World::approve(match ($date) {
            '2026-12-08' => $revoked, '2026-12-09' => $voided, default => $changed
        }, $w);
    }

    $flagged = static fn (string $date): array => (array) AttendanceLeaveWorld::row($employee, $date);

    foreach (['2026-12-08', '2026-12-09', '2026-12-10'] as $date) {
        expect($flagged($date))->toMatchArray(['status' => 'on_leave', 'needs_review' => 1, 'review_reason' => 'worked_on_leave']);
    }

    // A clock event on another date changes none of the three flags.
    altClock($w, 'clock_in', '2026-12-11T03:30:00Z');

    foreach (['2026-12-08', '2026-12-09', '2026-12-10'] as $date) {
        expect($flagged($date))->toMatchArray(['needs_review' => 1, 'review_reason' => 'worked_on_leave']);
    }

    // A correction that moves the clock-out and leaves the clock-in: the work is still there, the flag stays on.
    altCorrect($w, '2026-12-10', [['op' => 'void', 'record_id' => $punches['2026-12-10']['out']], ['op' => 'add', 'type' => 'clock_out', 'at' => '2026-12-10T10:30:00Z']], '2026-12-10T12:00:00Z');

    expect($flagged('2026-12-10'))->toMatchArray(['status' => 'on_leave', 'needs_review' => 1, 'review_reason' => 'worked_on_leave', 'worked_minutes' => 420]);

    // Resolution 1: the leave revoked. The day is what the punches say, with no leave on it.
    World::revoke($revoked, $w);

    expect($flagged('2026-12-08'))->toMatchArray(['status' => 'present', 'needs_review' => 0, 'review_reason' => null, 'leave_request_id' => null, 'leave_paid_quantity' => '0.0000']);

    // Resolution 2: a correction that voids both punches. No effective clock-in is left: on leave, the row kept, the flag off.
    altCorrect($w, '2026-12-09', [['op' => 'void', 'record_id' => $punches['2026-12-09']['in']], ['op' => 'void', 'record_id' => $punches['2026-12-09']['out']]], '2026-12-09T12:00:00Z');

    expect($flagged('2026-12-09'))->toMatchArray(['status' => 'on_leave', 'needs_review' => 0, 'review_reason' => null, 'worked_minutes' => 0, 'leave_request_id' => $voided]);

    // Each stored day equals its reproduction.
    foreach (['2026-12-08', '2026-12-09', '2026-12-10'] as $date) {
        expect([$date => AttendanceLeaveWorld::reproduce($employee, $date)])->toBe([$date => []]);
    }
});

it('shows missed_clock_out first and worked_on_leave once the close is fixed, and only a revocation or voided punches clear it (AC-19)', function () {
    $w = altWorld();
    $employee = $w['employee'];
    $leave = altApprovedDay($w, '2026-12-09');

    // A session opened on the leave date and never closed: the next day's clock-in closes it, at its own instant.
    altClock($w, 'clock_in', '2026-12-09T03:30:00Z');
    altClock($w, 'clock_in', '2026-12-10T03:30:00Z');

    $system = (string) AttendanceSeed::connection()->table('attendance_records')->where('employee_id', $employee)->where('business_date', '2026-12-09')->where('type', 'clock_out')->value('id');

    expect($system)->not->toBe('')
        ->and(AttendanceLeaveWorld::row($employee, '2026-12-09'))->toMatchArray(['status' => 'on_leave', 'worked_minutes' => 0, 'needs_review' => 1, 'review_reason' => 'missed_clock_out']);

    // The correction voids the system close and adds the true clock-out: the other reason shows, the day stays flagged.
    altCorrect($w, '2026-12-09', [['op' => 'void', 'record_id' => $system], ['op' => 'add', 'type' => 'clock_out', 'at' => '2026-12-09T11:30:00Z']], '2026-12-10T05:00:00Z');

    expect(AttendanceLeaveWorld::row($employee, '2026-12-09'))->toMatchArray(['status' => 'on_leave', 'worked_minutes' => 480, 'needs_review' => 1, 'review_reason' => 'worked_on_leave', 'leave_request_id' => $leave]);

    // Only revoking the leave clears it.
    World::revoke($leave, $w);

    expect(AttendanceLeaveWorld::row($employee, '2026-12-09'))->toMatchArray(['status' => 'present', 'needs_review' => 0, 'review_reason' => null, 'leave_request_id' => null])
        ->and(AttendanceLeaveWorld::reproduce($employee, '2026-12-09'))->toBe([]);
});

it('reports a clock event that ignores leave: the stored row differs from its reproduction (AC-31 mutation control)', function () {
    $w = altWorld();
    $employee = $w['employee'];
    altApprovedDay($w, '2026-12-08');

    // A leave read that answers nothing, but only to a clock event: that trigger alone ignores leave.
    app()->bind(RequestDayRows::class, fn () => new class(app(TenantConnection::class)) extends RequestDayRows
    {
        public function __construct(private readonly TenantConnection $connection)
        {
            parent::__construct($connection);
        }

        public function approvedFactsOfEmployeeInRangeUnlocked(string $employeeId, string $from, string $to): array
        {
            foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 80) as $frame) {
                if (($frame['class'] ?? '') === 'Flexipos\\Hr\\Attendance\\Features\\RecordClockEvent\\RecordClockEventHandler') {
                    return [];
                }
            }

            return parent::approvedFactsOfEmployeeInRangeUnlocked($employeeId, $from, $to);
        }
    });

    altClock($w, 'clock_in', '2026-12-08T03:30:00Z');
    altClock($w, 'clock_out', '2026-12-08T11:30:00Z');

    // The day the clock event wrote has no leave on it...
    expect(AttendanceLeaveWorld::row($employee, '2026-12-08'))->toMatchArray(['status' => 'present', 'leave_request_id' => null]);

    // ...and the check that every trigger equals its reproduction reports it, naming the columns.
    $differences = AttendanceLeaveWorld::reproduce($employee, '2026-12-08');

    expect(array_keys($differences))->toContain('status')
        ->and(array_keys($differences))->toContain('leave_request_id')
        ->and(array_keys($differences))->toContain('needs_review');
});
