<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Hr\AttendanceDay;
use Flexipos\Hr\Attendance\Features\RebuildAttendanceDays\RebuildAttendanceDays;
use Flexipos\Hr\Attendance\Features\RebuildAttendanceDays\RebuildAttendanceDaysHandler;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Attendance\Rules\LeaveQuantity;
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
| T-044 plan step 17 - AC-57, AC-58, revised by design by T-045 (kind K4):
| leave and attendance no longer leave each other alone
|--------------------------------------------------------------------------
|
| AC-57 (T-044, then T-045 AC-17, AC-52): clock in, take a break and clock out
| on a date covered by approved whole-day leave. Each event is accepted as it
| would be without leave (never refused for leave), and the request and its
| ledger are as they were. What changed: the day is no longer "the one the
| punches imply, the same as a colleague's with no leave". It differs from the
| colleague's in the status (`on_leave`), the review flag and its reason
| (`worked_on_leave`) and the three leave columns, and in nothing else: worked,
| break, late, early and overtime minutes are the colleague's.
|
| AC-58 (T-044, then T-045 AC-11, AC-35, AC-38): a rebuild before approval gives
| four `absent` rows; after approval and a rebuild the two dates of the leave
| are `on_leave` rows with the link and 1.0000, and the two dates beside them
| are unchanged. The day status vocabulary now has `on_leave`; the day names the
| request (and no leave type); the attendance contract has nineteen fields; and
| approving, rejecting or cancelling still never changes an employee's status,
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

it('accepts clock in, a break and clock out on an approved leave date, differs from a colleague\'s day only in the leave facts, and leaves the request and ledger alone (AC-57, revised)', function () {
    $w = World::make();
    $colleague = LeaveSeed::actor('ai-colleague'.uniqid(), [AttendancePermissions::ATTENDANCE_CLOCK], $w['branch']);

    AttendanceSeed::grant($w['employee'], [AttendancePermissions::ATTENDANCE_CLOCK], $w['branch']);
    AttendanceSeed::assignment($colleague, $w['shift'], ['weekdays' => [1, 2, 3, 4, 5]]);

    $id = World::pending($w, ['from_date' => '2026-12-08', 'to_date' => '2026-12-08']);
    World::approve($id, $w);

    $leave = leaveAiLeaveRows();

    // The employee with approved leave on Tuesday 2026-12-08, and a colleague with none, work the same day: every event is accepted.
    expect(leaveAiWorkDay($w['employee'], $w['branch'], '2026-12-08'))->toBe(['clock_in', 'break_start', 'break_end', 'clock_out'])
        ->and(leaveAiWorkDay($colleague, $w['branch'], '2026-12-08'))->toBe(['clock_in', 'break_start', 'break_end', 'clock_out']);

    $withLeave = leaveAiFigures($w['employee'], '2026-12-08');
    $without = leaveAiFigures($colleague, '2026-12-08');
    $leaveColumns = array_flip(['status', 'needs_review', 'review_reason', 'leave_request_id', 'leave_paid_quantity', 'leave_unpaid_quantity']);

    expect($withLeave)->not->toBeNull()
        ->and($without)->not->toBeNull()
        ->and((int) $withLeave['worked_minutes'])->toBe(450)
        ->and((int) $without['worked_minutes'])->toBe(450)
        // The colleague's day is a day with no leave.
        ->and($without['status'])->not->toBe('on_leave')
        ->and($without['leave_request_id'])->toBeNull()
        // The leave day is on leave, flagged, and names the request with one paid day.
        ->and($withLeave['status'])->toBe('on_leave')
        ->and((int) $withLeave['needs_review'])->toBe(1)
        ->and($withLeave['review_reason'])->toBe('worked_on_leave')
        ->and($withLeave['leave_request_id'])->toBe($id)
        // Neither module refused, flagged away or corrected the other: the request and its ledger are as they were.
        ->and(leaveAiLeaveRows())->toBe($leave)
        ->and(World::row($id)['status'])->toBe('approved');

    // Everything else is the colleague's day, column for column.
    expect(array_diff_key((array) $withLeave, $leaveColumns))->toBe(array_diff_key((array) $without, $leaveColumns));

    expect(LeaveQuantity::ofUnits(LeaveQuantity::unitsOf($withLeave['leave_paid_quantity'])))->toBe('1.0000');
    expect(LeaveQuantity::ofUnits(LeaveQuantity::unitsOf($withLeave['leave_unpaid_quantity'])))->toBe('0.0000');
});

it('writes the absent rows a rebuild writes with no leave, and after approval and a rebuild the two leave dates are on_leave and their neighbours are unchanged (AC-58, revised)', function () {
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

    // Before approval: four absent rows, the Monday to the Thursday, none naming leave.
    $rebuild();
    $before = $rows();

    expect(array_column($before, 'business_date'))->toBe(['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10'])
        ->and(array_unique(array_column($before, 'status')))->toBe(['absent'])
        ->and(array_unique(array_column($before, 'leave_request_id')))->toBe([null]);

    // After approval and a rebuild: the two dates of the leave are on_leave with the link and 1.0000; the others are as they were.
    World::approve($id, $w);
    $rebuild();
    $after = $rows();

    expect(array_column($after, 'business_date'))->toBe(['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10'])
        ->and(array_column($after, 'status'))->toBe(['absent', 'on_leave', 'on_leave', 'absent'])
        ->and(array_column($after, 'leave_request_id'))->toBe([null, $id, $id, null])
        ->and(array_map(static fn (mixed $quantity): string => LeaveQuantity::ofUnits(LeaveQuantity::unitsOf($quantity)), array_column($after, 'leave_paid_quantity')))->toBe(['0.0000', '1.0000', '1.0000', '0.0000'])
        ->and($after[0])->toBe($before[0])
        ->and($after[3])->toBe($before[3])
        ->and(World::row($id)['status'])->toBe('approved');
});
it('now has the on_leave status, the three leave columns and nineteen contract fields, and still no leave type on the day (AC-58 inverted by T-045 AC-1, AC-5, AC-16, AC-38)', function () {
    expect(array_map(static fn (DayStatus $status): string => $status->value, DayStatus::cases()))->toBe(['present', 'late', 'half_day', 'absent', 'on_leave'])
        ->and(DayStatus::tryFrom('on_leave'))->toBe(DayStatus::OnLeave);

    $leaveColumns = ['leave_request_id', 'leave_paid_quantity', 'leave_unpaid_quantity'];
    $columns = AttendanceSeed::connection()->getSchemaBuilder()->getColumnListing('attendance_days');

    // The day names a leave request and carries two quantities; those three are the only columns that name leave at all.
    foreach ($leaveColumns as $column) {
        expect($columns)->toContain($column);
    }

    foreach (array_diff($columns, $leaveColumns) as $column) {
        // `early_leave_minutes` is leaving early; what is refused is a reference to a leave request or a leave type.
        expect(preg_match('/\Aleave|leave_(request|type|id)/', $column))->toBe(0, "attendance_days.{$column} names leave");
    }

    $fields = array_map(static fn (ReflectionParameter $parameter): string => $parameter->getName(), (new ReflectionClass(AttendanceDay::class))->getConstructor()?->getParameters() ?? []);

    // The sixteen of T-041 first, unchanged, then the three of T-045.
    expect($fields)->toBe([
        'employeeId', 'businessDate', 'status', 'shiftId', 'firstIn', 'lastOut', 'workedMinutes', 'breakMinutes', 'lateMinutes',
        'earlyLeaveMinutes', 'overtimeMinutes', 'approvedOvertimeMinutes', 'overtimeRateMultiplier', 'needsReview', 'isLocked', 'final',
        'leaveRequestId', 'leavePaidQuantity', 'leaveUnpaidQuantity',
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
