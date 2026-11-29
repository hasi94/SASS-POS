<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features\RecordClockEvent;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Rows\DayRows;
use Flexipos\Hr\Attendance\Rows\OvertimeRows;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceClockWorld as World;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceLockProbe;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Attendance\Support\LockMarkingGrammar;
use RuntimeException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 14 - RecordClockEvent, one transaction and its locks (AC-40,
| AC-43 construction, Ruling 4)
|--------------------------------------------------------------------------
|
| The punch (and any system close) and the refresh of every affected day and
| overtime row are one transaction: a failure forced after the punch row was
| written leaves neither the punch nor the day. The transaction opens by locking
| the subject employee's row, and the actor's, exclusively, in ascending id
| order, before any attendance row is read; the lock's effect is `[ENGINE]`,
| NOT VERIFIED on the stand-in, and nothing here relies on a gap lock.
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

it('persists neither the punch nor the day when a failure arrives after the day row was written (AC-40)', function () {
    $w = World::make();

    // A day gateway that writes the row and then fails: the punch was inserted before it.
    app()->bind(DayRows::class, fn () => new class(app(TenantConnection::class)) extends DayRows
    {
        public function insert(array $row): void
        {
            parent::insert($row);

            throw new RuntimeException('forced failure after the day row was written');
        }
    });

    expect(fn () => World::self($w, 'clock_in'))->toThrow(RuntimeException::class, 'forced failure');

    expect(World::punches())->toBe([])
        ->and(AttendanceSeed::count('attendance_days'))->toBe(0);
});

it('persists both when nothing fails: the control of AC-40 (and the instrument for the skip-the-recompute mutation)', function () {
    $w = World::make();

    World::self($w, 'clock_in');

    expect(World::punches())->toHaveCount(1)
        ->and(World::day($w['worker'], '2026-03-02'))->not->toBeNull();
});

it('persists neither the punch nor the day change nor the overtime row when the overtime write fails (AC-40, AC-63)', function () {
    $w = World::make('2026-03-02 12:00:00.000');
    $till = $w['terminal'];
    $send = fn (string $type, string $at) => World::send(['employee_id' => $w['worker'], 'type' => $type, 'source' => 'pos_terminal', 'occurred_at' => $at], $w['worker'], $till);

    $send('clock_in', '2026-03-02T03:00:00Z');

    $day = World::day($w['worker'], '2026-03-02');
    $punches = World::punches();

    app()->bind(OvertimeRows::class, fn () => new class(app(TenantConnection::class)) extends OvertimeRows
    {
        public function insert(array $row): void
        {
            parent::insert($row);

            throw new RuntimeException('forced failure after the overtime row was written');
        }
    });

    // Nine hours with no shift: 60 minutes over the default 480, so an overtime record is created and the write fails.
    expect(fn () => $send('clock_out', '2026-03-02T12:00:00Z'))->toThrow(RuntimeException::class);

    expect(World::punches())->toBe($punches)
        ->and(World::day($w['worker'], '2026-03-02'))->toBe($day)
        ->and(AttendanceSeed::count('overtime_records'))->toBe(0);
});

it('creates the overtime record in the same transaction when the write does not fail (the control of AC-40)', function () {
    $w = World::make('2026-03-02 12:00:00.000');
    $send = fn (string $type, string $at) => World::send(['employee_id' => $w['worker'], 'type' => $type, 'source' => 'pos_terminal', 'occurred_at' => $at], $w['worker'], $w['terminal']);

    $send('clock_in', '2026-03-02T03:00:00Z');
    $send('clock_out', '2026-03-02T12:00:00Z');

    expect(AttendanceSeed::connection()->table('overtime_records')->where('employee_id', $w['worker'])->value('minutes'))->toBe(60);
});

it('opens by locking the subject and the actor exclusively in ascending id order, before any attendance row is read (Ruling 4)', function () {
    $w = World::make();
    $colleague = AttendanceSeed::employee('colleague');

    $log = AttendanceLockProbe::during(fn () => World::send(World::web($colleague, $w['branch'], 'clock_in'), $w['manager']));
    $inside = AttendanceLockProbe::inTransaction($log);

    $ids = [$colleague, $w['manager']];
    sort($ids, SORT_STRING);

    expect($inside[0])->toContain('"employees"')->and($inside[0])->toContain(LockMarkingGrammar::FOR_UPDATE)->and($inside[0])->toContain($ids[0])
        ->and($inside[1])->toContain('"employees"')->and($inside[1])->toContain(LockMarkingGrammar::FOR_UPDATE)->and($inside[1])->toContain($ids[1])
        ->and(AttendanceLockProbe::firstOn($inside, 'attendance_records'))->toBeGreaterThan(1);
});

it('locks one row when the actor is the subject, then reads the neighbours under shared locks, the day for update (Ruling 4)', function () {
    $w = World::make();

    $inside = AttendanceLockProbe::inTransaction(AttendanceLockProbe::during(fn () => World::self($w, 'clock_in')));

    $employees = array_values(array_filter($inside, static fn (string $sql): bool => str_contains($sql, '"employees"') && str_contains($sql, LockMarkingGrammar::FOR_UPDATE)));
    $records = array_values(array_filter($inside, static fn (string $sql): bool => str_contains($sql, '"attendance_records"') && str_starts_with($sql, 'select')));
    $dayLock = AttendanceLockProbe::firstOn($inside, 'attendance_days');

    expect($employees)->toHaveCount(1)
        ->and($inside[0])->toContain('"employees"')
        ->and($records)->not->toBe([])
        ->and(array_values(array_filter($records, static fn (string $sql): bool => ! str_contains($sql, LockMarkingGrammar::SHARED))))->toBe([])
        ->and($inside[$dayLock])->toContain(LockMarkingGrammar::FOR_UPDATE);
});

it('relies on no gap lock: the row it locks first exists whatever the employee\'s punch history is (FP-468)', function () {
    $w = World::make();

    // An employee with no punch at all: the lock still has a row to take, and the first statement is on it.
    expect(AttendanceSeed::count('attendance_records'))->toBe(0);

    $inside = AttendanceLockProbe::inTransaction(AttendanceLockProbe::during(fn () => World::self($w, 'clock_in')));

    expect($inside[0])->toContain('"employees"')->and($inside[0])->toContain(LockMarkingGrammar::FOR_UPDATE)->and($inside[0])->toContain($w['worker']);
});
