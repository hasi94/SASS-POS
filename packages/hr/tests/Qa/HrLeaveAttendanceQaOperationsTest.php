<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceClockWorld;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceDayWorld;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceLeaveWorld;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Leave\Support\LeaveDecisionWorld as World;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Qa\HrLeaveAttendanceQaWorld as W;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-045 QA - a day through real operations only (AC-12 to AC-22, AC-26, AC-31,
| AC-32, AC-34, AC-36, AC-52)
|--------------------------------------------------------------------------
|
| Black box. A request is made, approved, cancelled or revoked through the leave
| handlers, a person clocks in and out through the clock-event handler at a
| named instant, and the stored day is compared with the number the spec states
| (not with a rebuild of itself). The shift of these worlds is 09:00 to 17:00
| with no scheduled break and 10 minutes' grace; the branch is Asia/Colombo
| (UTC+05:30); 2026-12-08 is a Tuesday. Requests are made at the fixture clock
| 2026-11-10; every other step names the instant it runs at.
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

it('excuses lateness only on a morning half and early leaving only on an afternoon half, whatever the person did, through real clock events (AC-14, AC-15, AC-16)', function (string $period, string $in, string $out, array $expect) {
    $w = W::make();
    $request = W::request($w, '2026-12-08', $period);
    World::approve($request, $w);

    $day = W::worked($w, '2026-12-08', $in, $out);

    expect($day)->toMatchArray($expect + ['leave_request_id' => $request, 'leave_paid_quantity' => '0.5000', 'leave_unpaid_quantity' => '0.0000'])
        ->and(AttendanceLeaveWorld::reproduce($w['employee'], '2026-12-08'))->toBe([]);
})->with([
    'morning half, in at 13:00, out at 17:00: 240 late minutes excused' => ['morning', '13:00', '17:00', ['late_minutes' => 0, 'early_leave_minutes' => 0, 'worked_minutes' => 240, 'status' => 'half_day', 'needs_review' => 0]],
    'morning half, in at 13:00, out at 16:30: the afternoon side is not excused' => ['morning', '13:00', '16:30', ['late_minutes' => 0, 'early_leave_minutes' => 30, 'worked_minutes' => 210, 'status' => 'absent', 'needs_review' => 0]],
    'afternoon half, in at 09:00, out at 13:00: 240 early minutes excused' => ['afternoon', '09:00', '13:00', ['late_minutes' => 0, 'early_leave_minutes' => 0, 'worked_minutes' => 240, 'status' => 'half_day', 'needs_review' => 0]],
    'afternoon half, in at 09:30, out at 13:00: the morning side is not excused' => ['afternoon', '09:30', '13:00', ['late_minutes' => 30, 'early_leave_minutes' => 0, 'worked_minutes' => 210, 'status' => 'absent', 'needs_review' => 0]],
    'afternoon half, a full day 09:12 to 17:12: the 12 late minutes stand and the day is late' => ['afternoon', '09:12', '17:12', ['late_minutes' => 12, 'early_leave_minutes' => 0, 'worked_minutes' => 480, 'status' => 'late', 'needs_review' => 0]],
    'morning half, the same full day: the lateness is excused and the day is present' => ['morning', '09:12', '17:12', ['late_minutes' => 0, 'early_leave_minutes' => 0, 'worked_minutes' => 480, 'status' => 'present', 'needs_review' => 0]],
]);

it('gives a colleague with no leave the late and early minutes the leave excused, and nothing else different (AC-15 control)', function () {
    $without = W::make();
    $late = W::worked($without, '2026-12-08', '13:00', '17:00');

    $other = W::make();
    $early = W::worked($other, '2026-12-08', '09:00', '13:00');

    expect($late)->toMatchArray(['late_minutes' => 240, 'early_leave_minutes' => 0, 'worked_minutes' => 240, 'status' => 'half_day', 'leave_request_id' => null, 'leave_paid_quantity' => '0.0000'])
        ->and($early)->toMatchArray(['late_minutes' => 0, 'early_leave_minutes' => 240, 'worked_minutes' => 240, 'status' => 'half_day', 'leave_request_id' => null]);
});

it('keeps both facts on a whole day of leave that was worked, flags it, and zeroes late and early whatever the punches were (AC-15, AC-17)', function () {
    $w = W::make();
    $request = W::request($w, '2026-12-08');
    World::approve($request, $w);

    $before = AttendanceSeed::snapshot('attendance_records');
    $day = W::worked($w, '2026-12-08', '10:30', '15:00');

    expect($day)->toMatchArray([
        'status' => 'on_leave', 'needs_review' => 1, 'review_reason' => 'worked_on_leave', 'worked_minutes' => 270,
        'late_minutes' => 0, 'early_leave_minutes' => 0, 'leave_request_id' => $request, 'leave_paid_quantity' => '1.0000', 'leave_unpaid_quantity' => '0.0000',
    ])
        ->and($day['first_in'])->not->toBeNull()
        ->and($day['last_out'])->not->toBeNull()
        // The leave, its ledger and the punches are as they were made: nothing was changed to reconcile the conflict.
        ->and(World::row($request)['status'])->toBe('approved')
        ->and(count(AttendanceSeed::snapshot('attendance_records')))->toBe(count($before) + 2);
});

it('makes two half-day requests on one date a whole day, links the lower request id whichever was made first, and keeps both quantities (AC-12, AC-16, AC-22)', function (bool $morningFirst, bool $samePaidType) {
    $w = W::make();
    $unpaid = LeaveSeed::type('HQU'.strtoupper(substr(uniqid(), -7)), ['is_paid' => false, 'requires_balance' => false]);
    $second = $samePaidType ? $w['type'] : $unpaid;

    $periods = $morningFirst ? ['morning', 'afternoon'] : ['afternoon', 'morning'];
    $first = W::request($w, '2026-12-08', $periods[0]);
    $other = W::request($w, '2026-12-08', $periods[1], $second);

    // Approve in the reverse of the creation order: the link must follow the id, never the order of approval.
    World::approve($other, $w);
    World::approve($first, $w);

    $day = (array) AttendanceLeaveWorld::row($w['employee'], '2026-12-08');
    $expectedLink = min($first, $other);

    expect($day)->toMatchArray(['status' => 'on_leave', 'needs_review' => 0, 'leave_request_id' => $expectedLink, 'worked_minutes' => 0])
        ->and([$day['leave_paid_quantity'], $day['leave_unpaid_quantity']])->toBe($samePaidType ? ['1.0000', '0.0000'] : ['0.5000', '0.5000']);

    // A whole day of leave made of two halves is a whole day: worked on it, the day is flagged.
    $worked = W::worked($w, '2026-12-08', '09:00', '17:00');

    expect($worked)->toMatchArray(['status' => 'on_leave', 'needs_review' => 1, 'review_reason' => 'worked_on_leave', 'leave_request_id' => $expectedLink]);
})->with([
    'morning made first, one paid type' => [true, true],
    'afternoon made first, one paid type' => [false, true],
    'morning made first, paid and unpaid' => [true, false],
    'afternoon made first, paid and unpaid' => [false, false],
]);

it('moves the link to the other request when the linked one is revoked, and removes the row of an unpunched future date when the last one goes (AC-22, AC-26)', function () {
    $w = W::make();
    $unpaid = LeaveSeed::type('HQU'.strtoupper(substr(uniqid(), -7)), ['is_paid' => false, 'requires_balance' => false]);
    $morning = W::request($w, '2026-12-08', 'morning');
    $afternoon = W::request($w, '2026-12-08', 'afternoon', $unpaid);
    World::approve($morning, $w);
    World::approve($afternoon, $w);

    $linked = min($morning, $afternoon);
    $kept = $linked === $morning ? $afternoon : $morning;
    $keptPaid = $kept === $morning;

    expect(AttendanceLeaveWorld::row($w['employee'], '2026-12-08'))->toMatchArray(['leave_request_id' => $linked, 'leave_paid_quantity' => '0.5000', 'leave_unpaid_quantity' => '0.5000']);

    World::revoke($linked, $w);

    expect(AttendanceLeaveWorld::row($w['employee'], '2026-12-08'))->toMatchArray([
        'status' => 'on_leave', 'leave_request_id' => $kept,
        'leave_paid_quantity' => $keptPaid ? '0.5000' : '0.0000', 'leave_unpaid_quantity' => $keptPaid ? '0.0000' : '0.5000',
    ])
        ->and(AttendanceLeaveWorld::reproduce($w['employee'], '2026-12-08'))->toBe([]);

    // The reproduction above deleted and rebuilt the row; the clock is still before the date, so revoking the last request removes it.
    World::revoke($kept, $w);

    expect(AttendanceLeaveWorld::rows($w['employee']))->toBe([]);
});

it('keeps overtime exactly as the punches make it on a leave day, and a leave decision alone changes no overtime record and audits none (AC-20)', function () {
    $w = W::make();
    $whole = W::request($w, '2026-12-08');
    $half = W::request($w, '2026-12-09', 'morning');
    $shortHalf = W::request($w, '2026-12-10', 'afternoon');

    // 600 minutes worked with the leave still pending: 120 over, one pending overtime record.
    $day = W::worked($w, '2026-12-08', '09:00', '19:00');

    expect($day)->toMatchArray(['overtime_minutes' => 120, 'status' => 'present'])
        ->and(AttendanceSeed::snapshot('overtime_records'))->toHaveCount(1);

    $record = array_values(AttendanceSeed::snapshot('overtime_records'))[0];
    $auditBefore = LeaveSeed::count('audit_logs');

    AttendanceClockWorld::at('2026-12-08T14:30:00Z');
    World::approve($whole, $w);

    $approved = (array) AttendanceLeaveWorld::row($w['employee'], '2026-12-08');
    $auditAfterApprove = LeaveSeed::count('audit_logs');

    // Whole-day leave: on leave and flagged, the 120 overtime minutes and the very same record untouched, one audit row (the decision's).
    expect($approved)->toMatchArray(['status' => 'on_leave', 'overtime_minutes' => 120, 'worked_minutes' => 600, 'needs_review' => 1])
        ->and(AttendanceSeed::snapshot('overtime_records'))->toBe([$record['id'] => $record])
        ->and($auditAfterApprove - $auditBefore)->toBe(1);

    World::revoke($whole, $w);

    expect(AttendanceLeaveWorld::row($w['employee'], '2026-12-08'))->toMatchArray(['status' => 'present', 'overtime_minutes' => 120, 'needs_review' => 0, 'leave_request_id' => null])
        ->and(AttendanceSeed::snapshot('overtime_records'))->toBe([$record['id'] => $record])
        ->and(LeaveSeed::count('audit_logs') - $auditAfterApprove)->toBe(1);

    // A morning half with 600 worked: the same 120. An afternoon half with 300 worked: none, and no record.
    World::approve($half, $w);
    W::clock($w, 'clock_in', '2026-12-09', '09:00');
    W::clock($w, 'clock_out', '2026-12-09', '19:00');
    World::approve($shortHalf, $w);
    W::clock($w, 'clock_in', '2026-12-10', '09:00');
    W::clock($w, 'clock_out', '2026-12-10', '14:00');

    expect(AttendanceLeaveWorld::row($w['employee'], '2026-12-09'))->toMatchArray(['status' => 'present', 'overtime_minutes' => 120, 'worked_minutes' => 600])
        ->and(AttendanceLeaveWorld::row($w['employee'], '2026-12-10'))->toMatchArray(['status' => 'half_day', 'overtime_minutes' => 0, 'worked_minutes' => 300])
        ->and(count(AttendanceSeed::snapshot('overtime_records')))->toBe(2);
});

it('keeps Monday\'s night session and Tuesday\'s leave on their own dates, and flags the session only when the leave is on Monday (AC-11, AC-17, lesson: the business date)', function (string $leaveDate, array $monday, array $tuesday) {
    $w = W::make(['start_time' => '22:00:00', 'end_time' => '06:00:00', 'crosses_midnight' => true, 'grace_minutes' => 5]);
    $request = W::request($w, $leaveDate);
    World::approve($request, $w);

    // Monday 22:03 local to Tuesday 06:30 local: one session, which belongs to Monday.
    W::clock($w, 'clock_in', '2026-12-07', '22:03');
    W::clock($w, 'clock_out', '2026-12-08', '06:30');

    $rows = AttendanceLeaveWorld::rows($w['employee']);

    expect($rows['2026-12-07'])->toMatchArray($monday);

    if ($tuesday === []) {
        expect(array_key_exists('2026-12-08', AttendanceLeaveWorld::rows($w['employee'])))->toBeFalse();
    } else {
        expect(AttendanceLeaveWorld::row($w['employee'], '2026-12-08'))->toMatchArray($tuesday);
    }

    // Each stored day is what deleting it and rebuilding it gives.
    expect(AttendanceLeaveWorld::reproduce($w['employee'], '2026-12-07'))->toBe([])
        ->and(AttendanceLeaveWorld::reproduce($w['employee'], '2026-12-08'))->toBe([]);
})->with([
    'leave on Tuesday: Monday is an ordinary night, Tuesday is on leave with nothing worked' => [
        '2026-12-08',
        ['status' => 'present', 'needs_review' => 0, 'leave_request_id' => null, 'leave_paid_quantity' => '0.0000', 'worked_minutes' => 507],
        ['status' => 'on_leave', 'needs_review' => 0, 'worked_minutes' => 0, 'first_in' => null, 'leave_paid_quantity' => '1.0000'],
    ],
    'leave on Monday: the night session is worked on whole-day leave and flagged; Tuesday has no row' => [
        '2026-12-07',
        ['status' => 'on_leave', 'needs_review' => 1, 'review_reason' => 'worked_on_leave', 'worked_minutes' => 507, 'late_minutes' => 0, 'early_leave_minutes' => 0, 'leave_paid_quantity' => '1.0000'],
        [],
    ],
]);

it('gives a day the same columns whatever order the leave decisions and the clock events arrive in, and equal to its own reproduction (AC-32, AC-36)', function () {
    // The clock events keep their order (a punch cannot arrive before the one it follows); the three approvals move among them.
    $punches = [
        ['clock_in', '2026-12-08', '09:00'], ['clock_out', '2026-12-08', '17:00'],
        ['clock_in', '2026-12-09', '13:00'], ['clock_out', '2026-12-09', '17:00'],
    ];

    $run = function (array $slots) use ($punches): array {
        // Requests are made at the fixture clock, whatever instant the previous run ended at.
        LeaveSeed::fixClock();
        $w = W::make();
        $requests = [
            W::request($w, '2026-12-08'),
            W::request($w, '2026-12-09', 'morning'),
            W::request($w, '2026-12-10'),
        ];

        // A slot is the number of clock events that come before that approval.
        foreach (array_keys($punches) as $position) {
            foreach ($slots as $index => $slot) {
                if ($slot === $position) {
                    AttendanceClockWorld::at(AttendanceDayWorld::utc($punches[max(0, $position - 1)][1], '23:00'));
                    World::approve($requests[$index], $w);
                }
            }

            W::clock($w, $punches[$position][0], $punches[$position][1], $punches[$position][2]);
        }

        foreach ($slots as $index => $slot) {
            if ($slot >= count($punches)) {
                AttendanceClockWorld::at('2026-12-09T20:00:00Z');
                World::approve($requests[$index], $w);
            }
        }

        $rows = AttendanceLeaveWorld::rows($w['employee']);

        foreach ($rows as &$row) {
            $row['leave_request_id'] = $row['leave_request_id'] === null ? null : array_search($row['leave_request_id'], $requests, true);
            $row['shift_id'] = $row['shift_id'] === null ? null : 'the shift';
        }

        unset($row);

        // Each stored day is also what deleting it and rebuilding it gives, in every placement.
        $differences = [];

        foreach (array_keys($rows) as $date) {
            $differences[$date] = AttendanceLeaveWorld::reproduce($w['employee'], $date);
        }

        return ['rows' => $rows, 'reproduction' => $differences];
    };

    $canonical = $run([0, 0, 0]);

    expect(array_keys($canonical['rows']))->toBe(['2026-12-08', '2026-12-09', '2026-12-10'])
        ->and(array_filter($canonical['reproduction']))->toBe([])
        ->and($canonical['rows']['2026-12-08'])->toMatchArray(['status' => 'on_leave', 'needs_review' => 1, 'review_reason' => 'worked_on_leave', 'leave_request_id' => 0, 'worked_minutes' => 480])
        ->and($canonical['rows']['2026-12-09'])->toMatchArray(['status' => 'half_day', 'leave_request_id' => 1, 'late_minutes' => 0, 'worked_minutes' => 240])
        ->and($canonical['rows']['2026-12-10'])->toMatchArray(['status' => 'on_leave', 'leave_request_id' => 2, 'needs_review' => 0]);

    // Every approval before, between and after the events, in a spread of placements (the three approvals move independently).
    $placements = [[4, 4, 4], [1, 3, 4], [2, 0, 4], [0, 2, 1], [3, 1, 0], [1, 1, 1], [2, 2, 2], [4, 0, 3], [3, 3, 3], [0, 4, 2]];

    foreach ($placements as $slots) {
        expect([implode(',', $slots) => $run($slots)])->toBe([implode(',', $slots) => $canonical]);
    }
});

it('corrects day rows written before this task over approved leave when a rebuild with no employee named walks them, skips and counts the locked row, and reaches an employee walked for leave alone (AC-34, AC-35)', function () {
    $open = W::make();
    $frozen = W::make();
    $leaveOnly = W::make();

    $requests = [];

    foreach (['open' => $open, 'frozen' => $frozen, 'leaveOnly' => $leaveOnly] as $name => $w) {
        $requests[$name] = W::request($w, '2026-12-15');
        World::approve($requests[$name], $w);
    }

    // The rows as the earlier version wrote them: absent, no link, no quantity.
    $stale = ['status' => 'absent', 'leave_request_id' => null, 'leave_paid_quantity' => 0, 'leave_unpaid_quantity' => 0];

    AttendanceSeed::dayUpdate($open['employee'], '2026-12-15', $stale);
    AttendanceSeed::dayUpdate($frozen['employee'], '2026-12-15', $stale + ['is_locked' => true, 'locked_ref' => 'PAY-1', 'locked_at' => '2026-12-29 00:00:00.000']);

    // The third has no row at all and no assignment: only the leave can make a reason to walk them.
    AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $leaveOnly['employee'])->delete();
    AttendanceSeed::connection()->table('shift_assignments')->where('employee_id', $leaveOnly['employee'])->delete();

    $lockedBefore = (array) AttendanceLeaveWorld::row($frozen['employee'], '2026-12-15');

    AttendanceSeed::fixClock('2026-12-30 03:00:00.000');
    $result = AttendanceDayWorld::rebuild('2026-12-14', '2026-12-18', AttendanceLeaveWorld::rebuilder());

    expect($result->employees)->toBeGreaterThanOrEqual(3)
        ->and($result->daysLockedSkipped)->toBeGreaterThanOrEqual(1)
        ->and(AttendanceLeaveWorld::row($open['employee'], '2026-12-15'))->toMatchArray(['status' => 'on_leave', 'leave_request_id' => $requests['open'], 'leave_paid_quantity' => '1.0000', 'leave_unpaid_quantity' => '0.0000'])
        ->and(AttendanceLeaveWorld::row($frozen['employee'], '2026-12-15'))->toBe($lockedBefore)
        ->and(AttendanceLeaveWorld::row($leaveOnly['employee'], '2026-12-15'))->toMatchArray(['status' => 'on_leave', 'leave_request_id' => $requests['leaveOnly'], 'shift_id' => null]);

    // The dates of the range that are not leave are what T-041 says: rostered, unpunched and over, so absent rows.
    expect(AttendanceLeaveWorld::row($open['employee'], '2026-12-16'))->toMatchArray(['status' => 'absent', 'leave_request_id' => null, 'leave_paid_quantity' => '0.0000']);
});

it('walks an employee whose approved leave sits on the first or on the last date of the range and nothing else, and no one whose leave is a day outside it (AC-34)', function () {
    $first = W::make();
    $last = W::make();
    $before = W::make();
    $after = W::make();

    $requests = [
        'first' => W::request($first, '2026-12-14', null, $first['calendar']),
        'last' => W::request($last, '2026-12-18', null, $last['calendar']),
        'before' => W::request($before, '2026-12-13', null, $before['calendar']),
        'after' => W::request($after, '2026-12-19', null, $after['calendar']),
    ];

    foreach (['first' => $first, 'last' => $last, 'before' => $before, 'after' => $after] as $name => $w) {
        World::approve($requests[$name], $w);

        // Leave alone is the reason to walk them: no roster, and the row the approval wrote is taken away.
        AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $w['employee'])->delete();
        AttendanceSeed::connection()->table('shift_assignments')->where('employee_id', $w['employee'])->delete();
    }

    AttendanceSeed::fixClock('2026-12-30 03:00:00.000');
    AttendanceDayWorld::rebuild('2026-12-14', '2026-12-18', AttendanceLeaveWorld::rebuilder());

    expect(array_keys(AttendanceLeaveWorld::rows($first['employee'])))->toBe(['2026-12-14'])
        ->and(array_keys(AttendanceLeaveWorld::rows($last['employee'])))->toBe(['2026-12-18'])
        ->and(AttendanceLeaveWorld::rows($before['employee']))->toBe([])
        ->and(AttendanceLeaveWorld::rows($after['employee']))->toBe([])
        ->and(AttendanceLeaveWorld::row($first['employee'], '2026-12-14'))->toMatchArray(['status' => 'on_leave', 'leave_request_id' => $requests['first']])
        ->and(AttendanceLeaveWorld::row($last['employee'], '2026-12-18'))->toMatchArray(['status' => 'on_leave', 'leave_request_id' => $requests['last']]);
});
