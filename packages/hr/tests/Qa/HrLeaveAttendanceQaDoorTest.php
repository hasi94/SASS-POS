<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Days\AttendanceForLeave;
use Flexipos\Hr\Attendance\Days\LeaveDayRefresh;
use Flexipos\Hr\Attendance\Rows\DayRows;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceClockWorld;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceCorrectionWorld;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceDayWorld;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceLeaveWorld;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Leave\Support\LeaveDecisionWorld as World;
use Flexipos\Hr\Tests\Leave\Support\LeaveDoorLog;
use Flexipos\Hr\Tests\Leave\Support\LeaveRequestWorld;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Qa\HrLeaveAttendanceQaWorld as W;
use LogicException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-045 QA - the refresh door and the one deletion, black box (AC-27, AC-29,
| AC-33, AC-53)
|--------------------------------------------------------------------------
|
| The developer tests call the door with a few dates. These call it the way a
| hostile or careless caller would: outside a transaction, with nothing, with one
| date too many, with the dates out of order and repeated, and through the three
| leave decisions for a request that counts no date at all (the spec's own
| example of D-40). The deletion helper is called with an id nothing holds.
|
| Clock: requests are made at 2026-11-10; the decisions that need a later clock
| stand at 2026-12-12 03:00Z.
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
 * The attendance_days rows an employee has, by date.
 *
 * @return array<string, array<string, mixed>>
 */
function hlqdDays(string $employee): array
{
    return AttendanceLeaveWorld::rows($employee);
}

it('refuses the refresh outside a transaction, with nothing, and with one date more than a request can count, and accepts exactly 366 (AC-27, AC-53)', function () {
    $door = app(AttendanceForLeave::class);
    $nobody = AttendanceSeed::employee('hlqd-nobody'.uniqid());
    $now = AttendanceSeed::ms('2026-12-12T03:00:00Z');

    // Outside a transaction: a logic error, nothing written.
    expect(fn () => $door->refreshDays($nobody, ['2026-12-08'], $now, $nobody))->toThrow(LogicException::class);

    // With no date, inside a transaction.
    expect(fn () => AttendanceSeed::connection()->transaction(fn () => $door->refreshDays($nobody, [], $now, $nobody)))->toThrow(LogicException::class);

    $dates = [];

    for ($date = new \DateTimeImmutable('2026-01-01'); count($dates) < 367; $date = $date->modify('+1 day')) {
        $dates[] = $date->format('Y-m-d');
    }

    // 367 distinct dates is one too many.
    expect(fn () => AttendanceSeed::connection()->transaction(fn () => $door->refreshDays($nobody, $dates, $now, $nobody)))->toThrow(LogicException::class);

    // 366 distinct dates is the bound itself and is accepted: an employee with no punch, no leave and no roster has no basis anywhere.
    $refresh = AttendanceSeed::connection()->transaction(fn () => $door->refreshDays($nobody, array_slice($dates, 0, 366), $now, $nobody));

    expect($refresh)->toBeInstanceOf(LeaveDayRefresh::class)
        ->and([$refresh->written, $refresh->removed, $refresh->untouched, $refresh->locked])->toBe([0, 0, 366, []])
        ->and(hlqdDays($nobody))->toBe([]);

    // 366 entries that repeat one date are one date: duplicates are not counted against the bound.
    $repeated = AttendanceSeed::connection()->transaction(fn () => $door->refreshDays($nobody, array_fill(0, 400, '2026-12-08'), $now, $nobody));

    expect([$repeated->written, $repeated->removed, $repeated->untouched])->toBe([0, 0, 1]);
});

it('reads the dates in any order and with repeats as the sorted distinct list, and refreshes every one of them (AC-27)', function () {
    $w = World::make();

    foreach (['2026-12-08', '2026-12-09', '2026-12-10'] as $date) {
        World::approve(World::pending($w, ['from_date' => $date, 'to_date' => $date]), $w);
    }

    $rows = hlqdDays($w['employee']);

    expect(array_keys($rows))->toBe(['2026-12-08', '2026-12-09', '2026-12-10']);

    // Scribble over every row, then refresh with the dates shuffled and repeated: all three come back, the order is the door's business.
    AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $w['employee'])->update(['status' => 'present', 'worked_minutes' => 77, 'leave_request_id' => null, 'leave_paid_quantity' => 0]);

    $refresh = AttendanceSeed::connection()->transaction(fn () => app(AttendanceForLeave::class)->refreshDays($w['employee'], ['2026-12-10', '2026-12-08', '2026-12-10', '2026-12-09', '2026-12-08'], AttendanceSeed::ms('2026-11-10T09:00:00Z'), $w['approver']));

    expect([$refresh->written, $refresh->removed, $refresh->untouched, $refresh->locked])->toBe([3, 0, 0, []]);

    $again = hlqdDays($w['employee']);

    foreach ($rows as $date => $row) {
        expect([$date => $again[$date]])->toBe([$date => $row]);
    }
});

it('reports a locked date and writes nothing for it while the unlocked dates beside it are written (AC-29 door half)', function () {
    $w = World::make();
    $a = World::pending($w, ['from_date' => '2026-12-08', 'to_date' => '2026-12-08']);
    $b = World::pending($w, ['from_date' => '2026-12-09', 'to_date' => '2026-12-09']);
    World::approve($a, $w);
    World::approve($b, $w);

    AttendanceSeed::dayUpdate($w['employee'], '2026-12-09', ['is_locked' => true, 'status' => 'present', 'worked_minutes' => 55]);
    AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $w['employee'])->where('business_date', '2026-12-08')->update(['status' => 'present', 'worked_minutes' => 66]);

    $locked = hlqdDays($w['employee'])['2026-12-09'];

    $refresh = AttendanceSeed::connection()->transaction(fn () => app(AttendanceForLeave::class)->refreshDays($w['employee'], ['2026-12-08', '2026-12-09'], AttendanceSeed::ms('2026-12-12T03:00:00Z'), $w['approver']));

    expect($refresh->locked)->toBe(['2026-12-09'])
        ->and($refresh->written)->toBe(1)
        ->and(hlqdDays($w['employee'])['2026-12-09'])->toBe($locked)
        ->and(hlqdDays($w['employee'])['2026-12-08'])->toMatchArray(['status' => 'on_leave', 'worked_minutes' => 0, 'leave_request_id' => $a]);
});

it('completes approval, approved cancellation and revocation of a request that counts no date, writing no attendance_days row and refusing nothing (AC-27, D-40)', function () {
    $w = World::make();
    $approve = World::pending($w, ['from_date' => '2026-12-08', 'to_date' => '2026-12-08']);
    $cancel = World::pending($w, ['from_date' => '2026-12-09', 'to_date' => '2026-12-09']);
    $revoke = World::pending($w, ['from_date' => '2026-12-10', 'to_date' => '2026-12-10']);

    // Take every counted date away by fixture: the three requests now count no date (a working-day request over a weekend would, were it allowed).
    LeaveSeed::connection()->table('leave_request_days')->whereIn('leave_request_id', [$approve, $cancel, $revoke])->delete();

    $log = LeaveDoorLog::attach();

    $log->during(function () use ($w, $approve, $cancel, $revoke): void {
        World::approve($approve, $w);
        World::approve($cancel, $w);
        World::approve($revoke, $w);
        World::cancel($cancel, $w);
        World::revoke($revoke, $w);
    });

    $writes = $log->writes();
    $tables = array_values(array_unique(array_column($writes, 'table')));

    expect(World::row($approve)['status'])->toBe('approved')
        ->and(World::row($cancel)['status'])->toBe('cancelled')
        ->and(World::row($revoke)['status'])->toBe('cancelled')
        ->and($tables)->toContain('leave_requests')
        ->and($tables)->toContain('leave_ledger_entries')
        ->and(array_values(array_filter($writes, static fn (array $write): bool => $write['table'] === 'attendance_days')))->toBe([])
        ->and(array_values(array_filter($writes, static fn (array $write): bool => $write['table'] === 'overtime_records')))->toBe([])
        ->and(hlqdDays($w['employee']))->toBe([]);
});

it('keeps the empty-list refusal of the door for every other caller while a decision of such a request completes (AC-27)', function () {
    $w = World::make();
    $id = World::pending($w, ['from_date' => '2026-12-08', 'to_date' => '2026-12-08']);
    LeaveSeed::connection()->table('leave_request_days')->where('leave_request_id', $id)->delete();
    World::approve($id, $w);

    expect(World::row($id)['status'])->toBe('approved')
        ->and(fn () => AttendanceSeed::connection()->transaction(fn () => app(AttendanceForLeave::class)->refreshDays($w['employee'], [], AttendanceSeed::ms('2026-12-12T03:00:00Z'), $w['approver'])))->toThrow(LogicException::class);
});

it('removes a day row only by an id that names an unlocked row, and fails closed for an id nothing holds or a locked one (AC-33)', function () {
    $employee = AttendanceSeed::employee('hlqd-del'.uniqid());
    $open = AttendanceSeed::day($employee, '2026-12-08');
    $locked = AttendanceSeed::day($employee, '2026-12-09', ['is_locked' => true]);
    $rows = app(DayRows::class);

    expect(fn () => $rows->removeIfUnlocked('01JZZZZZZZZZZZZZZZZZZZZZZZ'))->toThrow(LogicException::class)
        ->and(fn () => $rows->removeIfUnlocked($locked))->toThrow(LogicException::class)
        ->and(array_keys(hlqdDays($employee)))->toBe(['2026-12-08', '2026-12-09']);

    $rows->removeIfUnlocked($open);

    expect(array_keys(hlqdDays($employee)))->toBe(['2026-12-09']);
});

it('keeps a leave row that an overtime record names, whatever the record\'s status or type, and still removes the same row when no record names it (AC-33, D-39)', function (string $status, string $type) {
    $w = W::make();
    $id = W::request($w, '2026-12-15');
    World::approve($id, $w);

    $day = (string) AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $w['employee'])->where('business_date', '2026-12-15')->value('id');
    $decided = $status === 'approved' ? ['approved_by' => $w['approver'], 'approved_at' => '2026-11-10 08:00:00.000'] : ($status === 'rejected' ? ['rejected_by' => $w['approver'], 'rejected_at' => '2026-11-10 08:00:00.000', 'decision_note' => 'No.'] : []);
    $record = AttendanceSeed::overtime($w['employee'], '2026-12-15', $day, $w['branch'], ['status' => $status, 'type' => $type, 'minutes' => 45] + $decided);

    World::revoke($id, $w);

    // The row stays, on the same id, with no leave on it; the record is still there and still names it.
    expect(AttendanceLeaveWorld::row($w['employee'], '2026-12-15'))->toMatchArray(['leave_request_id' => null, 'leave_paid_quantity' => '0.0000'])
        ->and((string) AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $w['employee'])->where('business_date', '2026-12-15')->value('id'))->toBe($day)
        ->and(AttendanceSeed::row('overtime_records', $record))->toMatchArray(['attendance_day_id' => $day]);

    // Control: the same revocation with no record is the one that removes the row.
    $other = W::make();
    $otherId = W::request($other, '2026-12-15');
    World::approve($otherId, $other);
    World::revoke($otherId, $other);

    expect(AttendanceLeaveWorld::rows($other['employee']))->toBe([]);
})->with([
    'pending, normal' => ['pending', 'normal'],
    'approved, normal' => ['approved', 'normal'],
    'rejected, normal' => ['rejected', 'normal'],
    'cancelled, normal' => ['cancelled', 'normal'],
    'approved, a type the code does not build' => ['approved', 'holiday'],
]);

it('deletes only a day row, only from the refresh door, over every operation that recalculates a day; no punch, void, correction or overtime row is ever deleted (AC-33, AC-51)', function () {
    $w = W::make();
    $worked = W::request($w, '2026-12-08');
    $future = W::request($w, '2026-12-15');
    $half = W::request($w, '2026-12-10', 'morning');

    foreach ([$worked, $future, $half] as $id) {
        World::approve($id, $w);
    }

    $log = LeaveDoorLog::attach();

    $log->during(function () use ($w, $worked, $future): void {
        // A long day on whole-day leave (an overtime record is made), a session left open and closed by the next day's clock-in.
        W::worked($w, '2026-12-08', '09:00', '19:00');
        W::clock($w, 'clock_in', '2026-12-09', '09:00');
        W::clock($w, 'clock_in', '2026-12-10', '13:00');
        W::clock($w, 'clock_out', '2026-12-10', '17:00');

        // A correction that replaces the clock-out of the 10th.
        $out = (string) AttendanceSeed::connection()->table('attendance_records')->where('employee_id', $w['employee'])->where('business_date', '2026-12-10')->where('type', 'clock_out')->value('id');
        AttendanceClockWorld::at('2026-12-11T05:00:00Z');
        $made = AttendanceCorrectionWorld::request([
            'employee_id' => $w['employee'], 'branch_id' => $w['branch'], 'business_date' => '2026-12-10', 'reason' => 'A correction.',
            'changes' => [['op' => 'void', 'record_id' => $out], ['op' => 'add', 'type' => 'clock_out', 'at' => '2026-12-10T10:30:00Z']],
        ], $w['employee']);
        AttendanceCorrectionWorld::approve($made->id, $w['branch'], $w['approver']);

        // Two rebuilds, then the leave decisions: the revocation of future leave removes its row; the other revocation rewrites a worked day.
        AttendanceLeaveWorld::rebuild($w['employee'], '2026-12-08');
        AttendanceDayWorld::rebuild('2026-12-07', '2026-12-18', AttendanceLeaveWorld::rebuilder(), ['employee_id' => $w['employee']]);
        World::revoke($future, $w);
        World::revoke($worked, $w);
    });

    $deletes = array_values(array_filter($log->writes(), static fn (array $write): bool => $write['kind'] === 'delete'));
    $tables = array_values(array_unique(array_column($log->writes(), 'table')));

    fwrite(STDOUT, "\nscenario statements examined: ".count($log->entries).', writes '.count($log->writes()).', deletes '.count($deletes)."\n");

    // Liveness: the scenario really wrote punches, voids, a correction, a day and an overtime record.
    foreach (['attendance_records', 'attendance_record_voids', 'attendance_corrections', 'attendance_days', 'overtime_records'] as $table) {
        expect($tables)->toContain($table);
    }

    expect($deletes)->toHaveCount(1)
        ->and($deletes[0]['table'])->toBe('attendance_days')
        ->and($deletes[0]['door'])->toBeTrue()
        ->and(AttendanceLeaveWorld::row($w['employee'], '2026-12-15'))->toBeNull()
        ->and(AttendanceLeaveWorld::row($w['employee'], '2026-12-08'))->toMatchArray(['status' => 'present', 'overtime_minutes' => 120]);
});

it('fails an approval closed, with an error and nothing written, when the refresh meets a locked day the decision did not see (AC-29, AC-30)', function () {
    $w = W::make();
    $id = W::request($w, '2026-12-08');

    // A day payroll locked, and a decision whose own look at the locks is blind to it: the door must still never write the row.
    AttendanceSeed::day($w['employee'], '2026-12-08', ['shift_id' => $w['shift'], 'is_locked' => true, 'locked_ref' => 'PAY-QA', 'locked_at' => '2026-11-09 00:00:00.000', 'worked_minutes' => 123, 'status' => 'present']);
    $locked = AttendanceLeaveWorld::row($w['employee'], '2026-12-08');
    $counts = LeaveRequestWorld::counts();

    app()->instance(DayRows::class, new class(app(TenantConnection::class)) extends DayRows
    {
        public function lockedDatesInRangeShared(string $employeeId, string $from, string $to): array
        {
            return [];
        }
    });

    expect(fn () => World::approve($id, $w))->toThrow(LogicException::class)
        ->and(World::row($id)['status'])->toBe('pending')
        ->and(LeaveRequestWorld::counts())->toBe($counts)
        ->and(AttendanceLeaveWorld::row($w['employee'], '2026-12-08'))->toBe($locked);
});
