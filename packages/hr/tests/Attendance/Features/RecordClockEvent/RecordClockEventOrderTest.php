<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features\RecordClockEvent;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceClockWorld as World;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 14 - RecordClockEvent, the order of the checks and the order
| of the events (AC-27, AC-35, Ruling 7)
|--------------------------------------------------------------------------
|
| AC-27: one request violating two adjacent rules returns the earlier rule's
| reason, for each adjacent pair: permission and shape, shape and replay, replay
| and employee, employee and acting, acting and branch, branch and time, time and
| locked day, locked day and limit, limit and sequence, sequence and duplicate.
| Each pair is also shown from the other side: with the earlier cause removed,
| the later one answers, so the test cannot be satisfied by a handler that never
| reaches the later rule.
|
| AC-35: a device-timed event is accepted only if inserting it at its instant
| leaves the whole ordered sequence valid.
*/

uses(TestCase::class);

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * A till event for the worker with a device time, as an offline till sends it.
 *
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function attDeviceEvent(string $worker, string $type, string $at, array $extra = []): array
{
    return array_merge(['employee_id' => $worker, 'type' => $type, 'source' => 'pos_terminal', 'occurred_at' => $at], $extra);
}

it('answers permission before shape: a caller without the key is not_permitted even for a malformed body (AC-27)', function () {
    $w = World::make();
    $nobody = AttendanceSeed::employee('nobody');

    World::refused(HrRefusal::NotPermitted, fn () => World::send(World::web($w['worker'], $w['branch'], 'lunch', ['colour' => 'red']), $nobody));

    // From the other side: the holder of the key gets the shape refusal for the same body.
    World::refused(HrRefusal::Validation, fn () => World::send(World::web($w['worker'], $w['branch'], 'lunch', ['colour' => 'red']), $w['manager']));
});

it('answers shape before replay: a malformed body is validation even when its id is stored (AC-27)', function () {
    $w = World::make();
    $id = strtoupper((string) Str::ulid());
    World::self($w, 'clock_in', ['id' => $id]);

    World::refused(HrRefusal::Validation, fn () => World::self($w, 'lunch', ['id' => $id]));

    // From the other side: the well-formed body is answered as a replay.
    expect(World::self($w, 'clock_in', ['id' => $id])->replayed)->toBeTrue();
});

it('answers replay before employee, acting, branch, time, locked day, limit, sequence and duplicate (AC-27)', function () {
    $w = World::make();
    $id = strtoupper((string) Str::ulid());
    World::self($w, 'clock_in', ['id' => $id]);

    // Every later rule would now refuse the same body: the employee is suspended, the branch inactive, the day locked.
    AttendanceSeed::connection()->table('employees')->where('id', $w['worker'])->update(['status' => 'suspended']);
    AttendanceSeed::connection()->table('branches')->where('id', $w['branch'])->update(['is_active' => false]);
    AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $w['worker'])->update(['is_locked' => true, 'locked_ref' => 'PAY-1', 'locked_at' => AttendanceSeed::NOW]);

    expect(World::send(World::web($w['worker'], $w['branch'], 'clock_in', ['id' => $id]), $w['manager'])->replayed)->toBeTrue();

    // From the other side: without the id the first of them answers.
    World::refused(HrRefusal::EmployeeNotActive, fn () => World::send(World::web($w['worker'], $w['branch'], 'clock_in'), $w['manager']));
});

it('answers not_found before employee_not_active (AC-27)', function () {
    $w = World::make();
    // A soft-deleted employee whose status is also not acting.
    $ghost = AttendanceSeed::employee('ghost', ['status' => 'suspended', 'deleted_at' => AttendanceSeed::NOW]);
    $suspended = AttendanceSeed::employee('suspended', ['status' => 'suspended']);

    World::refused(HrRefusal::NotFound, fn () => World::send(World::web($ghost, $w['branch'], 'clock_in'), $w['manager']));
    World::refused(HrRefusal::EmployeeNotActive, fn () => World::send(World::web($suspended, $w['branch'], 'clock_in'), $w['manager']));
});

it('answers employee_not_active before a branch refusal (AC-27)', function () {
    $w = World::make();
    $inactive = AttendanceSeed::branch('Asia/Colombo', false);
    AttendanceSeed::grant($w['manager'], [AttendancePermissions::ATTENDANCE_CLOCK_OTHERS], $inactive);
    $suspended = AttendanceSeed::employee('suspended', ['status' => 'suspended']);
    $active = AttendanceSeed::employee('active');

    World::refused(HrRefusal::EmployeeNotActive, fn () => World::send(World::web($suspended, $inactive, 'clock_in'), $w['manager']));
    World::refused(HrRefusal::ReferenceInactive, fn () => World::send(World::web($active, $inactive, 'clock_in'), $w['manager']));
});

it('answers a branch or terminal refusal before a time refusal (AC-27)', function () {
    $w = World::make();
    AttendanceSeed::connection()->table('terminals')->where('id', $w['terminal'])->update(['status' => 'revoked']);
    $future = '2026-03-03T03:30:00Z';

    // A revoked till sending an event dated a day ahead: the terminal is judged first.
    World::refused(HrRefusal::TerminalNotActive, fn () => World::send(attDeviceEvent($w['worker'], 'clock_in', $future, ['branch_id' => $w['branch']]), $w['worker'], $w['terminal']));

    // From the other side: an active till with the same time is refused for the time.
    $active = AttendanceSeed::terminal($w['branch']);

    World::refused(HrRefusal::TimeInFuture, fn () => World::send(attDeviceEvent($w['worker'], 'clock_in', $future), $w['worker'], $active));
});

it('answers a time refusal before a locked day (AC-27)', function () {
    $w = World::make();
    // An event dated a day ahead, on a date that is locked.
    AttendanceSeed::day($w['worker'], '2026-03-03', ['is_locked' => true, 'locked_ref' => 'PAY-1', 'locked_at' => AttendanceSeed::NOW]);

    World::refused(HrRefusal::TimeInFuture, fn () => World::send(attDeviceEvent($w['worker'], 'clock_in', '2026-03-03T03:30:00Z'), $w['worker'], $w['terminal']));

    // From the other side: in range, the same locked date is refused as locked.
    World::at('2026-03-03T03:30:00Z');

    World::refused(HrRefusal::DayLocked, fn () => World::send(attDeviceEvent($w['worker'], 'clock_in', '2026-03-03T03:30:00Z'), $w['worker'], $w['terminal']));
});

it('answers a locked day before the punch limit (AC-27)', function () {
    $w = World::make();
    AttendanceSeed::punchRun($w['worker'], $w['branch'], '2026-03-02', '2026-03-02T00:00:00Z', 50);
    AttendanceSeed::day($w['worker'], '2026-03-02', ['is_locked' => true, 'locked_ref' => 'PAY-1', 'locked_at' => AttendanceSeed::NOW]);

    World::refused(HrRefusal::DayLocked, fn () => World::self($w, 'break_end'));

    // From the other side: unlocked, the same event meets the limit.
    AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $w['worker'])->update(['is_locked' => false, 'locked_ref' => null, 'locked_at' => null]);

    World::refused(HrRefusal::PunchLimit, fn () => World::self($w, 'break_end'));
});

it('answers the punch limit before the sequence rules (AC-27)', function () {
    $w = World::make();
    // Fifty punches leave the employee at work; a clock-in would be already_clocked_in.
    AttendanceSeed::punchRun($w['worker'], $w['branch'], '2026-03-02', '2026-03-02T00:00:00Z', 50);

    World::refused(HrRefusal::PunchLimit, fn () => World::self($w, 'clock_in'));

    // From the other side: forty-nine punches leave room, and the sequence rule answers.
    AttendanceSeed::connection()->table('attendance_records')->where('type', 'break_end')->limit(1)->delete();
    $count = AttendanceSeed::count('attendance_records');

    expect($count)->toBe(49);

    World::refused(HrRefusal::AlreadyClockedIn, fn () => World::self($w, 'clock_in'));
});

it('answers the sequence rules before the unique key (AC-27)', function () {
    $w = World::make();
    AttendanceSeed::punch($w['worker'], $w['branch'], 'clock_in', '2026-03-02T03:30:00Z', '2026-03-02');

    // A second clock-in at the same instant is both a sequence refusal and a duplicate: the sequence is first.
    World::refused(HrRefusal::AlreadyClockedIn, fn () => World::self($w, 'clock_in'));

    // From the other side: the punch voided, only the key remains.
    $stored = AttendanceSeed::connection()->table('attendance_records')->value('id');
    AttendanceSeed::void((string) $stored, AttendanceSeed::correction($w['worker'], $w['branch'], $w['manager'], '2026-03-02'), $w['manager']);

    World::refused(HrRefusal::DuplicatePunch, fn () => World::self($w, 'clock_in'));
});

it('accepts an offline batch sent in time order, and stores each at its own instant (AC-35)', function () {
    $w = World::make('2026-03-02 12:00:00.000');
    $till = $w['terminal'];

    foreach ([['clock_in', '2026-03-02T03:30:00Z'], ['break_start', '2026-03-02T06:00:00Z'], ['break_end', '2026-03-02T06:30:00Z'], ['clock_out', '2026-03-02T11:30:00Z']] as [$type, $at]) {
        $result = World::send(attDeviceEvent($w['worker'], $type, $at), $w['worker'], $till);

        expect($result->punchedAt)->toBe(str_replace('Z', '.000Z', $at))
            ->and($result->timeSource)->toBe('device');
    }

    expect(array_column(World::punches(), 'type'))->toBe(['clock_in', 'break_start', 'break_end', 'clock_out'])
        ->and(World::day($w['worker'], '2026-03-02'))->toMatchArray(['worked_minutes' => 450, 'break_minutes' => 30]);
});

it('refuses a clock-out sent before its clock-in as not_clocked_in, and accepts it once the clock-in exists (AC-35, lead ruling)', function () {
    $w = World::make('2026-03-02 12:00:00.000');
    $till = $w['terminal'];

    World::refused(HrRefusal::NotClockedIn, fn () => World::send(attDeviceEvent($w['worker'], 'clock_out', '2026-03-02T11:30:00Z'), $w['worker'], $till));

    expect(World::punches())->toBe([]);

    World::send(attDeviceEvent($w['worker'], 'clock_in', '2026-03-02T03:30:00Z'), $w['worker'], $till);
    World::send(attDeviceEvent($w['worker'], 'clock_out', '2026-03-02T11:30:00Z'), $w['worker'], $till);

    expect(World::punches())->toHaveCount(2);
});

it('refuses an event inserted before a later punch when the whole sequence would then be invalid: sequence_invalid (AC-35)', function () {
    $w = World::make('2026-03-02 12:00:00.000');
    $till = $w['terminal'];
    World::send(attDeviceEvent($w['worker'], 'clock_in', '2026-03-02T03:30:00Z'), $w['worker'], $till);
    World::send(attDeviceEvent($w['worker'], 'clock_out', '2026-03-02T11:30:00Z'), $w['worker'], $till);

    $before = World::punches();

    // A second clock-out inside the finished session: the later clock-out would follow a clock-out.
    World::refused(HrRefusal::SequenceInvalid, fn () => World::send(attDeviceEvent($w['worker'], 'clock_out', '2026-03-02T08:00:00Z'), $w['worker'], $till));
    // A break end with no break start inside it.
    World::refused(HrRefusal::SequenceInvalid, fn () => World::send(attDeviceEvent($w['worker'], 'break_end', '2026-03-02T08:00:00Z'), $w['worker'], $till));

    expect(World::punches())->toBe($before);
});

it('accepts a break inserted inside a finished session, a break at a time, and re-derives the day (AC-35)', function () {
    $w = World::make('2026-03-02 12:00:00.000');
    $till = $w['terminal'];
    World::send(attDeviceEvent($w['worker'], 'clock_in', '2026-03-02T03:30:00Z'), $w['worker'], $till);
    World::send(attDeviceEvent($w['worker'], 'clock_out', '2026-03-02T11:30:00Z'), $w['worker'], $till);

    expect(World::day($w['worker'], '2026-03-02')['worked_minutes'])->toBe(480);

    World::send(attDeviceEvent($w['worker'], 'break_start', '2026-03-02T06:00:00Z'), $w['worker'], $till);
    World::send(attDeviceEvent($w['worker'], 'break_end', '2026-03-02T06:30:00Z'), $w['worker'], $till);

    expect(array_column(World::punches(), 'type'))->toBe(['clock_in', 'break_start', 'break_end', 'clock_out'])
        ->and(World::day($w['worker'], '2026-03-02'))->toMatchArray(['worked_minutes' => 450, 'break_minutes' => 30]);
});

it('refuses a break inserted inside a session at another branch, as sequence_invalid (AC-32, AC-35)', function () {
    $w = World::make('2026-03-02 12:00:00.000');
    $till = $w['terminal'];
    $elsewhere = AttendanceSeed::terminal($w['other']);
    AttendanceSeed::grant($w['worker'], [AttendancePermissions::ATTENDANCE_CLOCK], $w['other']);
    World::send(attDeviceEvent($w['worker'], 'clock_in', '2026-03-02T03:30:00Z'), $w['worker'], $till);
    World::send(attDeviceEvent($w['worker'], 'clock_out', '2026-03-02T11:30:00Z'), $w['worker'], $till);

    World::refused(HrRefusal::SequenceInvalid, fn () => World::send(attDeviceEvent($w['worker'], 'break_start', '2026-03-02T06:00:00Z'), $w['worker'], $elsewhere));
});

it('accepts a clock-in dated after the latest session\'s clock-out, and refuses one dated before an existing session (AC-35, Q-6)', function () {
    $w = World::make('2026-03-02 12:00:00.000');
    $till = $w['terminal'];
    World::send(attDeviceEvent($w['worker'], 'clock_in', '2026-03-02T05:00:00Z'), $w['worker'], $till);
    World::send(attDeviceEvent($w['worker'], 'clock_out', '2026-03-02T08:00:00Z'), $w['worker'], $till);

    // Alone, a clock-in before the session would be followed by another clock-in: refused.
    World::refused(HrRefusal::SequenceInvalid, fn () => World::send(attDeviceEvent($w['worker'], 'clock_in', '2026-03-02T03:30:00Z'), $w['worker'], $till));

    // After the latest clock-out: a second session on the same day (D-35).
    World::send(attDeviceEvent($w['worker'], 'clock_in', '2026-03-02T09:00:00Z'), $w['worker'], $till);

    expect(World::punches())->toHaveCount(3);
});

it('orders punches that share an instant clock-in, break start, break end, clock-out, and accepts them in that order (AC-35)', function () {
    $w = World::make('2026-03-02 12:00:00.000');
    $till = $w['terminal'];

    foreach (['clock_in', 'break_start', 'break_end', 'clock_out'] as $type) {
        World::send(attDeviceEvent($w['worker'], $type, '2026-03-02T05:00:00Z'), $w['worker'], $till);
    }

    expect(array_column(World::punches(), 'type'))->toBe(['clock_in', 'break_start', 'break_end', 'clock_out'])
        ->and(World::day($w['worker'], '2026-03-02')['worked_minutes'])->toBe(0);
});
