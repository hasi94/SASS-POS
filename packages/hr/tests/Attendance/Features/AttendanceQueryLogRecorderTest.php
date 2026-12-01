<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Rows\ShiftRows;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceMatrix;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceQueryLog;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceScenario;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 10 - the query-log recorder's own proof
|--------------------------------------------------------------------------
|
| The sweeps of step 20 (no tenant predicate, append-only, no statement from a
| foreign frame) read this recorder. Before any of them can be trusted it must
| be shown to see: it records what runs inside its window and nothing outside
| it, it names the class that asked, it tells a write from a read, and its
| append-only rule reports an update and a delete of a punch and not an insert.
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

it('records the statements of an operation inside its window, attributed to the asking class, and none outside it', function () {
    $log = AttendanceQueryLog::attach();
    $actor = AttendanceSeed::admin();
    $targets = AttendanceMatrix::targets();

    // The seeds above ran before the window opened: none of them is in the log.
    expect($log->entries)->toBe([]);

    $log->during(fn () => AttendanceScenario::scripts()['CreateShift']['success']($actor, $targets));

    $mark = count($log->entries);

    // And a statement after the window closes is not recorded.
    AttendanceSeed::count('shifts');

    $shiftWrites = array_values(array_filter(
        $log->entries,
        static fn (array $entry): bool => AttendanceQueryLog::isWrite($entry['sql']) && AttendanceQueryLog::writeTarget($entry['sql']) === 'shifts',
    ));

    fwrite(STDOUT, "\nstatements recorded: ".$mark.'; shift writes: '.count($shiftWrites)."\n");

    expect($mark)->toBeGreaterThan(0)
        ->and(count($log->entries))->toBe($mark)
        ->and($shiftWrites)->toHaveCount(1)
        ->and($shiftWrites[0]['caller'])->toBe(ShiftRows::class)
        ->and(AttendanceQueryLog::touchesAttendanceTable($shiftWrites[0]['sql']))->toBeTrue();
});

it('tells a write from a read and names the table a write targets', function () {
    expect(AttendanceQueryLog::isWrite('insert into "shifts" ("id") values (?)'))->toBeTrue()
        ->and(AttendanceQueryLog::isWrite('select * from "shifts"'))->toBeFalse()
        ->and(AttendanceQueryLog::writeTarget('update "attendance_days" set "x" = ?'))->toBe('attendance_days')
        ->and(AttendanceQueryLog::writeTarget('delete from `attendance_records` where id = ?'))->toBe('attendance_records')
        ->and(AttendanceQueryLog::writeTarget('select * from "shifts"'))->toBeNull();
});

it('reports an update or a delete of a punch or a void and never an insert (AC-5, the mutation control)', function () {
    $entry = static fn (string $sql): array => ['connection' => 'tenant', 'sql' => $sql, 'caller' => 'Scratch'];

    expect(AttendanceQueryLog::appendOnlyViolations([
        $entry('insert into "attendance_records" ("id") values (?)'),
        $entry('insert into "attendance_record_voids" ("record_id") values (?)'),
        $entry('select * from "attendance_records"'),
        $entry('update "attendance_days" set "x" = ?'),
    ]))->toBe([])
        ->and(AttendanceQueryLog::appendOnlyViolations([$entry('update "attendance_records" set "note" = ?')]))->toHaveCount(1)
        ->and(AttendanceQueryLog::appendOnlyViolations([$entry('delete from "attendance_record_voids" where "record_id" = ?')]))->toHaveCount(1);
});
