<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Leave\Features\DeactivateLeaveType\DeactivateLeaveType;
use Flexipos\Hr\Leave\Features\DeactivateLeaveType\DeactivateLeaveTypeHandler;
use Flexipos\Hr\Leave\Rows\RequestRows;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceLeaveWorld;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceMatrix;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceScenario;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Leave\Support\LeaveDecisionWorld as World;
use Flexipos\Hr\Tests\Leave\Support\LeaveDoorLog;
use Flexipos\Hr\Tests\Leave\Support\LeaveMatrix;
use Flexipos\Hr\Tests\Leave\Support\LeaveQueryLog;
use Flexipos\Hr\Tests\Leave\Support\LeaveRequestWorld;
use Flexipos\Hr\Tests\Leave\Support\LeaveScenario;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Support\HrSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-045 plan step 9 - what a leave operation may write to attendance (AC-28,
| AC-50, AC-51; the replacement of T-044 AC-56 and AC-65)
|--------------------------------------------------------------------------
|
| AC-28: only approved leave is on the days, so submission, rejection and the
| cancellation of a pending request write no attendance statement; the approval
| of the same request does. AC-51: under the door log, a leave operation writes
| `attendance_days` only inside the refresh door and `overtime_records` only
| inside the overtime reaction, and no other attendance table; an attendance
| operation writes no `leave_*` table; three planted writes are each reported.
| AC-50: the decisions' audit rows are as they were, a day change writes none,
| and an overtime reaction a refresh causes audits with the decision's actor.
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
 * The write statements of a log that name an attendance table.
 *
 * @param  list<array{connection: string, sql: string, caller: string}>  $entries
 * @return list<string>
 */
function lawWrites(array $entries): array
{
    return array_values(array_map(
        static fn (array $entry): string => $entry['sql'],
        array_filter($entries, static fn (array $entry): bool => LeaveQueryLog::isWrite($entry['sql']) && LeaveQueryLog::touchesAttendanceTable($entry['sql']))
    ));
}

it('writes no attendance statement on submission, rejection or the cancellation of a pending request, and the approval of the same request does (AC-28)', function () {
    $w = World::make();
    $log = LeaveQueryLog::attach();

    // Existing T-041 rows on the dates a pending request will cover, so a refresh of a pending request would show as a write.
    foreach (['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-14', '2026-12-15', '2026-12-16'] as $date) {
        AttendanceSeed::day($w['employee'], $date, ['shift_id' => $w['shift']]);
    }

    $days = AttendanceSeed::snapshot('attendance_days');

    // Submission, through the real handler.
    $rejected = $log->during(fn () => World::pending($w));
    $cancelled = $log->during(fn () => World::pending($w, ['from_date' => '2026-12-14', 'to_date' => '2026-12-15']));

    expect($log->entries)->not->toBe([])
        ->and(lawWrites($log->entries))->toBe([]);

    $log->entries = [];

    $log->during(function () use ($rejected, $cancelled, $w): void {
        World::reject($rejected, $w);
        World::cancel($cancelled, $w);
    });

    // Rejection and the cancellation of a pending request: statements were sent (leave's own), none on an attendance table that writes.
    expect($log->entries)->not->toBe([])
        ->and(lawWrites($log->entries))->toBe([])
        ->and(AttendanceSeed::snapshot('attendance_days'))->toBe($days)
        ->and(AttendanceSeed::snapshot('overtime_records'))->toBe([]);

    // Control: the approval of the same request writes the days.
    $again = World::pending($w);
    $log->entries = [];
    $log->during(fn () => World::approve($again, $w));

    expect(lawWrites($log->entries))->not->toBe([])
        ->and(AttendanceSeed::snapshot('attendance_days'))->not->toBe($days);
});

it('changes no day when a leave type is deactivated, however much leave it carries (AC-28)', function () {
    $w = World::make();
    $id = World::pending($w);

    World::approve($id, $w);

    $days = AttendanceSeed::snapshot('attendance_days');
    $log = LeaveQueryLog::attach();

    $log->during(fn () => app(DeactivateLeaveTypeHandler::class)->handle(new DeactivateLeaveType($w['type'], LeaveSeed::admin())));

    expect(LeaveSeed::row('leave_types', $w['type']))->toMatchArray(['is_active' => 0])
        ->and($log->entries)->not->toBe([])
        ->and(lawWrites($log->entries))->toBe([])
        ->and(AttendanceSeed::snapshot('attendance_days'))->toBe($days)
        ->and(array_keys(AttendanceLeaveWorld::rows($w['employee'])))->toBe(['2026-12-07', '2026-12-08', '2026-12-09']);
});

/**
 * Every leave operation's success script and a real decision run with counted dates, under the door log.
 */
function lawLeaveRun(): LeaveDoorLog
{
    $log = LeaveDoorLog::attach();
    $actor = LeaveSeed::admin();
    $scripts = LeaveScenario::scripts();
    $targets = [];

    foreach (array_keys($scripts) as $position => $slice) {
        $targets[$slice] = LeaveMatrix::targets('-law'.$position);
    }

    $log->during(static function () use ($scripts, $targets, $actor): void {
        foreach ($scripts as $slice => $script) {
            try {
                $script['refusal'][1]($actor, $targets[$slice]);
            } catch (HrRefused) {
                // A refusal script is meant to be refused.
            }

            $script['success']($actor, $targets[$slice]);
        }
    });

    // The scenario's fixture requests count no dates; a real request does. A day worked long and a stale decided overtime record
    // make the refresh run the overtime reaction as well, so both doors are used.
    $w = World::make();
    $approved = World::pending($w);
    $later = World::pending($w, ['from_date' => '2026-12-14', 'to_date' => '2026-12-15']);
    $in = AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-12-08T03:30:00Z', '2026-12-08');
    $out = AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_out', '2026-12-08T13:30:00Z', '2026-12-08');

    expect([$in, $out])->each->toBeString();

    $log->during(static function () use ($w, $approved, $later): void {
        World::approve($approved, $w);
        World::approve($later, $w);
        World::revoke($later, $w);
        World::cancel($approved, $w);
    });

    return $log;
}

it('writes attendance_days only inside the refresh door and overtime_records only inside the reaction, and no other attendance table, printed and not none (AC-51)', function () {
    $log = lawLeaveRun();
    $tables = $log->writtenTables();

    fwrite(STDOUT, "\nleave run wrote: ".implode(', ', array_map(static fn (string $table, int $count): string => "{$table} x{$count}", array_keys($tables), $tables))."\n");

    $day = array_values(array_filter($log->writes(), static fn (array $write): bool => $write['table'] === 'attendance_days'));
    $overtime = array_values(array_filter($log->writes(), static fn (array $write): bool => $write['table'] === 'overtime_records'));
    $kinds = array_values(array_unique(array_column($day, 'kind')));
    sort($kinds);

    // Liveness: the run wrote the day table (inserts, updates and deletes) and the overtime table, and all of it passed the rule.
    expect($log->entries)->not->toBe([])
        ->and($kinds)->toBe(['delete', 'insert', 'update'])
        ->and(count($overtime))->toBeGreaterThan(0)
        ->and($log->leaveViolations())->toBe([]);

    foreach ($day as $write) {
        expect($write['door'])->toBeTrue();
    }

    foreach ($overtime as $write) {
        expect([$write['door'], $write['reaction']])->toBe([true, true]);
    }

    // Leave tables are written, and the scenario touched employees' leave but no other attendance table.
    foreach (['leave_requests', 'leave_ledger_entries', 'leave_balances', 'leave_request_days'] as $leaveTable) {
        expect($tables)->toHaveKey($leaveTable);
    }

    foreach (['attendance_records', 'attendance_record_voids', 'attendance_corrections', 'shifts', 'shift_assignments'] as $other) {
        expect($tables)->not->toHaveKey($other);
    }
});

it('writes no leave table from any attendance operation, printed and not none (AC-51)', function () {
    $log = LeaveDoorLog::attach();
    $actor = AttendanceSeed::admin('att-for-law');

    foreach (array_keys(AttendanceScenario::scripts()) as $position => $slice) {
        $targets = AttendanceMatrix::targets('-law'.$position);

        $log->during(static function () use ($slice, $actor, $targets): void {
            AttendanceScenario::scripts()[$slice]['success']($actor, $targets);
        });
    }

    $tables = $log->writtenTables();

    fwrite(STDOUT, "\nattendance run wrote: ".implode(', ', array_keys($tables))."\n");

    expect(count($log->writes()))->toBeGreaterThan(20)
        ->and($tables)->toHaveKey('attendance_days')
        ->and($log->attendanceViolations())->toBe([]);
});

it('reports a leave operation writing attendance_records, one writing attendance_days outside the door, and an attendance operation writing a leave table (AC-51 mutations)', function () {
    // 1. A leave-side write of a punch table.
    $log = LeaveDoorLog::attach();
    $log->during(static fn () => LeaveSeed::connection()->table('attendance_records')->where('id', 'none')->update(['note' => 'x']));

    expect($log->leaveViolations())->toHaveCount(1)
        ->and($log->leaveViolations()[0])->toContain('wrote attendance_records');

    // 2. A leave-side write of a day outside the door.
    $log = LeaveDoorLog::attach();
    $log->during(static fn () => LeaveSeed::connection()->table('attendance_days')->where('id', 'none')->update(['status' => 'absent']));

    expect($log->leaveViolations())->toHaveCount(1)
        ->and($log->leaveViolations()[0])->toContain('outside the refresh door');

    // 3. An attendance-side write of a leave table.
    $log = LeaveDoorLog::attach();
    $log->during(static fn () => LeaveSeed::connection()->table('leave_requests')->where('id', 'none')->update(['status' => 'approved']));

    expect($log->attendanceViolations())->toHaveCount(1)
        ->and($log->attendanceViolations()[0])->toContain('wrote leave_requests');

    // Controls: a read of an attendance table and a write of a leave table are not leave violations.
    $log = LeaveDoorLog::attach();
    $log->during(static function (): void {
        LeaveSeed::connection()->table('attendance_days')->where('id', 'none')->get();
        LeaveSeed::connection()->table('leave_requests')->where('id', 'none')->update(['status' => 'approved']);
    });

    expect($log->leaveViolations())->toBe([]);
});

it('leaves the decisions\' audit rows as they were, writes none for a day, and none for an unchanged overtime (AC-50)', function () {
    $w = World::make();
    $id = World::pending($w);

    // A long day and its overtime record, so an overtime reaction could fire; the day stands, the record is as the rebuild made it.
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-12-08T03:30:00Z', '2026-12-08');
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_out', '2026-12-08T13:30:00Z', '2026-12-08');
    AttendanceLeaveWorld::rebuild($w['employee'], '2026-12-08');

    $overtime = AttendanceSeed::snapshot('overtime_records');
    $audit = count(HrSeed::audit());
    $row = (object) (array) LeaveSeed::row('leave_requests', $id);
    $shape = array_keys(app(RequestRows::class)->auditShape($row));

    World::approve($id, $w);

    $rows = HrSeed::audit();
    $added = array_slice($rows, $audit);

    // One audit row, the decision's: the same action and subject, and the `after` carries exactly the fields it always did.
    expect($overtime)->toHaveCount(1)
        ->and(AttendanceSeed::snapshot('overtime_records'))->toBe($overtime)
        ->and($added)->toHaveCount(1)
        ->and($added[0]['action'])->toBe('leave_approved')
        ->and($added[0]['subject_type'])->toBe('leave_request')
        ->and($added[0]['subject_id'])->toBe($id)
        ->and(array_keys((array) json_decode((string) $added[0]['after'], true)))->toBe($shape);

    // The same for the revocation: one row, and nothing for the day rows it removed or rewrote.
    $audit = count(HrSeed::audit());

    World::revoke($id, $w);

    $added = array_slice(HrSeed::audit(), $audit);

    expect($added)->toHaveCount(1)
        ->and($added[0]['action'])->toBe('leave_revoked')
        ->and(array_keys((array) json_decode((string) $added[0]['after'], true)))->toBe($shape);
});

it('audits an overtime reaction a refresh causes with the decision\'s actor, and as T-041 says (AC-50)', function () {
    $w = World::make();
    $id = World::pending($w);

    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-12-08T03:30:00Z', '2026-12-08');
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_out', '2026-12-08T13:30:00Z', '2026-12-08');

    // A day row and an approved overtime record that disagree with the punches (600 worked is 120 over; the record says 60).
    $day = AttendanceSeed::day($w['employee'], '2026-12-08', ['shift_id' => $w['shift'], 'worked_minutes' => 600, 'overtime_minutes' => 60, 'status' => 'present']);
    $record = AttendanceSeed::overtime($w['employee'], '2026-12-08', $day, $w['branch'], [
        'minutes' => 60, 'status' => 'approved', 'approved_by' => $w['approver'], 'approved_at' => '2026-11-10 08:00:00.000',
    ]);

    $audit = count(HrSeed::audit());

    World::approve($id, $w);

    $added = array_slice(HrSeed::audit(), $audit);
    $actions = array_column($added, 'action');

    // The approval's own row and the reaction's: the record is reopened at the new minutes, audited by the person who approved.
    expect($actions)->toContain('leave_approved')
        ->and($actions)->toContain('overtime_reopened')
        ->and(array_column($added, 'actor_id'))->toBe(array_fill(0, count($added), $w['approver']))
        ->and(LeaveSeed::row('overtime_records', $record))->toMatchArray(['status' => 'pending', 'minutes' => 120]);

    // No audit row names a day: a day is derived and was never audited.
    expect(array_values(array_unique(array_column($added, 'subject_type'))))->not->toContain('attendance_day');

    expect(LeaveRequestWorld::counts()['audit_logs'])->toBe($audit + count($added));
});
