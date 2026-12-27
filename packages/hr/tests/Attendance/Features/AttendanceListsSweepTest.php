<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Features\ListAttendanceDays\ListAttendanceDays;
use Flexipos\Hr\Attendance\Features\ListAttendanceDays\ListAttendanceDaysHandler;
use Flexipos\Hr\Attendance\Features\ListAttendanceRecords\ListAttendanceRecords;
use Flexipos\Hr\Attendance\Features\ListAttendanceRecords\ListAttendanceRecordsHandler;
use Flexipos\Hr\Attendance\Features\ListCorrections\ListCorrections;
use Flexipos\Hr\Attendance\Features\ListCorrections\ListCorrectionsHandler;
use Flexipos\Hr\Attendance\Features\ListOpenSessions\ListOpenSessions;
use Flexipos\Hr\Attendance\Features\ListOpenSessions\ListOpenSessionsHandler;
use Flexipos\Hr\Attendance\Features\ListOvertimeRecords\ListOvertimeRecords;
use Flexipos\Hr\Attendance\Features\ListOvertimeRecords\ListOvertimeRecordsHandler;
use Flexipos\Hr\Attendance\Features\ListShiftAssignments\ListShiftAssignments;
use Flexipos\Hr\Attendance\Features\ListShiftAssignments\ListShiftAssignmentsHandler;
use Flexipos\Hr\Attendance\Features\ListShifts\ListShifts;
use Flexipos\Hr\Attendance\Features\ListShifts\ListShiftsHandler;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Support\Cursor;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceMatrix;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceOperations;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use LogicException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 20 - AC-75: the list sweep
|--------------------------------------------------------------------------
|
| Every list operation, enumerated from the directory and printed, refuses a
| page size of 0, 201 and -1 `page_size_invalid`, a malformed cursor, a
| cursor that belongs to another list and a cursor of the wrong length
| `cursor_invalid`, and (where it has a date window) a window of 367 days
| `range_invalid` and a reversed one `date_order`. The bounds themselves (1 and
| 200, and 366 days) are not refused: the control that each refusal is the
| bound and not a blanket.
*/

uses(TestCase::class);

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');
    AttendanceSeed::fixClock();
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * The seven lists: the handler, and the parts of its cursor's key.
 *
 * @return array<string, array{handler: class-string, parts: int, window: bool}>
 */
function attLists(): array
{
    return [
        'ListShifts' => ['handler' => ListShiftsHandler::class, 'parts' => 2, 'window' => false],
        'ListShiftAssignments' => ['handler' => ListShiftAssignmentsHandler::class, 'parts' => 2, 'window' => true],
        'ListAttendanceRecords' => ['handler' => ListAttendanceRecordsHandler::class, 'parts' => 3, 'window' => true],
        'ListOpenSessions' => ['handler' => ListOpenSessionsHandler::class, 'parts' => 2, 'window' => false],
        'ListCorrections' => ['handler' => ListCorrectionsHandler::class, 'parts' => 2, 'window' => true],
        'ListAttendanceDays' => ['handler' => ListAttendanceDaysHandler::class, 'parts' => 2, 'window' => true],
        'ListOvertimeRecords' => ['handler' => ListOvertimeRecordsHandler::class, 'parts' => 2, 'window' => true],
    ];
}

/**
 * One call of a list operation with the given page size, cursor and (for the lists that have one) date window.
 *
 * @param  array<string, string>  $w
 * @param  array<string, string>  $window
 */
function attListCall(string $slice, array $w, mixed $size, mixed $cursor, array $window = []): mixed
{
    $a = $w['admin'];
    $employee = $w['employee'];
    // The records list needs its window; the others take it as a filter.
    $range = $window === [] ? ['from' => '2026-03-01', 'to' => '2026-03-02'] : $window;

    return match ($slice) {
        'ListShifts' => app(ListShiftsHandler::class)->handle(new ListShifts([], $size, $cursor, $a)),
        'ListShiftAssignments' => app(ListShiftAssignmentsHandler::class)->handle(new ListShiftAssignments($employee, $window, $size, $cursor, $a)),
        'ListAttendanceRecords' => app(ListAttendanceRecordsHandler::class)->handle(new ListAttendanceRecords($employee, $range, $size, $cursor, $a)),
        'ListOpenSessions' => app(ListOpenSessionsHandler::class)->handle(new ListOpenSessions([], $size, $cursor, $a)),
        'ListCorrections' => app(ListCorrectionsHandler::class)->handle(new ListCorrections($window, $size, $cursor, $a)),
        'ListAttendanceDays' => app(ListAttendanceDaysHandler::class)->handle(new ListAttendanceDays($window, $size, $cursor, $a)),
        'ListOvertimeRecords' => app(ListOvertimeRecordsHandler::class)->handle(new ListOvertimeRecords($window, $size, $cursor, $a)),
        default => throw new LogicException("There is no list call for [{$slice}]: add it here."),
    };
}

/**
 * The reason a call was refused, or null when it was not.
 *
 * @param  callable(): mixed  $call
 */
function attListRefusal(callable $call): ?HrRefusal
{
    try {
        $call();
    } catch (HrRefused $refused) {
        return $refused->reason;
    }

    return null;
}

it('enumerates the seven lists from the directory, and gives each its own cursor name (AC-75)', function () {
    $lists = array_values(array_filter(
        array_map(static fn (array $operation): string => $operation['slice'], AttendanceOperations::all()),
        static fn (string $slice): bool => str_starts_with($slice, 'List'),
    ));

    fwrite(STDOUT, "\n".count($lists).' lists: '.implode(', ', $lists)."\n");

    $names = array_map(static fn (array $list): string => (string) constant($list['handler'].'::LIST'), attLists());

    expect($lists)->toHaveCount(7)
        ->and($lists)->toEqualCanonicalizing(array_keys(attLists()))
        ->and(array_unique($names))->toHaveCount(7);
});

it('refuses page size 0, 201 and -1, a malformed, foreign and short cursor, on every list (AC-75)', function (string $slice) {
    $w = ['admin' => AttendanceSeed::admin(), 'employee' => AttendanceMatrix::targets()['employee']];
    $list = attLists()[$slice];
    $foreign = array_values(array_filter(array_map(static fn (array $other): string => (string) constant($other['handler'].'::LIST'), attLists()), static fn (string $name): bool => $name !== constant($list['handler'].'::LIST')))[0];

    foreach ([0, 201, -1] as $size) {
        expect(attListRefusal(fn () => attListCall($slice, $w, $size, null)))->toBe(HrRefusal::PageSizeInvalid, "{$slice} page size {$size}");
    }

    foreach (['not-a-cursor', '!!!', ''] as $cursor) {
        expect(attListRefusal(fn () => attListCall($slice, $w, 10, $cursor)))->toBe(HrRefusal::CursorInvalid, "{$slice} cursor [{$cursor}]");
    }

    // A cursor another list issued, and one of this list's name with the wrong number of parts.
    expect(attListRefusal(fn () => attListCall($slice, $w, 10, Cursor::encode($foreign, array_fill(0, $list['parts'], 'x')))))->toBe(HrRefusal::CursorInvalid, "{$slice} foreign cursor")
        ->and(attListRefusal(fn () => attListCall($slice, $w, 10, Cursor::encode((string) constant($list['handler'].'::LIST'), array_fill(0, $list['parts'] + 1, 'x')))))->toBe(HrRefusal::CursorInvalid, "{$slice} long cursor");

    // The control: the bounds themselves are accepted, so the refusals above are the bound.
    foreach ([1, 200] as $size) {
        expect(attListRefusal(fn () => attListCall($slice, $w, $size, null)))->toBeNull("{$slice} page size {$size}");
    }
})->with(fn () => array_keys(attLists()));

it('refuses a window of 367 days and a reversed one on every list that has a window, and accepts 366 (AC-75)', function (string $slice) {
    $w = ['admin' => AttendanceSeed::admin(), 'employee' => AttendanceMatrix::targets()['employee']];

    expect(attListRefusal(fn () => attListCall($slice, $w, null, null, ['from' => '2026-01-01', 'to' => '2027-01-02'])))->toBe(HrRefusal::RangeInvalid, $slice)
        ->and(attListRefusal(fn () => attListCall($slice, $w, null, null, ['from' => '2026-03-05', 'to' => '2026-03-04'])))->toBe(HrRefusal::DateOrder, $slice)
        // The control: 366 days is the longest window.
        ->and(attListRefusal(fn () => attListCall($slice, $w, null, null, ['from' => '2026-01-01', 'to' => '2027-01-01'])))->toBeNull($slice);
})->with(fn () => array_keys(array_filter(attLists(), static fn (array $list): bool => $list['window'])));
