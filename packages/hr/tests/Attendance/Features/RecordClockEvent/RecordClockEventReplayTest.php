<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features\RecordClockEvent;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Attendance\Rows\PunchRows;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceClockWorld as World;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Support\HrSeed;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 14 - RecordClockEvent, idempotent replay and duplicates
| (AC-37, AC-38, AC-39, D-9, D-39, D-40, D-54)
|--------------------------------------------------------------------------
|
| An event carrying an id is safe to send again. The second send answers with
| the original result and writes nothing, before any state rule: it still
| succeeds after the day was locked, the punch voided, the employee suspended or
| later punches added, and it never resurrects a voided punch. It is not
| answered to a caller without the key. A different payload under the same id is
| a conflict; a different id at the same employee, type and instant is a
| duplicate.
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

function attNewId(): string
{
    return strtoupper((string) Str::ulid());
}

it('leaves one row after two sends and after ten, and answers each replay with the original result (AC-37)', function () {
    $w = World::make();
    $id = attNewId();

    $first = World::self($w, 'clock_in', ['id' => $id]);

    foreach (range(1, 9) as $second) {
        World::at('2026-03-02T03:30:'.str_pad((string) $second, 2, '0', STR_PAD_LEFT).'Z');

        $again = World::self($w, 'clock_in', ['id' => strtolower($id)]);

        expect($again->replayed)->toBeTrue()
            ->and([$again->recordId, $again->type, $again->stateAfter, $again->businessDate, $again->punchedAt, $again->timeSource])
            ->toBe([$first->recordId, $first->type, $first->stateAfter, $first->businessDate, $first->punchedAt, $first->timeSource]);
    }

    expect($first->recordId)->toBe($id)
        ->and($first->replayed)->toBeFalse()
        ->and(World::punches())->toHaveCount(1)
        // Nothing was rewritten: not the receipt time, not the day.
        ->and(World::punches()[0]['created_at'])->toBe('2026-03-02 03:30:00.000')
        ->and(World::day($w['worker'], '2026-03-02')['recalculated_at'])->toBe('2026-03-02 03:30:00.000');
});

it('does not count the actor or the server time as part of the payload (AC-37)', function () {
    $w = World::make();
    $id = attNewId();

    $first = World::self($w, 'clock_in', ['id' => $id]);

    World::at('2026-03-02T09:00:00Z');

    // The manager, clocking for the worker with the same payload, is answered with the original.
    $again = World::send(World::web($w['worker'], $w['branch'], 'clock_in', ['id' => $id]), $w['manager']);

    expect($again->replayed)->toBeTrue()
        ->and($again->punchedAt)->toBe($first->punchedAt)
        ->and(World::punches())->toHaveCount(1)
        ->and(World::punches()[0]['entered_by'])->toBe($w['worker']);
});

it('answers a replay after the day was locked, the punch voided, the status changed and later punches added (AC-37, AC-39)', function () {
    $w = World::make();
    $id = attNewId();
    $first = World::self($w, 'clock_in', ['id' => $id]);

    World::at('2026-03-02T11:30:00Z');
    World::self($w, 'clock_out');

    // The day is locked by payroll; the punch is voided by a correction; the employee is suspended.
    AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $w['worker'])->update(['is_locked' => true, 'locked_ref' => 'PAY-1', 'locked_at' => AttendanceSeed::NOW]);
    AttendanceSeed::void($id, AttendanceSeed::correction($w['worker'], $w['branch'], $w['manager'], '2026-03-02'), $w['manager']);
    AttendanceSeed::connection()->table('employees')->where('id', $w['worker'])->update(['status' => 'suspended']);

    $before = World::punches();
    $day = World::day($w['worker'], '2026-03-02');

    // A suspended employee holds no permission of their own, so the retry comes from the manager's till.
    $send = static fn (array $extra, string $type = 'clock_in') => World::send(World::web($w['worker'], $w['branch'], $type, $extra), $w['manager']);

    $again = $send(['id' => $id]);

    expect($again->replayed)->toBeTrue()
        ->and($again->recordId)->toBe($first->recordId)
        // A replay never resurrects a voided punch: nothing was written, the void stands.
        ->and(World::punches())->toBe($before)
        ->and(AttendanceSeed::count('attendance_record_voids'))->toBe(1)
        ->and(World::day($w['worker'], '2026-03-02'))->toBe($day);

    // The controls: a fresh event is refused for the state, each for its own reason.
    World::refused(HrRefusal::EmployeeNotActive, fn () => $send([], 'break_start'));
    AttendanceSeed::connection()->table('employees')->where('id', $w['worker'])->update(['status' => 'active']);
    World::at('2026-03-02T12:00:00Z');
    World::refused(HrRefusal::NotClockedIn, fn () => $send([], 'break_start'));
});

it('refuses a fresh event on a locked day, but still answers the replay of one stored there (AC-39)', function () {
    $w = World::make();
    $id = attNewId();
    World::self($w, 'clock_in', ['id' => $id]);
    World::at('2026-03-02T04:00:00Z');
    AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $w['worker'])->update(['is_locked' => true, 'locked_ref' => 'PAY-1', 'locked_at' => AttendanceSeed::NOW]);

    World::refused(HrRefusal::DayLocked, fn () => World::self($w, 'break_start'));

    expect(World::self($w, 'clock_in', ['id' => $id])->replayed)->toBeTrue()
        ->and(World::punches())->toHaveCount(1);

    // After the unlock the same fresh event succeeds.
    AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $w['worker'])->update(['is_locked' => false, 'locked_ref' => null, 'locked_at' => null]);

    World::self($w, 'break_start');

    expect(World::punches())->toHaveCount(2);
});

it('does not answer a replay to a caller without the key: not_permitted, and nothing about the stored punch (AC-37)', function () {
    $w = World::make();
    $id = attNewId();
    World::self($w, 'clock_in', ['id' => $id]);
    $stranger = AttendanceSeed::employee('stranger');

    $refused = World::refused(HrRefusal::NotPermitted, fn () => World::send(World::web($w['worker'], $w['branch'], 'clock_in', ['id' => $id]), $stranger));

    expect($refused->context)->toBe(['permission' => AttendancePermissions::ATTENDANCE_CLOCK_OTHERS])
        ->and($refused->getMessage())->not->toContain($id);
});

it('refuses a different payload under a stored id as replay_conflict and leaves the row as it was (AC-38)', function (string $what) {
    $w = World::make();
    $id = attNewId();
    $til = AttendanceSeed::terminal($w['branch']);
    AttendanceSeed::grant($w['worker'], [AttendancePermissions::ATTENDANCE_CLOCK], $w['other']);
    $colleague = AttendanceSeed::employee('colleague');

    // The original: a device-timed clock-in at a till.
    World::send(['id' => $id, 'employee_id' => $w['worker'], 'type' => 'clock_in', 'source' => 'pos_terminal', 'occurred_at' => '2026-03-02T03:00:00.250Z'], $w['worker'], $w['terminal']);

    $before = World::punches();

    $original = ['id' => $id, 'employee_id' => $w['worker'], 'type' => 'clock_in', 'source' => 'pos_terminal', 'occurred_at' => '2026-03-02T03:00:00.250Z'];
    $terminal = $w['terminal'];
    $actor = $w['worker'];

    $body = match ($what) {
        'another type' => ['type' => 'break_start'] + $original,
        'another employee' => ['employee_id' => $colleague] + $original,
        'another source' => ['source' => 'web', 'branch_id' => $w['branch']] + array_diff_key($original, ['source' => 1, 'occurred_at' => 1]),
        'another terminal' => $original,
        'another branch' => ['branch_id' => $w['other']] + $original,
        'another device time' => ['occurred_at' => '2026-03-02T03:00:00.251Z'] + $original,
        'no device time' => array_diff_key($original, ['occurred_at' => 1]),
        default => throw new \InvalidArgumentException($what),
    };

    if ($what === 'another terminal') {
        $terminal = $til;
    }

    // A web event carries no terminal; the shape is judged before the replay.
    if ($what === 'another source') {
        $terminal = null;
    }

    if ($what === 'another employee') {
        $actor = $w['manager'];
    }

    $refused = World::refused(HrRefusal::ReplayConflict, fn () => World::send($body, $actor, $terminal));

    expect($refused->field)->toBe('id')
        ->and(World::punches())->toBe($before)
        ->and(AttendanceSeed::count('attendance_days'))->toBe(1);
})->with([
    'another type',
    'another employee',
    'another source',
    'another terminal',
    'another branch',
    'another device time',
    'no device time',
]);

it('matches a replay whose optional branch is omitted, or equal, and whose device time repeats to the millisecond (AC-37)', function () {
    $w = World::make();
    $id = attNewId();

    $first = World::send(['id' => $id, 'employee_id' => $w['worker'], 'type' => 'clock_in', 'source' => 'pos_terminal', 'occurred_at' => '2026-03-02T03:00:00.250Z'], $w['worker'], $w['terminal']);

    $omitted = World::send(['id' => $id, 'employee_id' => $w['worker'], 'type' => 'clock_in', 'source' => 'pos_terminal', 'occurred_at' => '2026-03-02T03:00:00.250Z'], $w['worker'], $w['terminal']);
    $equal = World::send(['id' => $id, 'employee_id' => $w['worker'], 'type' => 'clock_in', 'source' => 'pos_terminal', 'occurred_at' => '2026-03-02T03:00:00.250Z', 'branch_id' => $w['branch']], $w['worker'], $w['terminal']);

    expect([$omitted->replayed, $equal->replayed])->toBe([true, true])
        ->and($first->timeSource)->toBe('device')
        ->and($equal->punchedAt)->toBe('2026-03-02T03:00:00.250Z');
});

it('never matches a stored manual or system punch, whatever the request says (AC-37, AC-38)', function (string $source) {
    $w = World::make();
    $id = AttendanceSeed::punch($w['worker'], $w['branch'], 'clock_in', '2026-03-02T03:00:00Z', '2026-03-02', ['source' => $source, 'time_source' => $source === 'manual' ? 'correction' : 'server']);

    World::refused(HrRefusal::ReplayConflict, fn () => World::self($w, 'clock_in', ['id' => $id]));
})->with(['manual', 'system']);

it('refuses a second id naming a stored punch\'s employee, type and instant as duplicate_punch, a voided one included (AC-38)', function () {
    $w = World::make();
    $stored = AttendanceSeed::punch($w['worker'], $w['branch'], 'clock_in', '2026-03-02T03:30:00Z', '2026-03-02');

    // Effective: the sequence answers first (the employee is clocked in), as AC-27 orders it.
    World::refused(HrRefusal::AlreadyClockedIn, fn () => World::self($w, 'clock_in', ['id' => attNewId()]));

    // Voided: the sequence passes, and the unique key is the backstop.
    AttendanceSeed::void($stored, AttendanceSeed::correction($w['worker'], $w['branch'], $w['manager'], '2026-03-02'), $w['manager']);

    World::refused(HrRefusal::DuplicatePunch, fn () => World::self($w, 'clock_in', ['id' => attNewId()]));

    // The control: one second later the same event is a new instant.
    World::at('2026-03-02T03:30:01Z');

    World::self($w, 'clock_in', ['id' => attNewId()]);

    expect(World::punches())->toHaveCount(2);
});

it('answers the second send for another employee under one id as a conflict, never as the first employee\'s punch (AC-37, D-40)', function () {
    $w = World::make();
    $id = attNewId();
    World::self($w, 'clock_in', ['id' => $id]);
    $colleague = AttendanceSeed::employee('colleague');

    World::refused(HrRefusal::ReplayConflict, fn () => World::send(World::web($colleague, $w['branch'], 'clock_in', ['id' => $id]), $w['manager']));

    expect(World::punches())->toHaveCount(1)
        ->and(HrSeed::audit())->toBe([]);
});

it('re-reads the winner of a raced id under a shared lock, never with the plain read (AC-37, Ruling 7, Ruling 4)', function () {
    $w = World::make();
    $id = attNewId();
    $colleague = AttendanceSeed::employee('colleague');
    // The other request's row, committed after this one's two lookups missed it.
    AttendanceSeed::punch($colleague, $w['branch'], 'clock_in', '2026-03-02T03:00:00Z', '2026-03-02', ['id' => $id]);

    $rows = new class(app(TenantConnection::class)) extends PunchRows
    {
        /** @var list<string> */
        public array $calls = [];

        private bool $plainMissed = false;

        private bool $lockedMissed = false;

        public function byIdUnlocked(string $id): ?object
        {
            $this->calls[] = 'byIdUnlocked';

            if (! $this->plainMissed) {
                $this->plainMissed = true;

                return null;
            }

            return parent::byIdUnlocked($id);
        }

        public function byIdShared(string $id): ?object
        {
            $this->calls[] = 'byIdShared';

            if (! $this->lockedMissed) {
                $this->lockedMissed = true;

                return null;
            }

            return parent::byIdShared($id);
        }
    };

    app()->instance(PunchRows::class, $rows);

    // The id names another employee's punch: the insert is refused by the primary key, and the winner is what answers.
    World::refused(HrRefusal::ReplayConflict, fn () => World::self($w, 'clock_in', ['id' => $id]));

    // The pre-transaction lookup, the in-transaction re-check, and the fallback: the fallback is a locking read.
    expect($rows->calls)->toBe(['byIdUnlocked', 'byIdShared', 'byIdShared'])
        ->and(World::punches($w['worker']))->toBe([]);
});

it('accepts the 49th and 50th punch of a business date and refuses the 51st, voided ones counted (AC-38)', function () {
    $w = World::make('2026-03-02 03:30:00.000');
    // 48 punches from 00:00Z to 00:47Z: a clock-in, then break starts and ends; the last is a break start.
    $ids = AttendanceSeed::punchRun($w['worker'], $w['branch'], '2026-03-02', '2026-03-02T00:00:00Z', 48);
    // One of them is voided: it still counts against the limit. It is a break end in the middle,
    // so the last effective punch is still the break start and the employee is still on a break.
    AttendanceSeed::void($ids[2], AttendanceSeed::correction($w['worker'], $w['branch'], $w['manager'], '2026-03-02'), $w['manager']);

    expect(AttendanceSeed::count('attendance_records'))->toBe(48);

    // The 49th and the 50th are accepted.
    World::self($w, 'break_end');
    World::at('2026-03-02T03:31:00Z');
    World::self($w, 'break_start');
    World::at('2026-03-02T03:32:00Z');

    expect(AttendanceSeed::count('attendance_records'))->toBe(50);

    // The 51st is refused, and nothing is written.
    $refused = World::refused(HrRefusal::PunchLimit, fn () => World::self($w, 'break_end'));

    expect($refused->field)->toBeNull()
        ->and(AttendanceSeed::count('attendance_records'))->toBe(50);

    // The control: the limit is the one employee's own, on that date.
    $colleague = AttendanceSeed::employee('colleague');

    World::send(World::web($colleague, $w['branch'], 'clock_in'), $w['manager']);

    expect(AttendanceSeed::count('attendance_records'))->toBe(51);
});
