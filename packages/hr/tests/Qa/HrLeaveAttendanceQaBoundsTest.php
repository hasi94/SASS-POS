<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Hr\AttendanceDay;
use Flexipos\Contracts\Hr\AttendanceTotals;
use Flexipos\Contracts\Hr\PayrollAttendance;
use Flexipos\Hr\Attendance\Days\AttendanceForLeave;
use Flexipos\Hr\Attendance\Features\GetAttendanceDay\GetAttendanceDay;
use Flexipos\Hr\Attendance\Features\GetAttendanceDay\GetAttendanceDayHandler;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceLeaveWorld;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Leave\Support\LeaveDecisionWorld as World;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Qa\HrLeaveAttendanceQaWorld as W;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-045 QA - the edges: contract values, one second across a boundary, a second
| tenant, the audit row, readiness counted once (AC-5, AC-26, AC-38 to AC-40,
| AC-45, AC-50, AC-53)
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

/**
 * @param  array<string, mixed>  $over
 */
function hlqbDay(array $over = []): AttendanceDay
{
    return new AttendanceDay(...array_merge([
        'employeeId' => 'E1', 'businessDate' => '2026-12-08', 'status' => 'present', 'shiftId' => null, 'firstIn' => null, 'lastOut' => null,
        'workedMinutes' => 0, 'breakMinutes' => 0, 'lateMinutes' => 0, 'earlyLeaveMinutes' => 0, 'overtimeMinutes' => 0,
        'approvedOvertimeMinutes' => 0, 'overtimeRateMultiplier' => null, 'needsReview' => false, 'isLocked' => false, 'final' => true,
    ], $over));
}

it('refuses every quantity that is not a plain non-negative number with four decimals, and every inconsistent pair of link and quantity (AC-39)', function () {
    $bad = ['1', '1.5', '1.50000', '1.000', '.5000', '-1.0000', '-0.5000', '-0.0000', '+1.0000', ' 1.0000', "1.0000\n", '01.0000', '1,0000', '1.0000 ', '', 'NaN', '1e0', '0x1.0000', "1.0000\0", '１.0000'];

    foreach (['leavePaidQuantity', 'leaveUnpaidQuantity'] as $field) {
        foreach ($bad as $quantity) {
            expect(fn () => hlqbDay(['leaveRequestId' => 'R1', $field => $quantity]))->toThrow(\InvalidArgumentException::class);
            expect(fn () => hlqbDay([$field => $quantity]))->toThrow(\InvalidArgumentException::class);
        }
    }

    // A float is not a string: refused too, by the type.
    expect(fn () => hlqbDay(['leaveRequestId' => 'R1', 'leavePaidQuantity' => 1.0]))->toThrow(\TypeError::class);

    // Pairs: a link with no quantity, a quantity with no link, an on_leave day with no link, an empty link.
    expect(fn () => hlqbDay(['leaveRequestId' => 'R1']))->toThrow(\InvalidArgumentException::class)
        ->and(fn () => hlqbDay(['leavePaidQuantity' => '0.0001']))->toThrow(\InvalidArgumentException::class)
        ->and(fn () => hlqbDay(['leaveUnpaidQuantity' => '0.5000']))->toThrow(\InvalidArgumentException::class)
        ->and(fn () => hlqbDay(['status' => 'on_leave']))->toThrow(\InvalidArgumentException::class)
        ->and(fn () => hlqbDay(['status' => 'on_leave', 'leaveRequestId' => '', 'leavePaidQuantity' => '1.0000']))->toThrow(\InvalidArgumentException::class);

    // Statuses: only the five, spelled as they are.
    foreach (['ON_LEAVE', 'on-leave', 'onleave', 'holiday', 'weekend', 'no_pay', 'leave', ' on_leave', ''] as $status) {
        expect(fn () => hlqbDay(['status' => $status, 'leaveRequestId' => 'R1', 'leavePaidQuantity' => '1.0000']))->toThrow(\InvalidArgumentException::class);
    }

    // The accepted shapes: a half on each side, a very large sum, the smallest quantity, and the defaults equal to the written zeros.
    $half = hlqbDay(['status' => 'on_leave', 'leaveRequestId' => 'R1', 'leavePaidQuantity' => '0.5000', 'leaveUnpaidQuantity' => '0.5000']);

    expect([$half->leavePaidQuantity, $half->leaveUnpaidQuantity])->toBe(['0.5000', '0.5000'])
        ->and(hlqbDay(['leaveRequestId' => 'R1', 'leaveUnpaidQuantity' => '0.0001'])->leaveUnpaidQuantity)->toBe('0.0001')
        ->and(hlqbDay(['leaveRequestId' => 'R1', 'leavePaidQuantity' => '999999999999.9999'])->leavePaidQuantity)->toBe('999999999999.9999')
        ->and(hlqbDay())->toEqual(hlqbDay(['leaveRequestId' => null, 'leavePaidQuantity' => '0.0000', 'leaveUnpaidQuantity' => '0.0000']));
});

it('refuses totals whose keys, counts or leave sums are of the wrong shape, and defaults the sums to zero (AC-40)', function () {
    $five = array_fill_keys(AttendanceDay::STATUSES, 0);

    expect(AttendanceDay::STATUSES)->toBe(['present', 'late', 'half_day', 'absent', 'on_leave'])
        ->and((new AttendanceTotals($five, 0, 0, 0, 0, [], 0))->leavePaidQuantity)->toBe('0.0000')
        ->and((new AttendanceTotals($five, 0, 0, 0, 0, [], 0))->leaveUnpaidQuantity)->toBe('0.0000')
        ->and(AttendanceTotals::none()->daysByStatus)->toBe($five);

    foreach (['1', '-1.0000', '1.5', '1.00000', ''] as $quantity) {
        expect(fn () => new AttendanceTotals($five, 0, 0, 0, 0, [], 0, $quantity, '0.0000'))->toThrow(\InvalidArgumentException::class)
            ->and(fn () => new AttendanceTotals($five, 0, 0, 0, 0, [], 0, '0.0000', $quantity))->toThrow(\InvalidArgumentException::class);
    }

    $four = $five;
    unset($four['on_leave']);
    $six = $five + ['holiday' => 0];

    expect(fn () => new AttendanceTotals($four, 0, 0, 0, 0, [], 0))->toThrow(\InvalidArgumentException::class)
        ->and(fn () => new AttendanceTotals($six, 0, 0, 0, 0, [], 0))->toThrow(\InvalidArgumentException::class)
        ->and(fn () => new AttendanceTotals(['on_leave' => -1] + $five, 0, 0, 0, 0, [], 0))->toThrow(\InvalidArgumentException::class);
});

it('sums the paid and the unpaid leave of a range exactly in ten-thousandths, however many halves there are (AC-40)', function () {
    $w = W::make();
    $paid = $w['type'];
    $unpaid = LeaveSeed::type('HQB'.strtoupper(substr(uniqid(), -7)), ['is_paid' => false, 'requires_balance' => false]);

    // Nineteen paid morning halves and four unpaid afternoon halves, one request each, on the 23 weekdays of December 2026.
    $dates = [];

    for ($day = new \DateTimeImmutable('2026-12-01'); $day <= new \DateTimeImmutable('2026-12-31'); $day = $day->modify('+1 day')) {
        if ((int) $day->format('N') <= 5) {
            $dates[] = $day->format('Y-m-d');
        }
    }

    foreach ($dates as $index => $date) {
        $isUnpaid = $index >= 19;

        World::approve(W::request($w, $date, $isUnpaid ? 'afternoon' : 'morning', $isUnpaid ? $unpaid : $paid), $w);
    }

    $totals = app(PayrollAttendance::class)->totals($w['employee'], '2026-12-01', '2026-12-31');

    expect(count($dates))->toBe(23)
        ->and($totals->daysByStatus['on_leave'])->toBe(23)
        ->and($totals->leavePaidQuantity)->toBe('9.5000')
        ->and($totals->leaveUnpaidQuantity)->toBe('2.0000')
        ->and(array_sum($totals->daysByStatus))->toBe(23);
});

it('flips the owed absent row at the stroke of the cutoff, to the millisecond, when leave is revoked (AC-26, AC-53)', function (string $clock, bool $rowKept) {
    $w = W::make();
    $id = W::request($w, '2026-12-08');
    World::approve($id, $w);

    expect(AttendanceLeaveWorld::row($w['employee'], '2026-12-08'))->toMatchArray(['status' => 'on_leave']);

    // The date is owed an absent row when it is on or before the UTC date minus two days.
    AttendanceSeed::fixClock($clock);
    World::revoke($id, $w);

    $row = AttendanceLeaveWorld::row($w['employee'], '2026-12-08');

    if ($rowKept) {
        expect($row)->toMatchArray(['status' => 'absent', 'leave_request_id' => null, 'leave_paid_quantity' => '0.0000', 'worked_minutes' => 0]);
    } else {
        expect($row)->toBeNull();
    }

    expect(AttendanceLeaveWorld::reproduce($w['employee'], '2026-12-08'))->toBe([]);
})->with([
    'one millisecond before the cutoff reaches the 8th: no row' => ['2026-12-09 23:59:59.999', false],
    'the cutoff reaches the 8th: the absent row' => ['2026-12-10 00:00:00.000', true],
]);

it('flips final on a leave day at the same stroke, and nothing else of the day moves (AC-24, AC-53)', function () {
    $w = W::make();
    World::approve(W::request($w, '2026-12-08'), $w);

    $read = static function (string $clock) use ($w): AttendanceDay {
        AttendanceSeed::fixClock($clock);
        // The contract is a singleton that keeps the clock it was built with: build it again for the new instant.
        app()->forgetInstance(PayrollAttendance::class);

        return app(PayrollAttendance::class)->days($w['employee'], '2026-12-08', '2026-12-08')[0];
    };

    $before = $read('2026-12-09 23:59:59.999');
    $after = $read('2026-12-10 00:00:00.000');

    expect([$before->final, $after->final])->toBe([false, true])
        ->and([$before->status, $after->status])->toBe(['on_leave', 'on_leave'])
        ->and(array_diff_key(get_object_vars($before), ['final' => 0]))->toBe(array_diff_key(get_object_vars($after), ['final' => 0]));
});

it('lets approved leave be cancelled up to the last second before it starts, removes its rows, and refuses it from the first, keeping them (AC-26, AC-53)', function () {
    // Monday 2026-12-07 starts at 00:00 Asia/Colombo, which is 2026-12-06 18:30:00 UTC.
    $allowed = W::make();
    $kept = W::make();
    $a = W::request($allowed, '2026-12-07');
    $b = W::request($kept, '2026-12-07');
    World::approve($a, $allowed);
    World::approve($b, $kept);

    AttendanceSeed::fixClock('2026-12-06 18:29:59.999');
    World::cancel($a, $allowed);

    expect(World::row($a)['status'])->toBe('cancelled')
        ->and(AttendanceLeaveWorld::rows($allowed['employee']))->toBe([]);

    $before = AttendanceLeaveWorld::rows($kept['employee']);

    AttendanceSeed::fixClock('2026-12-06 18:30:00.000');
    HrRefusals::expect(HrRefusal::LeaveStarted, fn () => World::cancel($b, $kept));

    expect(World::row($b)['status'])->toBe('approved')
        ->and(AttendanceLeaveWorld::rows($kept['employee']))->toBe($before)
        ->and($before['2026-12-07']['status'])->toBe('on_leave');

    // The revocation is not bounded by the start: the same request is revoked, and the row goes.
    World::revoke($b, $kept);

    expect(World::row($b)['status'])->toBe('cancelled')
        ->and(AttendanceLeaveWorld::rows($kept['employee']))->toBe([]);
});

it('stamps recalculated_at from the injected clock on a refresh, and from nothing else (AC-53)', function () {
    $w = W::make();
    $id = W::request($w, '2026-12-08');

    AttendanceSeed::fixClock('2026-11-20 07:08:09.123');
    World::approve($id, $w);

    $stored = AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $w['employee'])->value('recalculated_at');

    expect(substr((string) $stored, 0, 23))->toBe('2026-11-20 07:08:09.123');
});

it('reads and writes only its own tenant when two tenants hold the same ids, the same dates and different leave (AC-5)', function () {
    $ids = [
        'employee' => strtoupper((string) Str::ulid()), 'branch' => strtoupper((string) Str::ulid()),
        'type' => strtoupper((string) Str::ulid()), 'a' => strtoupper((string) Str::ulid()), 'b' => strtoupper((string) Str::ulid()),
    ];

    // Tenant A has leave on the 9th, tenant B on the 8th; both have a punch on the 10th, so each already holds a row there.
    foreach (['tenant-a' => ['a', '2026-12-09', '1.0000'], 'tenant-b' => ['b', '2026-12-08', '0.5000']] as $tenant => [$key, $date, $quantity]) {
        AccessTenantFixture::switchTo($tenant);
        LeaveSeed::fixClock('2026-12-12 03:00:00.000');
        LeaveSeed::employee('same-worker', ['id' => $ids['employee']]);
        LeaveSeed::connection()->table('branches')->where('id', LeaveSeed::branch())->update(['id' => $ids['branch']]);
        LeaveSeed::type('SAME', ['id' => $ids['type']]);
        LeaveSeed::request($ids['employee'], $ids['type'], $ids['branch'], [
            'id' => $ids[$key], 'status' => 'approved', 'from_date' => $date, 'to_date' => $date,
            'is_half_day' => $quantity === '0.5000', 'half_day_period' => $quantity === '0.5000' ? 'morning' : null, 'days' => $quantity,
        ]);
        LeaveSeed::requestDay($ids[$key], $ids['employee'], $date, ['quantity' => $quantity]);
    }

    $refresh = static function (string $tenant) use ($ids): array {
        AccessTenantFixture::switchTo($tenant);

        AttendanceSeed::connection()->transaction(fn () => app(AttendanceForLeave::class)->refreshDays($ids['employee'], ['2026-12-08', '2026-12-09'], AttendanceSeed::ms('2026-12-12T03:00:00Z'), $ids['employee']));

        return AttendanceLeaveWorld::rows($ids['employee']);
    };

    $a = $refresh('tenant-a');
    $b = $refresh('tenant-b');
    $again = $refresh('tenant-a');

    expect(array_keys($a))->toBe(['2026-12-09'])
        ->and($a['2026-12-09'])->toMatchArray(['leave_request_id' => $ids['a'], 'leave_paid_quantity' => '1.0000', 'status' => 'on_leave'])
        ->and(array_keys($b))->toBe(['2026-12-08'])
        ->and($b['2026-12-08'])->toMatchArray(['leave_request_id' => $ids['b'], 'leave_paid_quantity' => '0.5000'])
        ->and($again)->toBe($a);
});

it('leaves the decision\'s audit row with exactly the sixteen fields it always had, and carries no day figure and no free text in any audit row of a refresh (AC-50)', function () {
    $w = W::make();
    $id = World::pending($w, ['from_date' => '2026-12-08', 'to_date' => '2026-12-08', 'reason' => 'SENTINEL-REASON-QA']);

    // A long day, already rebuilt, so its overtime record exists and the approval's refresh has nothing new to report.
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-12-08T03:30:00Z', '2026-12-08');
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_out', '2026-12-08T13:30:00Z', '2026-12-08');
    AttendanceLeaveWorld::rebuild($w['employee'], '2026-12-08');

    $before = count(HrSeed::audit());
    World::approve($id, $w);
    $added = array_slice(HrSeed::audit(), $before);

    $fields = ['id', 'employee_id', 'leave_type_id', 'branch_id', 'period_year', 'from_date', 'to_date', 'days', 'is_half_day', 'half_day_period', 'status', 'requested_by', 'decided_by', 'decided_at', 'cancelled_by', 'cancelled_at'];

    expect($added)->toHaveCount(1)
        ->and($added[0]['action'])->toBe('leave_approved')
        ->and($added[0]['subject_id'])->toBe($id)
        ->and(array_keys((array) json_decode((string) $added[0]['after'], true)))->toBe($fields)
        ->and(array_keys((array) json_decode((string) $added[0]['before'], true)))->toBe($fields);

    // Nothing of a day, a quantity, a punch instant or the request's reason is in any row the decision wrote.
    foreach ($added as $row) {
        $text = json_encode($row);

        expect(str_contains((string) $text, 'SENTINEL-REASON-QA'))->toBeFalse()
            ->and(str_contains((string) $text, 'leave_paid_quantity'))->toBeFalse()
            ->and(str_contains((string) $text, 'leave_unpaid_quantity'))->toBeFalse()
            ->and(str_contains((string) $text, 'worked_minutes'))->toBeFalse()
            ->and(str_contains((string) $text, '03:30:00'))->toBeFalse();
    }
});

it('counts a leave date that has no row once, and a rostered date that has leave and no row once, never twice (AC-45)', function () {
    $w = W::make();
    $calendar = $w['calendar'];

    // The 8th is rostered and on leave; the 12th is a Saturday on calendar leave; the other four rostered dates carry nothing.
    World::approve(W::request($w, '2026-12-08'), $w);
    World::approve(W::request($w, '2026-12-12', null, $calendar), $w);

    AttendanceSeed::fixClock('2026-12-20 03:00:00.000');
    AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $w['employee'])->delete();

    $readiness = app(PayrollAttendance::class)->readiness([$w['employee']], '2026-12-07', '2026-12-13');

    // Rostered: the 7th to the 11th (five dates). Leave: the 8th (also rostered) and the 12th. Distinct: six.
    expect($readiness->missingDays)->toBe(6)
        ->and($readiness->ready)->toBeFalse();

    // Rebuilding the 7th alone brings back one row: the four rostered dates and the Saturday of leave are still missing.
    AttendanceLeaveWorld::rebuild($w['employee'], '2026-12-07');
    $after = app(PayrollAttendance::class)->readiness([$w['employee']], '2026-12-07', '2026-12-13');

    expect($after->missingDays)->toBe(5);
});

it('reads the stored review reason of a worked whole-day leave day, which turns to missed_clock_out only when a recalculation sees the session stale (AC-19, D-29)', function () {
    $w = W::make();
    $id = W::request($w, '2026-12-08');
    World::approve($id, $w);

    $viewer = AttendanceSeed::actor('hlqb-viewer'.uniqid(), [AttendancePermissions::ATTENDANCE_VIEW]);
    $read = static function () use ($w, $viewer): array {
        $dayId = (string) AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $w['employee'])->where('business_date', '2026-12-08')->value('id');

        return app(GetAttendanceDayHandler::class)->handle(new GetAttendanceDay($dayId, $viewer));
    };

    // A clock-in on the leave date and no clock-out.
    W::clock($w, 'clock_in', '2026-12-08', '09:00');

    expect($read())->toMatchArray(['status' => 'on_leave', 'needs_review' => true, 'review_reason' => 'worked_on_leave']);

    // Ten hours on, the session is live and not stale: the same.
    AttendanceSeed::fixClock('2026-12-08 13:30:00.000');

    expect($read())->toMatchArray(['needs_review' => true, 'review_reason' => 'worked_on_leave']);

    // Seventeen hours on it is stale, and nothing has recalculated the day: the read says review is needed, with the reason it stored.
    AttendanceSeed::fixClock('2026-12-08 20:31:00.000');

    expect($read())->toMatchArray(['needs_review' => true, 'review_reason' => 'worked_on_leave']);

    // A recalculation that sees the stale session stores the other reason, which comes first.
    AttendanceLeaveWorld::rebuild($w['employee'], '2026-12-08');

    expect($read())->toMatchArray(['status' => 'on_leave', 'needs_review' => true, 'review_reason' => 'missed_clock_out'])
        ->and(AttendanceLeaveWorld::reproduce($w['employee'], '2026-12-08'))->toBe([]);
});
