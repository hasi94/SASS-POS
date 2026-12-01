<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features\ListAttendanceRecords;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Features\ListAttendanceRecords\ListAttendanceRecords;
use Flexipos\Hr\Attendance\Features\ListAttendanceRecords\ListAttendanceRecordsHandler;
use Flexipos\Hr\Attendance\Features\ListShifts\ListShiftsHandler;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Support\Cursor;
use Flexipos\Hr\Support\Page;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 15 - ListAttendanceRecords (AC-42, AC-75)
|--------------------------------------------------------------------------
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
 * @param  array<array-key, mixed>  $filters
 */
function attListRecords(string $employee, array $filters, mixed $size = null, mixed $cursor = null, ?string $actor = null): Page
{
    return app(ListAttendanceRecordsHandler::class)->handle(
        new ListAttendanceRecords($employee, $filters, $size, $cursor, $actor ?? AttendanceSeed::actor('lister'.uniqid(), [AttendancePermissions::ATTENDANCE_VIEW])),
    );
}

/**
 * @return list<string>
 */
function attRecordTypes(Page $page): array
{
    return array_map(static fn (array $item): string => $item['type'], $page->items);
}

it('lists the punches of a date range ordered by instant then the tie order, with every AC-42 field (AC-42)', function () {
    $employee = AttendanceSeed::employee('worker');
    $manager = AttendanceSeed::employee('manager');
    $branch = AttendanceSeed::branch();
    $till = AttendanceSeed::terminal($branch);

    // Stored out of order, with a tie at one instant: the answer is in instant and tie order.
    AttendanceSeed::punch($employee, $branch, 'clock_out', '2026-03-02T05:00:00Z', '2026-03-02');
    AttendanceSeed::punch($employee, $branch, 'break_end', '2026-03-02T04:00:00Z', '2026-03-02');
    AttendanceSeed::punch($employee, $branch, 'clock_in', '2026-03-02T03:00:00.500Z', '2026-03-02', ['source' => 'pos_terminal', 'terminal_id' => $till, 'time_source' => 'device', 'entered_by' => $manager, 'note' => 'a note']);
    AttendanceSeed::punch($employee, $branch, 'break_start', '2026-03-02T04:00:00Z', '2026-03-02');
    // Another date, another employee: not in the range.
    AttendanceSeed::punch($employee, $branch, 'clock_in', '2026-03-09T03:00:00Z', '2026-03-09');
    AttendanceSeed::punch(AttendanceSeed::employee('other'), $branch, 'clock_in', '2026-03-02T03:00:00Z', '2026-03-02');

    $page = attListRecords($employee, ['from' => '2026-03-02', 'to' => '2026-03-02']);

    expect(attRecordTypes($page))->toBe(['clock_in', 'break_start', 'break_end', 'clock_out'])
        ->and($page->items[0])->toMatchArray([
            'type' => 'clock_in', 'punched_at' => '2026-03-02T03:00:00.500Z', 'business_date' => '2026-03-02', 'branch_id' => $branch,
            'source' => 'pos_terminal', 'terminal_id' => $till, 'time_source' => 'device', 'is_manual' => false,
            'entered_by' => $manager, 'note' => 'a note', 'created_at' => AttendanceSeed::NOW, 'voided' => false,
            'voided_at' => null, 'void_correction_id' => null,
        ])
        ->and(array_keys($page->items[0]))->toBe([
            'id', 'type', 'punched_at', 'business_date', 'branch_id', 'source', 'terminal_id', 'time_source', 'is_manual',
            'entered_by', 'note', 'created_at', 'voided', 'voided_at', 'void_correction_id',
        ])
        ->and($page->nextCursor)->toBeNull();
});

it('shows a voided punch, flagged with when and by which correction, and never hides it (AC-42, AC-5)', function () {
    $employee = AttendanceSeed::employee('worker');
    $branch = AttendanceSeed::branch();
    $kept = AttendanceSeed::punch($employee, $branch, 'clock_in', '2026-03-02T03:00:00Z', '2026-03-02');
    $voided = AttendanceSeed::punch($employee, $branch, 'clock_out', '2026-03-02T11:00:00Z', '2026-03-02');
    $correction = AttendanceSeed::correction($employee, $branch, $employee, '2026-03-02');
    AttendanceSeed::void($voided, $correction, $employee);

    $items = array_column(attListRecords($employee, ['from' => '2026-03-02', 'to' => '2026-03-02'])->items, null, 'id');

    expect($items)->toHaveCount(2)
        ->and($items[$kept])->toMatchArray(['voided' => false, 'voided_at' => null, 'void_correction_id' => null])
        ->and($items[$voided])->toMatchArray(['voided' => true, 'voided_at' => AttendanceSeed::NOW, 'void_correction_id' => $correction]);
});

it('keeps a punch whose business date is in the range, whatever its instant, both ends counted (AC-42)', function () {
    $employee = AttendanceSeed::employee('worker');
    $branch = AttendanceSeed::branch();
    AttendanceSeed::punch($employee, $branch, 'clock_in', '2026-03-01T20:00:00Z', '2026-03-01');
    AttendanceSeed::punch($employee, $branch, 'clock_out', '2026-03-02T02:00:00Z', '2026-03-01');
    AttendanceSeed::punch($employee, $branch, 'clock_in', '2026-03-02T03:00:00Z', '2026-03-02');

    expect(attRecordTypes(attListRecords($employee, ['from' => '2026-03-01', 'to' => '2026-03-01'])))->toBe(['clock_in', 'clock_out'])
        ->and(attRecordTypes(attListRecords($employee, ['from' => '2026-03-02', 'to' => '2026-03-02'])))->toBe(['clock_in'])
        ->and(attRecordTypes(attListRecords($employee, ['from' => '2026-03-01', 'to' => '2026-03-02'])))->toBe(['clock_in', 'clock_out', 'clock_in']);
});

it('accepts a range of 366 days and refuses 367 as range_invalid, and a reversed one as date_order (AC-42)', function () {
    $employee = AttendanceSeed::employee('worker');

    attListRecords($employee, ['from' => '2026-01-01', 'to' => '2026-12-31']);
    attListRecords($employee, ['from' => '2028-01-01', 'to' => '2028-12-31']);

    HrRefusals::expect(HrRefusal::RangeInvalid, fn () => attListRecords($employee, ['from' => '2026-01-01', 'to' => '2027-01-02']));
    HrRefusals::expect(HrRefusal::RangeInvalid, fn () => attListRecords($employee, ['from' => '2028-01-01', 'to' => '2029-01-01']));
    HrRefusals::expect(HrRefusal::DateOrder, fn () => attListRecords($employee, ['from' => '2026-03-02', 'to' => '2026-03-01']));
});

it('requires both ends and refuses anything else as validation (AC-42)', function (array $filters) {
    HrRefusals::expect(HrRefusal::Validation, fn () => attListRecords(AttendanceSeed::employee('worker'), $filters));
})->with([
    'no range' => [[]],
    'no end' => [['from' => '2026-03-02']],
    'no start' => [['to' => '2026-03-02']],
    'not a date' => [['from' => '2026-02-30', 'to' => '2026-03-02']],
    'a stray filter' => [['from' => '2026-03-02', 'to' => '2026-03-02', 'type' => 'clock_in']],
]);

it('pages by a keyset cursor over the ties too, every punch once and in order (AC-42)', function () {
    $employee = AttendanceSeed::employee('worker');
    $branch = AttendanceSeed::branch();

    foreach (['clock_in', 'break_start', 'break_end', 'clock_out'] as $type) {
        AttendanceSeed::punch($employee, $branch, $type, '2026-03-02T03:00:00Z', '2026-03-02');
    }

    AttendanceSeed::punch($employee, $branch, 'clock_in', '2026-03-02T09:00:00Z', '2026-03-02');

    $range = ['from' => '2026-03-02', 'to' => '2026-03-02'];
    $first = attListRecords($employee, $range, 2);
    $second = attListRecords($employee, $range, 2, $first->nextCursor);
    $third = attListRecords($employee, $range, 2, $second->nextCursor);

    expect(attRecordTypes($first))->toBe(['clock_in', 'break_start'])
        ->and(attRecordTypes($second))->toBe(['break_end', 'clock_out'])
        ->and(attRecordTypes($third))->toBe(['clock_in'])
        ->and($third->nextCursor)->toBeNull();
});

it('refuses a page size outside 1 to 200 and a foreign, half-key or malformed cursor (AC-42, AC-75)', function () {
    $employee = AttendanceSeed::employee('worker');
    $range = ['from' => '2026-03-02', 'to' => '2026-03-02'];

    foreach ([0, 201, '50', 1.5] as $size) {
        HrRefusals::expect(HrRefusal::PageSizeInvalid, fn () => attListRecords($employee, $range, $size));
    }

    foreach (['junk', 3, Cursor::encode(ListShiftsHandler::LIST, ['A', 'B', 'C']), Cursor::encode(ListAttendanceRecordsHandler::LIST, ['2026-03-02 03:00:00.000', '0'])] as $cursor) {
        HrRefusals::expect(HrRefusal::CursorInvalid, fn () => attListRecords($employee, $range, null, $cursor));
    }
});

it('refuses an unknown or soft-deleted employee as not_found and needs the view key (AC-42)', function () {
    $ghost = AttendanceSeed::employee('ghost', ['deleted_at' => AttendanceSeed::NOW]);
    $range = ['from' => '2026-03-02', 'to' => '2026-03-02'];

    HrRefusals::expect(HrRefusal::NotFound, fn () => attListRecords(strtoupper((string) Str::ulid()), $range));
    HrRefusals::expect(HrRefusal::NotFound, fn () => attListRecords($ghost, $range));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => attListRecords(AttendanceSeed::employee('worker'), $range, null, null, AttendanceSeed::actor('clock-only', [AttendancePermissions::ATTENDANCE_CLOCK], AttendanceSeed::branch())));
});
