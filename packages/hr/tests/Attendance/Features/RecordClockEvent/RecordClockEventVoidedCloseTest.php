<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features\RecordClockEvent;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Rows\PunchRows;
use Flexipos\Hr\Attendance\Rules\PunchSequence;
use Flexipos\Hr\Attendance\Rules\WallClock;
use Flexipos\Hr\Attendance\Support\ClockState;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceClockWorld as World;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 BUG-1 - a clock-in over a stale session whose system close was voided
| (AC-36, AC-38, AC-37, D-13)
|--------------------------------------------------------------------------
|
| The system close of a stale session is keyed (employee, clock_out, instant)
| like any punch, and a voided row still holds its key (AC-38). When a later
| correction voids that close and adds nothing, the session is open and stale
| again; the next clock-in must close it without colliding with the voided row,
| so the close takes the first free whole millisecond from the session's own
| clock-in instant: one millisecond later per row already in the way. Nothing
| is invented: the worked minutes of the session stay zero and the day stays
| flagged for review.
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
 * A worker clocked in at 01:00:00.000Z on 2026-03-01 and never out; the clock stands at 03:30Z the next day.
 *
 * @return array{branch: string, other: string, worker: string, manager: string, terminal: string, session: string}
 */
function attVoidedCloseWorld(): array
{
    $w = World::make('2026-03-02 03:30:00.000');
    $w['session'] = AttendanceSeed::punch($w['worker'], $w['branch'], 'clock_in', '2026-03-01T01:00:00Z', '2026-03-01');

    return $w;
}

/**
 * Void one punch through its own correction row, as the approved correction would.
 *
 * @param  array<string, string>  $w
 */
function attVoidedCloseVoid(array $w, string $recordId, string $businessDate): void
{
    AttendanceSeed::void($recordId, AttendanceSeed::correction($w['worker'], $w['branch'], $w['manager'], $businessDate), $w['manager']);
}

/**
 * Clock in over the stale session at an instant, then void the system close it wrote and the clock-in itself
 * (a void-only correction): the old session is open and stale again. Returns the id of the close that was voided.
 *
 * @param  array<string, string>  $w
 */
function attVoidedCloseRound(array $w, string $nowIso): string
{
    World::at($nowIso);
    $result = World::self($w, 'clock_in');

    $closes = AttendanceSeed::connection()->table('attendance_records as r')
        ->leftJoin('attendance_record_voids as v', 'v.record_id', '=', 'r.id')
        ->whereNull('v.record_id')
        ->where('r.source', 'system')
        ->pluck('r.id')
        ->all();

    expect($closes)->toHaveCount(1);

    attVoidedCloseVoid($w, (string) $closes[0], '2026-03-01');
    attVoidedCloseVoid($w, $result->recordId, $result->businessDate);

    return (string) $closes[0];
}

/**
 * The system close rows, voided ones included, oldest first.
 *
 * @return list<array<string, mixed>>
 */
function attVoidedCloseSystemRows(): array
{
    return array_values(array_filter(World::punches(), static fn (array $row): bool => $row['source'] === 'system'));
}

it('lets the employee clock in after one voided system close, the new close one millisecond past the voided one (AC-36)', function () {
    $w = attVoidedCloseWorld();
    $voided = attVoidedCloseRound($w, '2026-03-02T03:30:00Z');

    World::at('2026-03-02T04:00:00Z');
    $result = World::self($w, 'clock_in');

    $closes = attVoidedCloseSystemRows();

    expect($result->stateAfter)->toBe('in')
        ->and($result->replayed)->toBeFalse()
        ->and($closes)->toHaveCount(2)
        ->and($closes[0]['id'])->toBe($voided)
        ->and($closes[0]['punched_at'])->toBe('2026-03-01 01:00:00.000')
        ->and($closes[1])->toMatchArray([
            'type' => 'clock_out', 'source' => 'system', 'punched_at' => '2026-03-01 01:00:00.001', 'business_date' => '2026-03-01',
            'branch_id' => $w['branch'], 'note' => 'missed_clock_out', 'entered_by' => null,
        ]);
});

it('lets the employee clock in after two voided system closes, the new close two milliseconds past the session (AC-36)', function () {
    $w = attVoidedCloseWorld();
    attVoidedCloseRound($w, '2026-03-02T03:30:00Z');
    attVoidedCloseRound($w, '2026-03-02T04:00:00Z');

    World::at('2026-03-02T04:30:00Z');
    $result = World::self($w, 'clock_in');

    expect($result->stateAfter)->toBe('in')
        ->and(array_column(attVoidedCloseSystemRows(), 'punched_at'))->toBe([
            '2026-03-01 01:00:00.000', '2026-03-01 01:00:00.001', '2026-03-01 01:00:00.002',
        ]);
});

it('steps past a voided clock-out that is not a system close, which a count of voided system closes would collide with (AC-38)', function () {
    $w = attVoidedCloseWorld();
    $manual = AttendanceSeed::punch($w['worker'], $w['branch'], 'clock_out', '2026-03-01T01:00:00Z', '2026-03-01', ['source' => 'manual', 'time_source' => 'correction', 'is_manual' => true]);
    attVoidedCloseVoid($w, $manual, '2026-03-01');

    $result = World::self($w, 'clock_in');

    expect($result->stateAfter)->toBe('in')
        ->and(array_column(attVoidedCloseSystemRows(), 'punched_at'))->toBe(['2026-03-01 01:00:00.001']);
});

it('answers a replay of that clock-in from the stored row and writes no second close (AC-37)', function () {
    $w = attVoidedCloseWorld();
    attVoidedCloseRound($w, '2026-03-02T03:30:00Z');

    World::at('2026-03-02T04:00:00Z');
    $id = strtoupper((string) Str::ulid());
    $first = World::self($w, 'clock_in', ['id' => $id]);
    $written = World::punches();

    World::at('2026-03-02T04:05:00Z');
    $second = World::self($w, 'clock_in', ['id' => $id]);

    expect($first->replayed)->toBeFalse()
        ->and($second->replayed)->toBeTrue()
        ->and($second->recordId)->toBe($id)
        ->and($second->punchedAt)->toBe($first->punchedAt)
        ->and(World::punches())->toBe($written)
        ->and(attVoidedCloseSystemRows())->toHaveCount(2);
});

it('keeps the effective sequence valid, the old day at zero worked minutes and flagged, and the new session closable (AC-36, D-13, AC-60)', function () {
    $w = attVoidedCloseWorld();
    attVoidedCloseRound($w, '2026-03-02T03:30:00Z');
    attVoidedCloseRound($w, '2026-03-02T04:00:00Z');

    World::at('2026-03-02T04:30:00Z');
    World::self($w, 'clock_in');

    $rows = AttendanceSeed::connection()->table('attendance_records as r')
        ->leftJoin('attendance_record_voids as v', 'v.record_id', '=', 'r.id')
        ->whereNull('v.record_id')
        ->where('r.employee_id', $w['worker'])
        ->select('r.*')
        ->get()
        ->all();
    $effective = array_map(app(PunchRows::class)->punchOf(...), $rows);

    expect(PunchSequence::isValid($effective))->toBeTrue()
        ->and(PunchSequence::stateOf($effective))->toBe(ClockState::In)
        ->and(array_map(static fn ($punch): string => $punch->type->value, $effective))->toBe(['clock_in', 'clock_out', 'clock_in'])
        ->and(World::day($w['worker'], '2026-03-01'))->toMatchArray([
            'worked_minutes' => 0, 'status' => 'absent', 'needs_review' => 1, 'review_reason' => 'missed_clock_out',
        ]);

    // The new session carries on as any other.
    World::at('2026-03-02T05:00:00Z');

    expect(World::self($w, 'clock_out')->stateAfter)->toBe('out');
});

it('still refuses the clock-in when the stale session\'s own day is locked, and writes nothing (AC-27, fix round)', function () {
    $w = attVoidedCloseWorld();
    attVoidedCloseRound($w, '2026-03-02T03:30:00Z');
    AttendanceSeed::connection()->table('attendance_days')
        ->where('employee_id', $w['worker'])->where('business_date', '2026-03-01')
        ->update(['is_locked' => true, 'locked_ref' => 'PAY-1', 'locked_at' => AttendanceSeed::NOW]);
    World::at('2026-03-02T04:00:00Z');
    $before = World::punches();

    World::refused(HrRefusal::DayLocked, fn () => World::self($w, 'clock_in'));

    expect(World::punches())->toBe($before);
});

it('scans at most one second of milliseconds: the last free one is used, and with none free the clock-in is refused duplicate_punch and nothing is written (AC-36, AC-38)', function () {
    $w = attVoidedCloseWorld();
    $connection = AttendanceSeed::connection();
    $correction = AttendanceSeed::correction($w['worker'], $w['branch'], $w['manager'], '2026-03-01');
    $start = AttendanceSeed::ms('2026-03-01T01:00:00Z');
    $rows = [];
    $voids = [];

    // Voided real clock-outs on every millisecond of the first second but the last.
    for ($offset = 0; $offset < 999; $offset++) {
        $id = strtoupper((string) Str::ulid());
        $rows[] = [
            'id' => $id, 'employee_id' => $w['worker'], 'branch_id' => $w['branch'], 'type' => 'clock_out',
            'punched_at' => WallClock::formatStorage($start + $offset), 'business_date' => '2026-03-01', 'source' => 'manual',
            'terminal_id' => null, 'time_source' => 'correction', 'is_manual' => true, 'entered_by' => null, 'note' => null, 'created_at' => AttendanceSeed::NOW,
        ];
        $voids[] = ['record_id' => $id, 'correction_id' => $correction, 'voided_by' => $w['manager'], 'voided_at' => AttendanceSeed::NOW];
    }

    foreach (array_chunk($rows, 100) as $chunk) {
        $connection->table('attendance_records')->insert($chunk);
    }

    foreach (array_chunk($voids, 100) as $chunk) {
        $connection->table('attendance_record_voids')->insert($chunk);
    }

    World::self($w, 'clock_in');

    expect(array_column(attVoidedCloseSystemRows(), 'punched_at'))->toBe(['2026-03-01 01:00:00.999']);

    // With the thousandth taken as well the scan is out of room: refused, and nothing of this request stays written.
    $close = (string) $connection->table('attendance_records')->where('source', 'system')->value('id');
    $candidate = (string) $connection->table('attendance_records')->where('business_date', '2026-03-02')->value('id');
    attVoidedCloseVoid($w, $close, '2026-03-01');
    attVoidedCloseVoid($w, $candidate, '2026-03-02');
    World::at('2026-03-02T04:00:00Z');
    $before = World::punches();

    World::refused(HrRefusal::DuplicatePunch, fn () => World::self($w, 'clock_in'));

    expect(World::punches())->toBe($before);
});
