<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Hr\AttendanceDay;
use Flexipos\Hr\Attendance\Features\RebuildAttendanceDays\RebuildAttendanceDays;
use Flexipos\Hr\Attendance\Features\RebuildAttendanceDays\RebuildAttendanceDaysHandler;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Attendance\Support\DayStatus;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceClockWorld;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Leave\Support\LeaveDecisionWorld as World;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use ReflectionClass;
use ReflectionParameter;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 plan step 17 - AC-57, AC-58: leave and attendance leave each other
| alone
|--------------------------------------------------------------------------
|
| AC-57: clock in, take a break and clock out on a date covered by approved
| leave. Each event is accepted as it would be without leave, the day is the one
| the punches imply (the same figures as a colleague's with no leave on that
| date), and the request and its ledger are as they were.
|
| AC-58: a rebuild before and after approval gives the same day rows; the day
| status vocabulary is unchanged (no `on_leave`); no day carries a leave
| reference; the attendance contract still returns the fields it returned; and
| approving, rejecting or cancelling never changes an employee's status,
| `perm_version` or any `employees` column.
|
| The branch is Asia/Colombo (UTC+05:30): 03:30Z is 09:00 there.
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
 * The leave tables as they stand, for a before-and-after comparison.
 *
 * @return array<string, array<string, array<string, mixed>>>
 */
function leaveAiLeaveRows(): array
{
    $tables = [];

    foreach (['leave_requests' => 'id', 'leave_ledger_entries' => 'id', 'leave_balances' => 'id'] as $table => $key) {
        $tables[$table] = LeaveSeed::snapshot($table);
    }

    return $tables;
}

/**
 * One working day for a worker: in at 09:00, a break from 12:00 to 12:30, out at 17:00, local time, through the handlers.
 *
 * @return list<string> the instants of the four events, as the results returned them
 */
function leaveAiWorkDay(string $worker, string $branch, string $date): array
{
    $at = [
        'clock_in' => $date.'T03:30:00Z', 'break_start' => $date.'T06:30:00Z', 'break_end' => $date.'T07:00:00Z', 'clock_out' => $date.'T11:30:00Z',
    ];
    $done = [];

    foreach ($at as $type => $instant) {
        AttendanceClockWorld::at($instant);

        $done[] = AttendanceClockWorld::send(AttendanceClockWorld::web($worker, $branch, $type), $worker)->type;
    }

    return $done;
}

/**
 * A worker's day row without what differs between two workers or two runs.
 *
 * @return array<string, mixed>|null
 */
function leaveAiFigures(string $worker, string $date): ?array
{
    $day = AttendanceClockWorld::day($worker, $date);

    if ($day === null) {
        return null;
    }

    unset($day['id'], $day['employee_id'], $day['recalculated_at']);

    return $day;
}

it('accepts clock in, a break and clock out on an approved leave date exactly as on a date with no leave, leaving the request and ledger alone (AC-57)', function () {
    $w = World::make();
    $colleague = LeaveSeed::actor('ai-colleague'.uniqid(), [AttendancePermissions::ATTENDANCE_CLOCK], $w['branch']);

    AttendanceSeed::grant($w['employee'], [AttendancePermissions::ATTENDANCE_CLOCK], $w['branch']);
    AttendanceSeed::assignment($colleague, $w['shift'], ['weekdays' => [1, 2, 3, 4, 5]]);

    $id = World::pending($w, ['from_date' => '2026-12-08', 'to_date' => '2026-12-08']);
    World::approve($id, $w);

    $leave = leaveAiLeaveRows();

    // The employee with approved leave on Tuesday 2026-12-08, and a colleague with none, work the same day.
    expect(leaveAiWorkDay($w['employee'], $w['branch'], '2026-12-08'))->toBe(['clock_in', 'break_start', 'break_end', 'clock_out'])
        ->and(leaveAiWorkDay($colleague, $w['branch'], '2026-12-08'))->toBe(['clock_in', 'break_start', 'break_end', 'clock_out']);

    $withLeave = leaveAiFigures($w['employee'], '2026-12-08');
    $without = leaveAiFigures($colleague, '2026-12-08');

    expect($withLeave)->not->toBeNull()
        ->and((int) $withLeave['worked_minutes'])->toBe(450)
        ->and($withLeave['status'])->not->toBe('absent')
        ->and($withLeave)->toBe($without)
        // Neither module flagged, refused or corrected the other.
        ->and(leaveAiLeaveRows())->toBe($leave)
        ->and(World::row($id)['status'])->toBe('approved');
});

it('writes the absent row a rebuild would have written with no leave, before and after approval: the rows are identical (AC-58)', function () {
    $w = World::make();
    $rebuilder = LeaveSeed::actor('ai-rebuilder'.uniqid(), [AttendancePermissions::ATTENDANCE_RECALCULATE]);
    $id = World::pending($w, ['from_date' => '2026-12-08', 'to_date' => '2026-12-09']);

    // The cutoff of an absent row is the UTC date less two days: on the 12th it is the 10th, so the 8th and 9th are over.
    LeaveSeed::fixClock('2026-12-12 09:00:00.000');

    $rebuild = fn () => app(RebuildAttendanceDaysHandler::class)->handle(new RebuildAttendanceDays(['from' => '2026-12-07', 'to' => '2026-12-10', 'employee_id' => $w['employee']], $rebuilder));
    $rows = fn (): array => array_map(static function (array $day): array {
        unset($day['id'], $day['recalculated_at']);

        return $day;
    }, array_values((array) AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $w['employee'])->orderBy('business_date')->get()->map(static fn (object $row): array => (array) $row)->all()));

    $rebuild();
    $before = $rows();

    World::approve($id, $w);
    $rebuild();
    $after = $rows();

    expect(array_column($before, 'business_date'))->toBe(['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10'])
        ->and(array_unique(array_column($before, 'status')))->toBe(['absent'])
        ->and($after)->toBe($before)
        ->and(World::row($id)['status'])->toBe('approved');
});

it('keeps the day status vocabulary and the day columns free of leave, and the attendance contract\'s fields as they were (AC-58)', function () {
    expect(array_map(static fn (DayStatus $status): string => $status->value, DayStatus::cases()))->toBe(['present', 'late', 'half_day', 'absent'])
        ->and(DayStatus::tryFrom('on_leave'))->toBeNull();

    foreach (AttendanceSeed::connection()->getSchemaBuilder()->getColumnListing('attendance_days') as $column) {
        // `early_leave_minutes` is leaving early; what is refused is a reference to a leave request or a leave type.
        expect(preg_match('/\Aleave|leave_(request|type|id)/', $column))->toBe(0, "attendance_days.{$column} names leave");
    }

    $fields = array_map(static fn (ReflectionParameter $parameter): string => $parameter->getName(), (new ReflectionClass(AttendanceDay::class))->getConstructor()?->getParameters() ?? []);

    expect($fields)->toBe([
        'employeeId', 'businessDate', 'status', 'shiftId', 'firstIn', 'lastOut', 'workedMinutes', 'breakMinutes', 'lateMinutes',
        'earlyLeaveMinutes', 'overtimeMinutes', 'approvedOvertimeMinutes', 'overtimeRateMultiplier', 'needsReview', 'isLocked', 'final',
    ]);
});

it('never changes an employee\'s status, perm_version or any employees column when leave is approved, rejected or cancelled (AC-58, AC-65)', function () {
    $w = World::make();
    $employees = fn (): array => LeaveSeed::snapshot('employees');
    $a = World::pending($w, ['from_date' => '2026-12-07', 'to_date' => '2026-12-07']);
    $b = World::pending($w, ['from_date' => '2026-12-08', 'to_date' => '2026-12-08']);
    $c = World::pending($w, ['from_date' => '2026-12-09', 'to_date' => '2026-12-09']);
    $before = $employees();

    World::approve($a, $w);
    World::reject($b, $w);
    World::cancel($c, $w);
    World::revoke($a, $w);

    expect($employees())->toBe($before)
        ->and(array_unique(array_column($employees(), 'status')))->not->toContain('on_leave');
});
