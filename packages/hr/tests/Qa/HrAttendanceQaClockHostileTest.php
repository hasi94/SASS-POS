<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Features\GetClockStatus\GetClockStatus;
use Flexipos\Hr\Attendance\Features\GetClockStatus\GetClockStatusHandler;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceClockWorld as World;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 QA - hostile clock events (AC-27 to AC-39, AC-44, AC-45)
|--------------------------------------------------------------------------
|
| Written by qa against the spec, not the code: replay identity across
| employees and tenants, device-time limits to the millisecond, the stale
| boundary, the 50-punch limit, the status of the employee, a terminal at
| another branch, a branch whose time zone is unusable, and field types no
| client should be able to turn into a crash.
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

function qa41Id(): string
{
    return strtoupper((string) Str::ulid());
}

/**
 * @return array{branch: string, other: string, worker: string, manager: string, terminal: string, worker2: string}
 */
function qa41World(string $now = World::NOW): array
{
    $w = World::make($now);
    $w['worker2'] = AttendanceSeed::employee('worker-two');
    AttendanceSeed::grant($w['worker2'], [AttendancePermissions::ATTENDANCE_CLOCK], $w['branch']);

    return $w;
}

// ---------------------------------------------------------------------------
// Replay identity
// ---------------------------------------------------------------------------

it('refuses one id sent for a different type, source, branch or employee as a replay conflict and leaves the row alone (AC-38)', function () {
    $w = qa41World();
    AttendanceSeed::grant($w['worker'], [AttendancePermissions::ATTENDANCE_CLOCK], $w['other']);
    $id = qa41Id();
    World::self($w, 'clock_in', ['id' => $id]);
    $stored = World::punches();

    $cases = [
        'type' => fn () => World::self($w, 'break_start', ['id' => $id]),
        'source' => fn () => World::send(World::web($w['worker'], $w['branch'], 'clock_in', ['id' => $id, 'source' => 'mobile']), $w['worker']),
        'branch' => fn () => World::send(World::web($w['worker'], $w['other'], 'clock_in', ['id' => $id]), $w['worker']),
        'employee' => fn () => World::send(World::web($w['worker2'], $w['branch'], 'clock_in', ['id' => $id]), $w['worker2']),
        'device time on a server-timed row' => fn () => World::send(['id' => $id, 'employee_id' => $w['worker'], 'type' => 'clock_in', 'source' => 'pos_terminal', 'occurred_at' => '2026-03-02T03:30:00.000Z'], $w['worker'], $w['terminal']),
    ];

    foreach ($cases as $label => $send) {
        HrRefusals::expect(HrRefusal::ReplayConflict, $send)->getMessage();
        expect(World::punches())->toBe($stored, $label);
    }

    // Positive control: the identical payload is a replay.
    expect(World::self($w, 'clock_in', ['id' => $id])->replayed)->toBeTrue();
});

it('answers another employee\'s punch id with a conflict and never with that employee\'s result (AC-37, AC-38)', function () {
    $w = qa41World();
    $id = qa41Id();
    $first = World::self($w, 'clock_in', ['id' => $id]);

    $refused = HrRefusals::expect(HrRefusal::ReplayConflict, fn () => World::send(World::web($w['worker2'], $w['branch'], 'clock_in', ['id' => $id]), $w['worker2']));

    expect($refused->getMessage())->not->toContain($first->recordId)
        ->and(World::punches($w['worker2']))->toBe([])
        ->and(World::day($w['worker2'], '2026-03-02'))->toBeNull();
});

it('does not answer a replay to a caller without the key, and does not tell them the id exists (AC-37)', function () {
    $w = qa41World();
    $id = qa41Id();
    World::self($w, 'clock_in', ['id' => $id]);
    $nobody = AttendanceSeed::nobody();

    $unknown = HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::send(World::web($w['worker'], $w['branch'], 'clock_in', ['id' => qa41Id()]), $nobody));
    $known = HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::send(World::web($w['worker'], $w['branch'], 'clock_in', ['id' => $id]), $nobody));

    expect($known->getMessage())->toBe($unknown->getMessage());
});

it('replays a device-timed pos_terminal event to the millisecond and refuses a different instant (AC-37)', function () {
    $w = qa41World();
    AttendanceSeed::grant($w['worker'], [AttendancePermissions::ATTENDANCE_CLOCK], $w['branch']);
    $id = qa41Id();
    $body = ['id' => $id, 'employee_id' => $w['worker'], 'type' => 'clock_in', 'source' => 'pos_terminal', 'occurred_at' => '2026-03-02T03:00:00.123Z'];

    $first = World::send($body, $w['worker'], $w['terminal']);
    $again = World::send($body, $w['worker'], $w['terminal']);

    expect($first->timeSource)->toBe('device')
        ->and($again->replayed)->toBeTrue()
        ->and($again->punchedAt)->toBe('2026-03-02T03:00:00.123Z')
        ->and(World::punches())->toHaveCount(1);

    HrRefusals::expect(HrRefusal::ReplayConflict, fn () => World::send(['occurred_at' => '2026-03-02T03:00:00.124Z'] + $body, $w['worker'], $w['terminal']));
    HrRefusals::expect(HrRefusal::ReplayConflict, fn () => World::send(array_diff_key($body, ['occurred_at' => 1]), $w['worker'], $w['terminal']));

    expect(World::punches())->toHaveCount(1);
});

it('treats the same event id in another tenant as a new event and leaves both tenants\' rows alone (AC-2)', function () {
    $a = qa41World();
    $id = qa41Id();
    World::self($a, 'clock_in', ['id' => $id]);
    AttendanceSeed::connection()->table('branches')->where('id', $a['branch'])->update(['timezone' => 'Asia/Colombo']);
    $punchesA = World::punches();

    AccessTenantFixture::switchTo('tenant-b');
    $b = qa41World();
    // Tenant B's branch lies on the other side of the date line from A's for the same instant.
    AttendanceSeed::connection()->table('branches')->where('id', $b['branch'])->update(['timezone' => 'Pacific/Honolulu']);

    $result = World::self($b, 'clock_in', ['id' => $id]);

    expect($result->replayed)->toBeFalse()
        ->and($result->recordId)->toBe($id)
        // 03:30Z is 09:00 on the 2nd in Colombo and 17:30 on the 1st in Honolulu: B used B's own branch.
        ->and($result->businessDate)->toBe('2026-03-01')
        ->and(World::punches())->toHaveCount(1);

    AccessTenantFixture::switchTo('tenant-a');

    expect(World::punches())->toBe($punchesA)
        ->and(World::punches()[0]['business_date'])->toBe('2026-03-02');
});

// ---------------------------------------------------------------------------
// Device time and the order of events
// ---------------------------------------------------------------------------

it('accepts a device time exactly at each limit and refuses the next millisecond, and the limit follows a branch setting (AC-33, AC-75)', function () {
    $w = qa41World();
    $send = static fn (string $at, ?string $type = null) => World::send(['employee_id' => $w['worker'], 'type' => $type ?? 'clock_in', 'source' => 'pos_terminal', 'occurred_at' => $at], $w['worker'], $w['terminal']);

    // Skew 300 seconds ahead of 03:30:00.000.
    HrRefusals::expect(HrRefusal::TimeInFuture, fn () => $send('2026-03-02T03:35:00.001Z'));
    expect(World::punches())->toBe([]);
    expect($send('2026-03-02T03:35:00.000Z')->timeSource)->toBe('device');

    // Offline age 168 hours behind the clock, for a different employee so the sequence is empty.
    $other = fn (string $at) => World::send(['employee_id' => $w['worker2'], 'type' => 'clock_in', 'source' => 'pos_terminal', 'occurred_at' => $at], $w['worker2'], $w['terminal']);
    AttendanceSeed::grant($w['worker2'], [AttendancePermissions::ATTENDANCE_CLOCK], $w['branch']);

    HrRefusals::expect(HrRefusal::EventTooOld, fn () => $other('2026-02-23T03:29:59.999Z'));
    expect($other('2026-02-23T03:30:00.000Z')->timeSource)->toBe('device');

    // A branch setting moves the limit: skew 0 refuses one millisecond ahead for a third employee.
    $third = AttendanceSeed::employee('third');
    AttendanceSeed::grant($third, [AttendancePermissions::ATTENDANCE_CLOCK], $w['branch']);
    AttendanceSeed::setting('branch', $w['branch'], 'hr.attendance.future_skew_seconds', 0);
    $at = static fn (string $iso) => World::send(['employee_id' => $third, 'type' => 'clock_in', 'source' => 'pos_terminal', 'occurred_at' => $iso], $third, $w['terminal']);

    HrRefusals::expect(HrRefusal::TimeInFuture, fn () => $at('2026-03-02T03:30:00.001Z'));
    expect($at('2026-03-02T03:30:00.000Z')->timeSource)->toBe('device');
});

it('accepts an offline batch in any arrival order only when every step leaves a valid alternation (AC-35)', function () {
    $w = qa41World();
    $dev = static fn (string $type, string $at) => World::send(['employee_id' => $w['worker'], 'type' => $type, 'source' => 'pos_terminal', 'occurred_at' => $at], $w['worker'], $w['terminal']);

    // Out first: nothing to leave.
    HrRefusals::expect(HrRefusal::NotClockedIn, fn () => $dev('clock_out', '2026-03-01T18:00:00.000Z'));
    expect(World::punches())->toBe([]);

    $dev('clock_in', '2026-03-01T10:00:00.000Z');
    $dev('clock_out', '2026-03-01T18:00:00.000Z');

    // A break_end with no break_start inside the closed session cannot be placed.
    HrRefusals::expect(HrRefusal::SequenceInvalid, fn () => $dev('break_end', '2026-03-01T13:30:00.000Z'));
    $dev('break_start', '2026-03-01T13:00:00.000Z');
    // A second break_start inside the same break is refused, a break_end is accepted.
    HrRefusals::expect(HrRefusal::SequenceInvalid, fn () => $dev('break_start', '2026-03-01T13:10:00.000Z'));
    $dev('break_end', '2026-03-01T13:30:00.000Z');

    // A clock_in before an existing session is refused, one after it is accepted.
    HrRefusals::expect(HrRefusal::SequenceInvalid, fn () => $dev('clock_in', '2026-03-01T08:00:00.000Z'));
    $dev('clock_in', '2026-03-01T20:00:00.000Z');

    $types = array_column(World::punches($w['worker']), 'type');

    expect($types)->toBe(['clock_in', 'break_start', 'break_end', 'clock_out', 'clock_in']);
});

it('breaks a tie at one instant in the order clock_in, break_start, break_end, clock_out (AC-35)', function () {
    $w = qa41World();
    $at = '2026-03-02T03:00:00.000Z';
    $dev = static fn (string $type) => World::send(['employee_id' => $w['worker'], 'type' => $type, 'source' => 'pos_terminal', 'occurred_at' => $at], $w['worker'], $w['terminal']);

    $dev('clock_in');
    $dev('break_start');
    $dev('break_end');
    $dev('clock_out');

    // The same four, tried in the reverse order on a second employee, are refused until each predecessor exists.
    $other = AttendanceSeed::employee('tied');
    AttendanceSeed::grant($other, [AttendancePermissions::ATTENDANCE_CLOCK], $w['branch']);
    $rev = static fn (string $type) => World::send(['employee_id' => $other, 'type' => $type, 'source' => 'pos_terminal', 'occurred_at' => $at], $other, $w['terminal']);

    HrRefusals::expect(HrRefusal::NotClockedIn, fn () => $rev('clock_out'));
    $rev('clock_in');
    HrRefusals::expect(HrRefusal::NotOnBreak, fn () => $rev('break_end'));
    $rev('break_start');
    $rev('break_end');
    $rev('clock_out');

    expect(array_column(World::punches($w['worker']), 'type'))->toBe(['clock_in', 'break_start', 'break_end', 'clock_out'])
        ->and(array_column(World::punches($other), 'type'))->toBe(['clock_in', 'break_start', 'break_end', 'clock_out']);
});

// ---------------------------------------------------------------------------
// State machine and the stale boundary
// ---------------------------------------------------------------------------

it('walks every refusal of the state machine and recovers with the single correcting punch (AC-31, AC-45)', function () {
    $w = qa41World();
    $self = static fn (string $type) => World::self($w, $type);

    HrRefusals::expect(HrRefusal::NotClockedIn, fn () => $self('clock_out'));
    HrRefusals::expect(HrRefusal::NotClockedIn, fn () => $self('break_start'));
    HrRefusals::expect(HrRefusal::NotClockedIn, fn () => $self('break_end'));
    expect(World::punches())->toBe([]);

    $self('clock_in');
    World::at('2026-03-02T03:30:01Z');
    HrRefusals::expect(HrRefusal::AlreadyClockedIn, fn () => $self('clock_in'));
    HrRefusals::expect(HrRefusal::NotOnBreak, fn () => $self('break_end'));

    World::at('2026-03-02T05:00:00Z');
    $self('break_start');
    World::at('2026-03-02T05:00:01Z');
    HrRefusals::expect(HrRefusal::AlreadyOnBreak, fn () => $self('break_start'));
    HrRefusals::expect(HrRefusal::AlreadyClockedIn, fn () => $self('clock_in'));

    // Clock out during the break: accepted, no synthetic break_end, and a later break_end is refused.
    World::at('2026-03-02T05:30:00Z');
    $self('clock_out');
    World::at('2026-03-02T05:30:01Z');
    HrRefusals::expect(HrRefusal::NotClockedIn, fn () => $self('break_end'));

    expect(array_column(World::punches(), 'type'))->toBe(['clock_in', 'break_start', 'clock_out'])
        ->and(World::day($w['worker'], '2026-03-02')['break_minutes'])->toBe(30)
        ->and(World::day($w['worker'], '2026-03-02')['worked_minutes'])->toBe(90);
});

it('treats a session as stale only strictly beyond max_session_hours and closes it at its own clock-in on the next clock-in (AC-36)', function () {
    $w = qa41World('2026-03-02 03:30:00.000');
    $in = AttendanceSeed::punch($w['worker'], $w['branch'], 'clock_in', '2026-03-01T11:30:00Z', '2026-03-01');

    // Exactly 16 hours: not stale. A clock-out is accepted; a clock-in is already_clocked_in.
    HrRefusals::expect(HrRefusal::AlreadyClockedIn, fn () => World::self($w, 'clock_in'));

    // One millisecond over: stale. clock_out, break_start and break_end are refused; clock_in is accepted.
    World::at('2026-03-02T03:30:00.001Z');
    HrRefusals::expect(HrRefusal::SessionStale, fn () => World::self($w, 'clock_out'));
    HrRefusals::expect(HrRefusal::SessionStale, fn () => World::self($w, 'break_start'));
    HrRefusals::expect(HrRefusal::NotOnBreak, fn () => World::self($w, 'break_end'));

    expect(World::punches())->toHaveCount(1);

    $result = World::self($w, 'clock_in');
    $rows = World::punches($w['worker']);

    expect($rows)->toHaveCount(3)
        ->and($result->businessDate)->toBe('2026-03-02');

    $close = array_values(array_filter($rows, static fn (array $r): bool => $r['type'] === 'clock_out'))[0];

    expect($close['source'])->toBe('system')
        ->and($close['punched_at'])->toBe('2026-03-01 11:30:00.000')
        ->and($close['note'])->toBe('missed_clock_out')
        ->and($close['entered_by'])->toBeNull()
        ->and($close['is_manual'])->toBeIn([0, false])
        ->and($close['business_date'])->toBe('2026-03-01')
        ->and(World::day($w['worker'], '2026-03-01')['needs_review'])->toBeIn([1, true])
        ->and(World::day($w['worker'], '2026-03-01')['worked_minutes'])->toBe(0)
        ->and($in)->not->toBe('');
});

it('accepts a clock-out at exactly 16 hours and keeps the day free of review (AC-36)', function () {
    $w = qa41World('2026-03-02 03:30:00.000');
    AttendanceSeed::punch($w['worker'], $w['branch'], 'clock_in', '2026-03-01T11:30:00Z', '2026-03-01');

    $result = World::self($w, 'clock_out');

    expect($result->stateAfter)->toBe('out')
        ->and($result->businessDate)->toBe('2026-03-01')
        ->and(World::day($w['worker'], '2026-03-01')['needs_review'])->toBeIn([0, false])
        ->and(World::day($w['worker'], '2026-03-01')['worked_minutes'])->toBe(960);
});

// ---------------------------------------------------------------------------
// The 50-punch limit
// ---------------------------------------------------------------------------

it('accepts the 49th and 50th punch of a date and refuses the 51st, exempting nothing a caller can send (AC-38)', function () {
    $w = qa41World();
    AttendanceSeed::punchRun($w['worker'], $w['branch'], '2026-03-02', '2026-03-02T00:00:00Z', 48);

    // 48 punches: clock_in then 47 alternating; the last index is 47 (odd): a break_start, so on a break.
    World::self($w, 'break_end');
    expect(count(World::punches($w['worker'])))->toBe(49);

    World::at('2026-03-02T03:40:00Z');
    World::self($w, 'break_start');
    expect(count(World::punches($w['worker'])))->toBe(50);

    World::at('2026-03-02T03:45:00Z');
    HrRefusals::expect(HrRefusal::PunchLimit, fn () => World::self($w, 'break_end'));
    HrRefusals::expect(HrRefusal::PunchLimit, fn () => World::self($w, 'clock_out'));

    expect(count(World::punches($w['worker'])))->toBe(50);
});

// ---------------------------------------------------------------------------
// Employee standing and branches
// ---------------------------------------------------------------------------

it('refuses an employee who is not acting, a soft-deleted one as not found, and accepts probation (AC-29)', function () {
    $w = qa41World();
    $db = AttendanceSeed::connection();
    $sendAsManager = static fn (string $employee) => World::send(World::web($employee, $w['branch'], 'clock_in'), $w['manager']);

    foreach (['suspended', 'resigned', 'terminated', 'on_leave'] as $status) {
        $employee = AttendanceSeed::employee('st-'.$status, ['status' => $status]);
        HrRefusals::expect(HrRefusal::EmployeeNotActive, fn () => $sendAsManager($employee), $status);
        expect(World::punches($employee))->toBe([]);
    }

    $ghost = AttendanceSeed::employee('ghost', ['deleted_at' => AttendanceSeed::NOW]);
    HrRefusals::expect(HrRefusal::NotFound, fn () => $sendAsManager($ghost));

    $probation = AttendanceSeed::employee('probation', ['status' => 'probation']);
    expect($sendAsManager($probation)->stateAfter)->toBe('in');

    // A cashier with no profile clocks; positive control for the status change.
    $db->table('employees')->where('id', $w['worker'])->update(['status' => 'suspended']);
    HrRefusals::expect(HrRefusal::EmployeeNotActive, fn () => $sendAsManager($w['worker']));
    $db->table('employees')->where('id', $w['worker'])->update(['status' => 'active']);
    expect($sendAsManager($w['worker'])->stateAfter)->toBe('in');
});

it('records a till at the terminal\'s own branch and refuses a different stated branch (AC-30)', function () {
    $w = qa41World();
    AttendanceSeed::grant($w['worker'], [AttendancePermissions::ATTENDANCE_CLOCK], $w['other']);
    $atOther = AttendanceSeed::terminal($w['other']);

    $mismatch = fn () => World::send(['employee_id' => $w['worker'], 'type' => 'clock_in', 'source' => 'pos_terminal', 'branch_id' => $w['branch']], $w['worker'], $atOther);
    HrRefusals::expect(HrRefusal::BranchMismatch, $mismatch);
    expect(World::punches())->toBe([]);

    $ok = World::send(['employee_id' => $w['worker'], 'type' => 'clock_in', 'source' => 'pos_terminal'], $w['worker'], $atOther);

    expect(World::punches()[0]['branch_id'])->toBe($w['other'])
        ->and(World::punches()[0]['terminal_id'])->toBe($atOther)
        ->and($ok->stateAfter)->toBe('in');
});

it('refuses a terminal that is paused or revoked and an unknown one, asking the permission at no branch when none is stated (AC-30, D-44)', function () {
    $w = qa41World();

    foreach (['paused', 'revoked'] as $status) {
        $terminal = AttendanceSeed::terminal($w['branch'], $status);
        $with = fn () => World::send(['employee_id' => $w['worker'], 'type' => 'clock_in', 'source' => 'pos_terminal', 'branch_id' => $w['branch']], $w['worker'], $terminal);
        $without = fn () => World::send(['employee_id' => $w['worker'], 'type' => 'clock_in', 'source' => 'pos_terminal'], $w['worker'], $terminal);

        HrRefusals::expect(HrRefusal::TerminalNotActive, $with, $status);
        HrRefusals::expect(HrRefusal::NotPermitted, $without, $status);
    }

    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::send(['employee_id' => $w['worker'], 'type' => 'clock_in', 'source' => 'pos_terminal'], $w['worker'], qa41Id()));
    expect(World::punches())->toBe([]);
});

it('asks a branch-scoped key at the stated branch and refuses a missing, malformed or foreign one (AC-11)', function () {
    $w = qa41World();
    $fields = fn (mixed $branch) => ['employee_id' => $w['worker'], 'type' => 'clock_in', 'source' => 'web', 'branch_id' => $branch];

    foreach ([$w['other'], null, '', 'not-a-ulid', [$w['branch']], 12345, true, ' '.$w['branch'], substr($w['branch'], 0, 25)] as $bad) {
        HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::send($fields($bad), $w['worker']), json_encode($bad) ?: 'x');
    }

    expect(World::punches())->toBe([]);

    // Lower case is the same ULID: accepted at the branch held.
    expect(World::send($fields(strtolower($w['branch'])), $w['worker'])->stateAfter)->toBe('in');
});

it('requires the clock key for oneself and clock_others for another, never the other way round (AC-29)', function () {
    $w = qa41World();

    // A manager holding only clock_others cannot clock themselves; a worker holding only clock cannot clock another.
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::send(World::web($w['manager'], $w['branch'], 'clock_in'), $w['manager']));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::send(World::web($w['worker2'], $w['branch'], 'clock_in'), $w['worker']));

    $result = World::send(World::web($w['worker'], $w['branch'], 'clock_in'), $w['manager']);

    expect(World::punches()[0]['entered_by'])->toBe($w['manager'])
        ->and($result->stateAfter)->toBe('in');

    // A caller who is no employee in this shop is refused by every path.
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::send(World::web($w['worker2'], $w['branch'], 'clock_in'), qa41Id()));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::send(World::web($w['worker2'], $w['branch'], 'clock_in'), null));
});

// ---------------------------------------------------------------------------
// Shapes no client may turn into a crash
// ---------------------------------------------------------------------------

it('refuses malformed shapes as validation and never as an error, with nothing written (AC-15, AC-28, AC-33)', function () {
    $w = qa41World();
    $base = World::web($w['worker'], $w['branch'], 'clock_in');

    $bad = [
        'note' => $base + ['note' => 'hello'],
        'terminal_id' => $base + ['terminal_id' => $w['terminal']],
        'source manual' => ['source' => 'manual'] + $base,
        'source system' => ['source' => 'system'] + $base,
        'source biometric' => ['source' => 'biometric'] + $base,
        'source array' => ['source' => ['web']] + $base,
        'type unknown' => ['type' => 'lunch'] + $base,
        'type int' => ['type' => 3] + $base,
        'employee int' => ['employee_id' => 7] + $base,
        'employee array' => ['employee_id' => [$w['worker']]] + $base,
        'employee short' => ['employee_id' => 'abc'] + $base,
        'id malformed' => $base + ['id' => 'not-a-ulid'],
        'id int' => $base + ['id' => 1],
        'occurred_at on web' => $base + ['occurred_at' => '2026-03-02T03:00:00Z'],
        'unknown field' => $base + ['colour' => 'red'],
        'missing type' => array_diff_key($base, ['type' => 1]),
        'missing source' => array_diff_key($base, ['source' => 1]),
        'missing employee' => array_diff_key($base, ['employee_id' => 1]),
    ];

    foreach ($bad as $label => $fields) {
        // The permission asks "self or other" from the employee_id; a malformed one is "other", so grant that key too.
        HrRefusals::expect(HrRefusal::Validation, fn () => World::send($fields, $w['manager']), $label);
    }

    $deviceBad = [
        'offset' => '2026-03-02T09:00:00+05:30',
        'no zone' => '2026-03-02T03:00:00',
        'four decimals' => '2026-03-02T03:00:00.1234Z',
        'date only' => '2026-03-02',
        'int' => 1772420400,
        'empty' => '',
        'impossible' => '2026-02-30T03:00:00Z',
    ];

    foreach ($deviceBad as $label => $value) {
        HrRefusals::expect(HrRefusal::Validation, fn () => World::send(['employee_id' => $w['worker'], 'type' => 'clock_in', 'source' => 'pos_terminal', 'occurred_at' => $value], $w['worker'], $w['terminal']), 'occurred_at '.$label);
    }

    // A web or mobile event naming a terminal, and a pos_terminal event with no terminal, are refused too.
    HrRefusals::expect(HrRefusal::Validation, fn () => World::send($base, $w['worker'], $w['terminal']));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::send(['employee_id' => $w['worker'], 'type' => 'clock_in', 'source' => 'pos_terminal'], $w['worker'], null));

    expect(World::punches())->toBe([]);
});

// ---------------------------------------------------------------------------
// Fail closed: the branch time zone
// ---------------------------------------------------------------------------

it('fails closed for a branch whose time zone is unknown, empty or unparseable, and writes nothing (AC-34, D-60)', function () {
    $w = qa41World();

    foreach (['Mars/Phobos', '', 'asia/colombo ', 'UTC+5', '+05:30', 'Z'] as $zone) {
        AttendanceSeed::connection()->table('branches')->where('id', $w['branch'])->update(['timezone' => $zone]);

        expect(fn () => World::self($w, 'clock_in'))->toThrow(LogicException::class);
        expect(World::punches())->toBe([])
            ->and(AttendanceSeed::count('attendance_days'))->toBe(0);
    }

    // Positive control: a valid zone makes the same request succeed.
    AttendanceSeed::connection()->table('branches')->where('id', $w['branch'])->update(['timezone' => 'Asia/Colombo']);
    expect(World::self($w, 'clock_in')->businessDate)->toBe('2026-03-02');
});

// ---------------------------------------------------------------------------
// Business date near daylight-saving changes
// ---------------------------------------------------------------------------

it('takes the branch calendar date at the spring and autumn changes, whichever side of the change the instant falls (AC-34, AC-60)', function () {
    $w = qa41World();
    $db = AttendanceSeed::connection();

    $date = function (string $zone, string $instant) use ($w, $db): string {
        $db->table('branches')->where('id', $w['branch'])->update(['timezone' => $zone]);
        $employee = AttendanceSeed::employee('dst-'.uniqid());
        AttendanceSeed::grant($employee, [AttendancePermissions::ATTENDANCE_CLOCK], $w['branch']);
        $day = World::send(['employee_id' => $employee, 'type' => 'clock_in', 'source' => 'pos_terminal', 'occurred_at' => $instant, 'branch_id' => $w['branch']], $employee, $w['terminal']);

        return $day->businessDate;
    };

    AttendanceSeed::fixClock('2026-03-30 12:00:00.000');
    // Europe/London: clocks go forward at 01:00Z on 2026-03-29.
    expect($date('Europe/London', '2026-03-28T23:59:59.000Z'))->toBe('2026-03-28')
        ->and($date('Europe/London', '2026-03-29T00:30:00.000Z'))->toBe('2026-03-29')
        ->and($date('Europe/London', '2026-03-29T23:00:00.000Z'))->toBe('2026-03-30');

    AttendanceSeed::fixClock('2026-10-26 12:00:00.000');
    // Clocks go back at 01:00Z on 2026-10-25: 23:30Z on the 24th is already the 25th, 23:30Z on the 25th is still the 25th.
    expect($date('Europe/London', '2026-10-24T22:59:59.000Z'))->toBe('2026-10-24')
        ->and($date('Europe/London', '2026-10-24T23:00:00.000Z'))->toBe('2026-10-25')
        ->and($date('Europe/London', '2026-10-25T23:30:00.000Z'))->toBe('2026-10-25')
        ->and($date('Europe/London', '2026-10-26T00:00:00.000Z'))->toBe('2026-10-26');
});

// ---------------------------------------------------------------------------
// Reading a clock state
// ---------------------------------------------------------------------------

it('lets an employee read their own clock state at their branch and nobody else\'s without the view key (AC-41)', function () {
    $w = qa41World();
    World::self($w, 'clock_in');
    $status = fn (string $employee, mixed $branch, ?string $actor) => app(GetClockStatusHandler::class)
        ->handle(new GetClockStatus($employee, $branch, $actor));

    $own = $status($w['worker'], $w['branch'], $w['worker']);

    expect($own->state)->toBe('in')
        ->and($own->branchId)->toBe($w['branch']);

    // Own state with no branch, a foreign branch or a malformed one: asked at no or another branch.
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => $status($w['worker'], null, $w['worker']));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => $status($w['worker'], $w['other'], $w['worker']));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => $status($w['worker'], ['x'], $w['worker']));

    // Another employee's state: the clock key is not enough, with or without a branch.
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => $status($w['worker'], $w['branch'], $w['worker2']));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => $status($w['worker'], null, $w['manager']));

    $viewer = AttendanceSeed::actor('qa41-viewer', [AttendancePermissions::ATTENDANCE_VIEW]);

    expect($status($w['worker'], null, $viewer)->state)->toBe('in');
    HrRefusals::expect(HrRefusal::NotFound, fn () => $status(qa41Id(), null, $viewer));
});

it('refuses a break or a clock-out at another branch than the open session\'s and accepts a new session there once it is closed (AC-32)', function () {
    $w = qa41World();
    AttendanceSeed::grant($w['worker'], [AttendancePermissions::ATTENDANCE_CLOCK], $w['other']);

    World::self($w, 'clock_in');
    World::at('2026-03-02T04:00:00Z');

    foreach (['break_start', 'clock_out'] as $type) {
        HrRefusals::expect(HrRefusal::BranchMismatch, fn () => World::send(World::web($w['worker'], $w['other'], $type), $w['worker']), $type);
    }

    // A break_end with no break is not_on_break at the same branch; the branch is judged after the state, by the spec's order.
    HrRefusals::expect(HrRefusal::NotOnBreak, fn () => World::self($w, 'break_end'));
    expect(count(World::punches()))->toBe(1);

    World::self($w, 'clock_out');
    World::at('2026-03-02T04:30:00Z');

    expect(World::send(World::web($w['worker'], $w['other'], 'clock_in'), $w['worker'])->stateAfter)->toBe('in')
        ->and(World::punches()[1]['branch_id'])->toBe($w['branch'])
        ->and(World::punches()[2]['branch_id'])->toBe($w['other']);
});

it('answers a retry from the stored row even after the employee was suspended, the branch deactivated and the terminal paused (AC-37)', function () {
    $w = qa41World();
    $id = qa41Id();
    $body = ['id' => $id, 'employee_id' => $w['worker'], 'type' => 'clock_in', 'source' => 'pos_terminal', 'branch_id' => $w['branch']];
    $first = World::send($body, $w['worker'], $w['terminal']);

    AttendanceSeed::connection()->table('employees')->where('id', $w['worker'])->update(['status' => 'suspended']);
    AttendanceSeed::connection()->table('branches')->where('id', $w['branch'])->update(['is_active' => false]);
    AttendanceSeed::connection()->table('terminals')->where('id', $w['terminal'])->update(['status' => 'paused']);
    AttendanceSeed::connection()->table('terminal_credentials')->where('terminal_id', $w['terminal'])->update(['status' => 'revoked']);

    // The permission is asked at the stated branch; the employee, the branch and the terminal are not asked at all for a replay.
    $again = World::send($body, $w['manager'], $w['terminal']);

    expect($again->replayed)->toBeTrue()
        ->and($again->recordId)->toBe($first->recordId)
        ->and(World::punches())->toHaveCount(1);

    // A new event under another id meets the closed doors.
    HrRefusals::expect(HrRefusal::EmployeeNotActive, fn () => World::send(['id' => qa41Id()] + $body, $w['manager'], $w['terminal']));
});

it('stamps a device-timed punch with the device time and the receipt with the server clock, and reports a session as stale only past the limit (AC-33, AC-41)', function () {
    $w = qa41World();
    $status = fn (string $actor) => app(GetClockStatusHandler::class)->handle(new GetClockStatus($w['worker'], $w['branch'], $actor));

    World::send(['employee_id' => $w['worker'], 'type' => 'clock_in', 'source' => 'pos_terminal', 'occurred_at' => '2026-03-01T11:30:00.250Z'], $w['worker'], $w['terminal']);

    $row = World::punches()[0];

    expect($row['punched_at'])->toBe('2026-03-01 11:30:00.250')
        ->and($row['created_at'])->toBe('2026-03-02 03:30:00.000')
        ->and($row['time_source'])->toBe('device')
        ->and($row['terminal_id'])->toBe($w['terminal'])
        ->and($row['entered_by'])->toBe($w['worker']);

    // 15 hours 59 minutes 59.75 seconds in at the clock: not stale. Move the clock to exactly 16 hours and one millisecond over.
    expect($status($w['worker'])->stale)->toBeFalse();

    World::at('2026-03-02T03:30:00.250Z');
    expect($status($w['worker'])->stale)->toBeFalse();

    World::at('2026-03-02T03:30:00.251Z');
    $stale = $status($w['worker']);

    expect($stale->stale)->toBeTrue()
        ->and($stale->state)->toBe('in')
        ->and($stale->since)->toBe('2026-03-01T11:30:00.250Z')
        ->and($stale->businessDate)->toBe('2026-03-01')
        ->and($stale->branchId)->toBe($w['branch']);

    // On a break it is the same session: the state says so and the age is the same.
    World::at('2026-03-01T13:00:00Z');
    AttendanceSeed::fixClock('2026-03-01 13:00:00.000');
    World::send(World::web($w['worker'], $w['branch'], 'break_start'), $w['worker']);

    expect($status($w['worker'])->state)->toBe('on_break');
});
