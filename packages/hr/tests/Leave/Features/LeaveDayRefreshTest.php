<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features;

use DateTimeImmutable;
use DateTimeZone;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Days\AttendanceForLeave;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceDayWorld;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceLeaveWorld;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Leave\Support\LeaveDecisionWorld as World;
use Flexipos\Hr\Tests\Leave\Support\LeaveQueryLog;
use Flexipos\Hr\Tests\Leave\Support\LeaveRequestWorld;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-045 plan step 8 - the three decisions refresh the days (AC-25 to AC-27,
| AC-29)
|--------------------------------------------------------------------------
|
| Approval, the cancellation of approved leave and revocation refresh exactly
| the request's counted dates in the decision's own transaction, through the one
| attendance door. Each stored day is proved by reproducing it: deleting it and
| running the rebuild for that employee and date gives the same row.
|
| The branch is Asia/Colombo (UTC+05:30) and the roster is S1, 09:00 to 17:00,
| Monday to Friday. 2026-12-07 is a Monday and 2026-12-12 a Saturday. The clock
| starts at 2026-11-10, so every date used is in the future until a case moves
| it; a rebuild at 2026-12-12 owes an absent row for rostered dates up to the
| 10th.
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
 * A punch of the world's employee, given as local Colombo `HH:MM`.
 *
 * @param  array<string, string>  $w
 */
function ldrPunch(array $w, string $type, string $date, string $local, ?string $employee = null): string
{
    $at = (new DateTimeImmutable($date.' '.$local.':00', new DateTimeZone('Asia/Colombo')))->setTimezone(new DateTimeZone('UTC'));

    return AttendanceSeed::punch($employee ?? $w['employee'], $w['branch'], $type, $at->format('Y-m-d\TH:i:s\Z'), $date);
}

/**
 * Rebuild one employee over a range as a person who may.
 *
 * @param  array<string, string>  $w
 */
function ldrRebuild(array $w, string $from, string $to, ?string $employee = null): void
{
    AttendanceDayWorld::rebuild($from, $to, AttendanceLeaveWorld::rebuilder(), ['employee_id' => $employee ?? $w['employee']]);
}

/**
 * The columns of a day the leave decides, for a short assertion.
 *
 * @param  array<string, mixed>|null  $day
 * @return array<string, mixed>|null
 */
function ldrLeaveOf(?array $day): ?array
{
    return $day === null ? null : [
        'status' => $day['status'], 'link' => $day['leave_request_id'], 'paid' => $day['leave_paid_quantity'],
        'unpaid' => $day['leave_unpaid_quantity'], 'review' => $day['review_reason'],
    ];
}

/**
 * The write statements of a log that name an attendance table.
 *
 * @param  list<array{connection: string, sql: string, caller: string}>  $entries
 * @return list<string>
 */
function ldrAttendanceWrites(array $entries): array
{
    return array_values(array_map(
        static fn (array $entry): string => $entry['sql'],
        array_filter($entries, static fn (array $entry): bool => LeaveQueryLog::isWrite($entry['sql']) && LeaveQueryLog::touchesAttendanceTable($entry['sql']))
    ));
}

it('turns an absent row into on_leave, gives a punched day the facts and the flag, and creates the rows of future dates (AC-25)', function () {
    $w = World::make();
    $first = World::pending($w);
    $future = World::pending($w, ['from_date' => '2026-12-14', 'to_date' => '2026-12-15']);

    ldrPunch($w, 'clock_in', '2026-12-08', '09:00');
    ldrPunch($w, 'clock_out', '2026-12-08', '19:00');

    LeaveSeed::fixClock('2026-12-12 03:00:00.000');
    ldrRebuild($w, '2026-12-07', '2026-12-09');

    // Before the approval: the T-041 rows, no leave on them, and the day worked long has its overtime record.
    $before = AttendanceLeaveWorld::rows($w['employee']);

    expect(array_keys($before))->toBe(['2026-12-07', '2026-12-08', '2026-12-09'])
        ->and(array_column($before, 'status', 'business_date'))->toBe(['2026-12-07' => 'absent', '2026-12-08' => 'present', '2026-12-09' => 'absent'])
        ->and(array_unique(array_column($before, 'leave_request_id')))->toBe([0 => null])
        ->and(AttendanceSeed::count('overtime_records'))->toBe(1);

    $overtime = AttendanceSeed::snapshot('overtime_records');
    $audit = LeaveSeed::count('audit_logs');

    World::approve($first, $w);

    $after = AttendanceLeaveWorld::rows($w['employee']);

    expect(ldrLeaveOf($after['2026-12-07']))->toBe(['status' => 'on_leave', 'link' => $first, 'paid' => '1.0000', 'unpaid' => '0.0000', 'review' => null])
        ->and(ldrLeaveOf($after['2026-12-09']))->toBe(['status' => 'on_leave', 'link' => $first, 'paid' => '1.0000', 'unpaid' => '0.0000', 'review' => null])
        // The punched day keeps both facts: its punches, and the leave with the flag.
        ->and(ldrLeaveOf($after['2026-12-08']))->toBe(['status' => 'on_leave', 'link' => $first, 'paid' => '1.0000', 'unpaid' => '0.0000', 'review' => 'worked_on_leave'])
        ->and($after['2026-12-08'])->toMatchArray(['worked_minutes' => 600, 'overtime_minutes' => 120, 'needs_review' => 1, 'late_minutes' => 0, 'early_leave_minutes' => 0])
        // The reaction that the approval caused changed nothing: the same overtime minutes, the same record, no overtime audit row.
        ->and(AttendanceSeed::snapshot('overtime_records'))->toBe($overtime)
        ->and(LeaveSeed::count('audit_logs'))->toBe($audit + 1);

    // A date with no row at all gets one, whatever the date: the future approval writes two.
    expect(array_keys(AttendanceLeaveWorld::rows($w['employee'])))->toBe(['2026-12-07', '2026-12-08', '2026-12-09']);

    World::approve($future, $w);

    $rows = AttendanceLeaveWorld::rows($w['employee']);

    expect(array_keys($rows))->toBe(['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-14', '2026-12-15'])
        ->and(ldrLeaveOf($rows['2026-12-14']))->toBe(['status' => 'on_leave', 'link' => $future, 'paid' => '1.0000', 'unpaid' => '0.0000', 'review' => null])
        ->and(ldrLeaveOf($rows['2026-12-15']))->toBe(['status' => 'on_leave', 'link' => $future, 'paid' => '1.0000', 'unpaid' => '0.0000', 'review' => null]);

    // Every stored day equals deleting it and rebuilding it.
    foreach (array_keys($rows) as $date) {
        expect([$date => AttendanceLeaveWorld::reproduce($w['employee'], $date)])->toBe([$date => []]);
    }
});

it('puts every date back as T-041 would on a revocation: absent, a zero row, the remaining leave, and no row for the rest (AC-26, AC-22)', function () {
    $w = World::make();
    $id = World::pending($w, ['leave_type_id' => $w['calendar'], 'from_date' => '2026-12-08', 'to_date' => '2026-12-13']);

    // A voided punch on Wednesday, so that date has a punch row and no effective punch.
    $in = ldrPunch($w, 'clock_in', '2026-12-09', '09:00');
    $correction = AttendanceSeed::correction($w['employee'], $w['branch'], $w['employee'], '2026-12-09');
    AttendanceSeed::void($in, $correction, $w['employee']);

    LeaveSeed::fixClock('2026-12-12 03:00:00.000');
    World::approve($id, $w);

    // Six counted dates, rostered or not: Tuesday to Sunday.
    $approved = AttendanceLeaveWorld::rows($w['employee']);

    expect(array_keys($approved))->toBe(['2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11', '2026-12-12', '2026-12-13'])
        ->and(array_unique(array_column($approved, 'status')))->toBe([0 => 'on_leave'])
        ->and($approved['2026-12-09'])->toMatchArray(['needs_review' => 0, 'worked_minutes' => 0]);

    // Another approved request now covers Thursday with half a day (a fixture: the handler would refuse the overlap).
    $second = LeaveSeed::request($w['employee'], $w['type'], $w['branch'], [
        'status' => 'approved', 'from_date' => '2026-12-10', 'to_date' => '2026-12-10', 'days' => '0.5000', 'is_half_day' => true, 'half_day_period' => 'morning',
    ]);
    LeaveSeed::requestDay($second, $w['employee'], '2026-12-10', ['quantity' => '0.5000']);

    World::revoke($id, $w);

    $rows = AttendanceLeaveWorld::rows($w['employee']);

    // Tuesday: a rostered date over the cutoff with no punch is the absent row. Wednesday: the voided punch keeps its zero row.
    // Thursday: the other request's half day stays, with the link moved. Friday (not over), Saturday and Sunday: no row.
    expect(array_keys($rows))->toBe(['2026-12-08', '2026-12-09', '2026-12-10'])
        ->and(ldrLeaveOf($rows['2026-12-08']))->toBe(['status' => 'absent', 'link' => null, 'paid' => '0.0000', 'unpaid' => '0.0000', 'review' => null])
        ->and(ldrLeaveOf($rows['2026-12-09']))->toBe(['status' => 'absent', 'link' => null, 'paid' => '0.0000', 'unpaid' => '0.0000', 'review' => null])
        ->and($rows['2026-12-09'])->toMatchArray(['worked_minutes' => 0, 'first_in' => null, 'needs_review' => 0])
        ->and(ldrLeaveOf($rows['2026-12-10']))->toBe(['status' => 'on_leave', 'link' => $second, 'paid' => '0.5000', 'unpaid' => '0.0000', 'review' => null])
        ->and(World::row($id)['status'])->toBe('cancelled')
        // No punch, void or correction went with them.
        ->and(AttendanceSeed::count('attendance_records'))->toBe(1)
        ->and(AttendanceSeed::count('attendance_record_voids'))->toBe(1);

    foreach (['2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11', '2026-12-12', '2026-12-13'] as $date) {
        expect([$date => AttendanceLeaveWorld::reproduce($w['employee'], $date)])->toBe([$date => []]);
    }
});

it('removes the rows of approved leave that is cancelled before it starts: a future Wednesday is not left as a phantom absence (AC-26)', function () {
    $w = World::make();
    $id = World::pending($w, ['leave_type_id' => $w['calendar'], 'from_date' => '2026-12-14', 'to_date' => '2026-12-16']);

    World::approve($id, $w);

    expect(array_keys(AttendanceLeaveWorld::rows($w['employee'])))->toBe(['2026-12-14', '2026-12-15', '2026-12-16']);

    World::cancel($id, $w);

    expect(AttendanceLeaveWorld::rows($w['employee']))->toBe([])
        ->and(AttendanceSeed::count('attendance_days'))->toBe(0)
        ->and(World::row($id)['status'])->toBe('cancelled');
});

it('refreshes exactly the counted dates: Friday and Monday of a working-day request, nothing else (AC-27)', function () {
    $w = World::make();
    $colleague = LeaveSeed::employee('ldr-colleague'.uniqid());
    $id = World::pending($w, ['from_date' => '2026-12-11', 'to_date' => '2026-12-14']);

    // Rows the refresh has no reason to touch: the weekend inside the range, dates outside it, and another employee's.
    foreach (['2026-12-07', '2026-12-12', '2026-12-13', '2026-12-17'] as $date) {
        AttendanceSeed::day($w['employee'], $date, ['status' => 'absent']);
    }

    foreach (['2026-12-11', '2026-12-12', '2026-12-14'] as $date) {
        AttendanceSeed::day($colleague, $date, ['status' => 'absent']);
    }

    $untouched = static fn (): array => array_values(array_filter(
        array_map(static fn (array $row): array => $row, AttendanceSeed::snapshot('attendance_days')),
        static fn (array $row): bool => ! ($row['employee_id'] === $w['employee'] && in_array(substr((string) $row['business_date'], 0, 10), ['2026-12-11', '2026-12-14'], true))
    ));

    $before = $untouched();

    World::approve($id, $w);

    $rows = AttendanceLeaveWorld::rows($w['employee']);

    expect($before)->toHaveCount(7)
        ->and($untouched())->toBe($before)
        ->and(array_keys($rows))->toBe(['2026-12-07', '2026-12-11', '2026-12-12', '2026-12-13', '2026-12-14', '2026-12-17'])
        ->and(ldrLeaveOf($rows['2026-12-11']))->toBe(['status' => 'on_leave', 'link' => $id, 'paid' => '1.0000', 'unpaid' => '0.0000', 'review' => null])
        ->and(ldrLeaveOf($rows['2026-12-14']))->toBe(['status' => 'on_leave', 'link' => $id, 'paid' => '1.0000', 'unpaid' => '0.0000', 'review' => null])
        // The weekend rows are the ones the fixture wrote: no leave on them.
        ->and($rows['2026-12-12']['leave_request_id'])->toBeNull()
        ->and($rows['2026-12-13']['leave_request_id'])->toBeNull();

    // The same holds on revocation: only the two dates move.
    $before = $untouched();

    World::revoke($id, $w);

    expect($untouched())->toBe($before)
        ->and(array_keys(AttendanceLeaveWorld::rows($w['employee'])))->toBe(['2026-12-07', '2026-12-12', '2026-12-13', '2026-12-17']);
});

it('leaves a Monday night session beside a Tuesday leave exactly as it was (AC-27, lesson 1)', function () {
    $w = World::make();
    $night = AttendanceSeed::shift('LDRN'.strtoupper(substr(uniqid(), -6)), ['start_time' => '22:00:00', 'end_time' => '06:00:00', 'crosses_midnight' => true, 'break_minutes' => 30, 'grace_minutes' => 5]);
    $worker = LeaveSeed::actor('ldr-night'.uniqid(), [LeavePermissions::REQUEST], $w['branch']);
    AttendanceSeed::assignment($worker, $night, ['weekdays' => [1, 2, 3, 4, 5]]);
    LeaveRequestWorld::fund($worker, $w['type'], '10.0000');

    // The request is made while it is still in the future; the clock moves on afterwards.
    $request = LeaveRequestWorld::send([
        'employee_id' => $worker, 'leave_type_id' => $w['type'], 'branch_id' => $w['branch'], 'from_date' => '2026-12-08', 'to_date' => '2026-12-08',
    ], $worker)->id;

    // Monday's session ends on Tuesday morning and belongs to Monday.
    ldrPunch($w, 'clock_in', '2026-12-07', '22:00', $worker);
    AttendanceSeed::punch($worker, $w['branch'], 'clock_out', '2026-12-08T00:30:00Z', '2026-12-07');

    LeaveSeed::fixClock('2026-12-12 03:00:00.000');
    ldrRebuild($w, '2026-12-07', '2026-12-07', $worker);

    $monday = AttendanceSeed::row('attendance_days', (string) AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $worker)->where('business_date', '2026-12-07')->value('id'));

    expect($monday)->not->toBeNull();

    World::approve($request, $w);

    // Monday: byte for byte as it was, `recalculated_at` included, because the refresh never read it. Tuesday: on leave, no flag.
    expect(AttendanceSeed::row('attendance_days', (string) $monday['id']))->toBe($monday)
        ->and(AttendanceLeaveWorld::row($worker, '2026-12-08'))->toMatchArray(['status' => 'on_leave', 'worked_minutes' => 0, 'needs_review' => 0, 'leave_request_id' => $request]);
});

it('refuses a decision over a locked day as day_locked with no attendance statement written, and succeeds after unlock (AC-29)', function () {
    $w = World::make();
    $id = World::pending($w);
    $log = LeaveQueryLog::attach();

    // Approval: a locked Tuesday in the range.
    $locked = AttendanceSeed::day($w['employee'], '2026-12-08', ['is_locked' => true, 'locked_ref' => 'PAY-1', 'locked_at' => '2026-12-09 00:00:00.000']);
    $snapshot = AttendanceSeed::snapshot('attendance_days');

    $refused = $log->during(fn () => HrRefusals::expect(HrRefusal::DayLocked, fn () => World::approve($id, $w)));

    expect($refused->field)->toBe('request_id')
        ->and(World::row($id)['status'])->toBe('pending')
        ->and(AttendanceSeed::snapshot('attendance_days'))->toBe($snapshot)
        ->and($log->entries)->not->toBe([])
        ->and(ldrAttendanceWrites($log->entries))->toBe([]);

    AttendanceSeed::connection()->table('attendance_days')->where('id', $locked)->update(['is_locked' => false, 'locked_ref' => null, 'locked_at' => null]);
    World::approve($id, $w);

    expect(array_keys(AttendanceLeaveWorld::rows($w['employee'])))->toBe(['2026-12-07', '2026-12-08', '2026-12-09']);

    // Revocation and the cancellation of approved leave: the same, once a day is locked after the approval.
    foreach (['revoke', 'cancel'] as $decision) {
        $locked = AttendanceSeed::dayUpdate($w['employee'], '2026-12-08', ['is_locked' => true, 'locked_ref' => 'PAY-2', 'locked_at' => '2026-12-09 00:00:00.000']);
        $snapshot = AttendanceSeed::snapshot('attendance_days');
        $log->entries = [];

        $refused = $log->during(fn () => HrRefusals::expect(HrRefusal::DayLocked, fn () => $decision === 'revoke' ? World::revoke($id, $w) : World::cancel($id, $w)));

        expect($refused->field)->toBe('request_id')
            ->and(World::row($id)['status'])->toBe('approved')
            ->and(AttendanceSeed::snapshot('attendance_days'))->toBe($snapshot)
            ->and(ldrAttendanceWrites($log->entries))->toBe([]);

        // After unlock the same decision succeeds and refreshes the dates (here: the future rows are removed).
        AttendanceSeed::connection()->table('attendance_days')->where('id', $locked)->update(['is_locked' => false, 'locked_ref' => null, 'locked_at' => null]);

        if ($decision === 'revoke') {
            World::revoke($id, $w);

            expect(World::row($id)['status'])->toBe('cancelled')
                ->and(AttendanceLeaveWorld::rows($w['employee']))->toBe([]);

            // Back to an approved request for the cancellation round: a new pending one, approved.
            $id = World::pending($w);
            World::approve($id, $w);
        } else {
            World::cancel($id, $w);

            expect(World::row($id)['status'])->toBe('cancelled')
                ->and(AttendanceLeaveWorld::rows($w['employee']))->toBe([]);
        }
    }
});

it('judges a decision locked from the day rows it is about to write, never from a refresh: the door reports a locked date and writes none (AC-29 door half)', function () {
    $w = World::make();
    $id = World::pending($w);
    World::approve($id, $w);

    $door = app(AttendanceForLeave::class);
    $day = (string) AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $w['employee'])->where('business_date', '2026-12-08')->value('id');

    AttendanceSeed::connection()->table('attendance_days')->where('id', $day)->update(['is_locked' => true, 'locked_ref' => 'PAY-1', 'locked_at' => '2026-12-09 00:00:00.000']);

    $before = AttendanceSeed::snapshot('attendance_days');
    $refresh = AttendanceSeed::connection()->transaction(fn () => $door->refreshDays($w['employee'], ['2026-12-07', '2026-12-08', '2026-12-09'], AttendanceSeed::ms('2026-12-12T03:00:00Z'), $w['approver']));

    // The locked date is reported and skipped; the other two are rewritten (their recalculated_at moves, nothing else).
    expect($refresh->locked)->toBe(['2026-12-08'])
        ->and($refresh->written)->toBe(2)
        ->and($refresh->removed)->toBe(0)
        ->and(AttendanceSeed::row('attendance_days', $day))->toBe($before[$day]);
});
