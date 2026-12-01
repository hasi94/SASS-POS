<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Payroll;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Hr\AttendanceDay;
use Flexipos\Contracts\Hr\PayrollAttendance;
use Flexipos\Contracts\Hr\PayrollAttendanceRefusal;
use Flexipos\Contracts\Hr\PayrollAttendanceRefused;
use Flexipos\Contracts\Hr\PayrollLeave;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceDayWorld;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceLeaveWorld;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Leave\Support\LeaveDecisionWorld as World;
use Flexipos\Hr\Tests\Leave\Support\LeaveRequestWorld;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use PHPUnit\Framework\Assert;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-045 plan step 10 - leave through the published attendance contract (AC-39
| read half, AC-40, AC-45, AC-46)
|--------------------------------------------------------------------------
|
| The week of Monday 2026-12-07 on a Monday-to-Friday roster of the decision
| world's shift. Three requests are made while the clock is at 2026-11-10 and
| decided at 2026-12-20 (so every date is over, the cutoff of an absent row being
| the 18th): a paid whole day on the Monday and Tuesday, an unpaid morning half
| on the Wednesday, and a paid whole day on the Friday. The Thursday has no
| leave and no punch, so the rebuild writes it as absent.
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

function alpPayroll(): PayrollAttendance
{
    return app(PayrollAttendance::class);
}

/**
 * @param  callable(): mixed  $call
 */
function alpRefused(PayrollAttendanceRefusal $reason, callable $call): PayrollAttendanceRefused
{
    try {
        $call();
    } catch (PayrollAttendanceRefused $refused) {
        Assert::assertSame($reason, $refused->reason, "Expected [{$reason->value}] and got [{$refused->reason->value}]: {$refused->getMessage()}");

        return $refused;
    }

    Assert::fail('The call was expected to be refused and succeeded.');
}

/**
 * The world, the three requests made, and the clock moved on. Nothing is decided yet.
 *
 * @return array{w: array<string, string>, whole: string, half: string, friday: string, unpaid: string}
 */
function alpScenario(): array
{
    $w = World::make();
    $unpaid = LeaveSeed::type('ALPU'.strtoupper(substr(uniqid(), -7)), ['is_paid' => false, 'requires_balance' => false]);

    $whole = World::pending($w, ['from_date' => '2026-12-07', 'to_date' => '2026-12-08']);
    $half = LeaveRequestWorld::request($w, ['leave_type_id' => $unpaid, 'is_half_day' => true, 'half_day_period' => 'morning', 'from_date' => '2026-12-09', 'to_date' => '2026-12-09'])->id;
    $friday = World::pending($w, ['from_date' => '2026-12-11', 'to_date' => '2026-12-11']);

    LeaveSeed::fixClock('2026-12-20 03:00:00.000');

    return ['w' => $w, 'whole' => $whole, 'half' => $half, 'friday' => $friday, 'unpaid' => $unpaid];
}

/**
 * Two paid whole days, an unpaid half day, and a Thursday with nothing: the rows the control of AC-40 counts.
 *
 * @param  array{w: array<string, string>, whole: string, half: string, friday: string, unpaid: string}  $s
 */
function alpDecideFirstThree(array $s): void
{
    World::approve($s['whole'], $s['w']);
    World::approve($s['half'], $s['w']);

    AttendanceDayWorld::rebuild('2026-12-07', '2026-12-10', AttendanceLeaveWorld::rebuilder(), ['employee_id' => $s['w']['employee']]);
}

/**
 * @param  array<string, string>  $w
 */
function alpPunchFriday(array $w): void
{
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-12-11T03:30:00Z', '2026-12-11');
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_out', '2026-12-11T11:30:00Z', '2026-12-11');
}

it('returns the request and the two quantities of each stored day exactly, and a day with no leave a null link and zeros (AC-39)', function () {
    $s = alpScenario();
    $w = $s['w'];
    alpDecideFirstThree($s);

    $days = alpPayroll()->days($w['employee'], '2026-12-07', '2026-12-10');
    $stored = AttendanceDayWorld::days($w['employee']);

    expect(array_map(static fn (AttendanceDay $day): string => $day->businessDate, $days))->toBe(array_keys($stored))
        ->and(array_map(static fn (AttendanceDay $day): string => $day->status, $days))->toBe(['on_leave', 'on_leave', 'on_leave', 'absent']);

    // Every day returns the link and the quantities its row stores, as four-decimal strings.
    foreach ($days as $day) {
        $row = AttendanceLeaveWorld::row($w['employee'], $day->businessDate);

        expect([$day->businessDate => [$day->leaveRequestId, $day->leavePaidQuantity, $day->leaveUnpaidQuantity]])
            ->toBe([$day->businessDate => [$row['leave_request_id'], $row['leave_paid_quantity'], $row['leave_unpaid_quantity']]]);
    }

    expect([$days[0]->leaveRequestId, $days[0]->leavePaidQuantity, $days[0]->leaveUnpaidQuantity])->toBe([$s['whole'], '1.0000', '0.0000'])
        ->and([$days[2]->leaveRequestId, $days[2]->leavePaidQuantity, $days[2]->leaveUnpaidQuantity])->toBe([$s['half'], '0.0000', '0.5000'])
        ->and([$days[3]->leaveRequestId, $days[3]->leavePaidQuantity, $days[3]->leaveUnpaidQuantity])->toBe([null, '0.0000', '0.0000'])
        // The leave type, its code and the period are not in the value: nothing but the nineteen fields.
        ->and(array_keys(get_object_vars($days[0])))->toHaveCount(19);
});

it('counts on_leave days and sums both quantities: two paid whole days, one unpaid half day and one absent day (AC-40)', function () {
    $s = alpScenario();
    alpDecideFirstThree($s);

    $totals = alpPayroll()->totals($s['w']['employee'], '2026-12-07', '2026-12-10');

    expect($totals->daysByStatus)->toBe(['present' => 0, 'late' => 0, 'half_day' => 0, 'absent' => 1, 'on_leave' => 3])
        ->and([$totals->leavePaidQuantity, $totals->leaveUnpaidQuantity])->toBe(['2.0000', '0.5000'])
        ->and($totals->unsettledDays)->toBe(0);

    // A day worked on whole-day leave is still an on_leave day, adds its quantity, and is unsettled (it needs review).
    alpPunchFriday($s['w']);
    World::approve($s['friday'], $s['w']);

    $totals = alpPayroll()->totals($s['w']['employee'], '2026-12-07', '2026-12-11');

    expect($totals->daysByStatus['on_leave'])->toBe(4)
        ->and([$totals->leavePaidQuantity, $totals->leaveUnpaidQuantity])->toBe(['3.0000', '0.5000'])
        ->and($totals->unsettledDays)->toBe(1)
        ->and($totals->workedMinutes)->toBe(480);
});

it('blocks readiness and the lock on a worked_on_leave day, and lets the same lock through once the leave is revoked (AC-45)', function () {
    $s = alpScenario();
    $w = $s['w'];
    alpDecideFirstThree($s);
    alpPunchFriday($w);
    World::approve($s['friday'], $w);

    $readiness = alpPayroll()->readiness([$w['employee']], '2026-12-07', '2026-12-11');

    expect($readiness->needsReview)->toBe(1)
        ->and($readiness->ready)->toBeFalse()
        ->and(AttendanceLeaveWorld::row($w['employee'], '2026-12-11'))->toMatchArray(['status' => 'on_leave', 'needs_review' => 1, 'review_reason' => 'worked_on_leave']);

    // The lock is refused not_ready, and nothing of the five days is locked.
    $refused = alpRefused(PayrollAttendanceRefusal::NotReady, fn () => alpPayroll()->lock([$w['employee']], '2026-12-07', '2026-12-11', 'PAY-ALP-1', $w['approver']));

    expect($refused->getMessage())->not->toBe('')
        ->and(AttendanceSeed::connection()->table('attendance_days')->where('is_locked', true)->count())->toBe(0);

    // Revoke the leave that conflicts with the work: the day is the punches' again and the same lock succeeds.
    World::revoke($s['friday'], $w);

    expect(AttendanceLeaveWorld::row($w['employee'], '2026-12-11'))->toMatchArray(['status' => 'present', 'needs_review' => 0, 'leave_request_id' => null])
        ->and(alpPayroll()->readiness([$w['employee']], '2026-12-07', '2026-12-11')->ready)->toBeTrue();

    $result = alpPayroll()->lock([$w['employee']], '2026-12-07', '2026-12-11', 'PAY-ALP-1', $w['approver']);

    expect($result->locked)->toBe(5)
        ->and(AttendanceSeed::connection()->table('attendance_days')->where('is_locked', true)->count())->toBe(5);
});

it('lets a correction that voids the punches clear the flag and the lock succeed (AC-45)', function () {
    $s = alpScenario();
    $w = $s['w'];
    alpDecideFirstThree($s);

    $in = AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-12-11T03:30:00Z', '2026-12-11');
    $out = AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_out', '2026-12-11T11:30:00Z', '2026-12-11');
    World::approve($s['friday'], $w);

    expect(alpPayroll()->readiness([$w['employee']], '2026-12-07', '2026-12-11')->needsReview)->toBe(1);

    $correction = AttendanceSeed::correction($w['employee'], $w['branch'], $w['employee'], '2026-12-11', ['status' => 'approved']);
    AttendanceSeed::void($in, $correction, $w['approver']);
    AttendanceSeed::void($out, $correction, $w['approver']);
    AttendanceLeaveWorld::rebuild($w['employee'], '2026-12-11');

    expect(AttendanceLeaveWorld::row($w['employee'], '2026-12-11'))->toMatchArray(['status' => 'on_leave', 'needs_review' => 0, 'worked_minutes' => 0])
        ->and(alpPayroll()->lock([$w['employee']], '2026-12-07', '2026-12-11', 'PAY-ALP-2', $w['approver'])->locked)->toBe(5);
});

it('leaves attendance readiness alone for a pending request while the leave contract reports it pending (AC-45)', function () {
    $w = World::make();
    $pending = World::pending($w, ['from_date' => '2026-12-10', 'to_date' => '2026-12-10']);

    LeaveSeed::fixClock('2026-12-20 03:00:00.000');
    AttendanceDayWorld::rebuild('2026-12-07', '2026-12-10', AttendanceLeaveWorld::rebuilder(), ['employee_id' => $w['employee']]);

    $attendance = alpPayroll()->readiness([$w['employee']], '2026-12-07', '2026-12-10');
    $leave = app(PayrollLeave::class)->readiness([$w['employee']], '2026-12-07', '2026-12-10');

    // The pending Thursday is still the absent row it was, and attendance is ready; leave reports the request.
    expect(AttendanceLeaveWorld::row($w['employee'], '2026-12-10'))->toMatchArray(['status' => 'absent', 'leave_request_id' => null])
        ->and($attendance->ready)->toBeTrue()
        ->and([$attendance->needsReview, $attendance->missingDays])->toBe([0, 0])
        ->and($leave->pendingRequests)->toBe(1)
        ->and($leave->ready)->toBeFalse();

    // And a pending request does not stop an attendance lock.
    expect(alpPayroll()->lock([$w['employee']], '2026-12-07', '2026-12-10', 'PAY-ALP-3', $w['approver'])->locked)->toBe(4)
        ->and(World::row($pending)['status'])->toBe('pending');
});

it('counts a date of approved leave that has no day row as missing, a safety net beside the rostered dates (AC-45)', function () {
    $w = World::make();
    $id = World::pending($w, ['leave_type_id' => $w['calendar'], 'from_date' => '2026-12-12', 'to_date' => '2026-12-12']);

    LeaveSeed::fixClock('2026-12-20 03:00:00.000');
    World::approve($id, $w);

    // The Saturday is not rostered, yet the approval wrote its row; no date is missing.
    expect(AttendanceLeaveWorld::row($w['employee'], '2026-12-12'))->toMatchArray(['status' => 'on_leave', 'shift_id' => null])
        ->and(alpPayroll()->readiness([$w['employee']], '2026-12-12', '2026-12-12')->missingDays)->toBe(0);

    // A fixture removes the row: the leave date is now counted as missing, and the range is not ready.
    AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $w['employee'])->where('business_date', '2026-12-12')->delete();

    $readiness = alpPayroll()->readiness([$w['employee']], '2026-12-12', '2026-12-12');

    expect($readiness->missingDays)->toBe(1)
        ->and($readiness->ready)->toBeFalse();
});

it('locks on_leave rows and rows with no shift, refuses a decision over them as day_locked, and lets it through after unlock (AC-46)', function () {
    $w = World::make();
    $id = World::pending($w, ['leave_type_id' => $w['calendar'], 'from_date' => '2026-12-11', 'to_date' => '2026-12-13']);

    LeaveSeed::fixClock('2026-12-20 03:00:00.000');
    World::approve($id, $w);

    expect(array_keys(AttendanceLeaveWorld::rows($w['employee'])))->toBe(['2026-12-11', '2026-12-12', '2026-12-13']);

    $result = alpPayroll()->lock([$w['employee']], '2026-12-11', '2026-12-13', 'PAY-ALP-4', $w['approver']);
    $rows = AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $w['employee'])->orderBy('business_date')->get();

    // Friday has a shift in force, Saturday and Sunday have none: all three are locked, all three are on leave.
    expect($result->locked)->toBe(3)
        ->and($rows->pluck('is_locked')->map(static fn (mixed $locked): int => (int) $locked)->all())->toBe([1, 1, 1])
        ->and($rows->pluck('locked_ref')->unique()->values()->all())->toBe(['PAY-ALP-4'])
        ->and($rows->pluck('status')->unique()->values()->all())->toBe(['on_leave'])
        ->and($rows->pluck('shift_id')->map(static fn (mixed $shift): bool => $shift === null)->all())->toBe([false, true, true]);

    $refused = HrRefusals::expect(HrRefusal::DayLocked, fn () => World::revoke($id, $w));

    expect($refused->field)->toBe('request_id')
        ->and(World::row($id)['status'])->toBe('approved');

    expect(alpPayroll()->unlock('PAY-ALP-4', $w['approver']))->toBe(3);

    World::revoke($id, $w);

    expect(World::row($id)['status'])->toBe('cancelled')
        ->and(AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $w['employee'])->where('business_date', '2026-12-12')->count())->toBe(0);
});
