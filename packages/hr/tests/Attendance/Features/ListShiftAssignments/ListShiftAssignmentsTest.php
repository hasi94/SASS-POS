<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features\ListShiftAssignments;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Features\ListShiftAssignments\ListShiftAssignments;
use Flexipos\Hr\Attendance\Features\ListShiftAssignments\ListShiftAssignmentsHandler;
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
| T-041 plan step 12 - ListShiftAssignments (AC-26, AC-75)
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
function attListAssignments(string $employee, array $filters = [], mixed $size = null, mixed $cursor = null, ?string $actor = null): Page
{
    return app(ListShiftAssignmentsHandler::class)->handle(
        new ListShiftAssignments($employee, $filters, $size, $cursor, $actor ?? AttendanceSeed::actor('lister'.uniqid(), [AttendancePermissions::SHIFTS_VIEW])),
    );
}

/**
 * @return list<string>
 */
function attAssignmentStarts(Page $page): array
{
    return array_map(static fn (array $item): string => $item['effective_from'], $page->items);
}

/**
 * Four assignments of one employee, in an order that is not their date order.
 *
 * @return array{employee: string, ids: array<string, string>}
 */
function attAssignmentsWorld(): array
{
    $employee = AttendanceSeed::employee('worker');
    $shift = AttendanceSeed::shift('LA1');

    $ids = [
        'c' => AttendanceSeed::assignment($employee, $shift, ['effective_from' => '2026-09-01', 'effective_to' => '2026-10-31', 'weekdays' => [3]]),
        'a' => AttendanceSeed::assignment($employee, $shift, ['effective_from' => '2026-01-01', 'effective_to' => '2026-02-28', 'weekdays' => [1, 2]]),
        'd' => AttendanceSeed::assignment($employee, $shift, ['effective_from' => '2026-11-01']),
        'b' => AttendanceSeed::assignment($employee, $shift, ['effective_from' => '2026-03-01', 'effective_to' => '2026-08-31', 'weekdays' => [1, 2]]),
    ];

    // Another employee's assignment never appears.
    AttendanceSeed::assignment(AttendanceSeed::employee('other'), $shift);

    return ['employee' => $employee, 'ids' => $ids];
}

it('lists one employee\'s assignments ordered by effective_from, with the fields a read returns (AC-26)', function () {
    $w = attAssignmentsWorld();

    $page = attListAssignments($w['employee']);

    expect(attAssignmentStarts($page))->toBe(['2026-01-01', '2026-03-01', '2026-09-01', '2026-11-01'])
        ->and(array_column($page->items, 'id'))->toBe([$w['ids']['a'], $w['ids']['b'], $w['ids']['c'], $w['ids']['d']])
        ->and(array_keys($page->items[0]))->toBe(['id', 'employee_id', 'shift_id', 'effective_from', 'effective_to', 'weekdays', 'branch_id'])
        ->and($page->items[0])->toMatchArray(['employee_id' => $w['employee'], 'effective_to' => '2026-02-28', 'weekdays' => [1, 2], 'branch_id' => null])
        ->and($page->items[3]['effective_to'])->toBeNull()
        ->and($page->items[3]['weekdays'])->toBe([1, 2, 3, 4, 5, 6, 7]);
});

it('orders assignments that start on one date by id (AC-26)', function () {
    $employee = AttendanceSeed::employee('worker');
    $shift = AttendanceSeed::shift('LA2');
    $ids = [
        AttendanceSeed::assignment($employee, $shift, ['effective_from' => '2026-01-01', 'effective_to' => '2026-01-31', 'weekdays' => [1], 'id' => '01HZZZZZZZZZZZZZZZZZZZZZZB']),
        AttendanceSeed::assignment($employee, $shift, ['effective_from' => '2026-01-01', 'effective_to' => '2026-01-31', 'weekdays' => [2], 'id' => '01HZZZZZZZZZZZZZZZZZZZZZZA']),
    ];

    expect(array_column(attListAssignments($employee)->items, 'id'))->toBe(['01HZZZZZZZZZZZZZZZZZZZZZZA', '01HZZZZZZZZZZZZZZZZZZZZZZB'])
        ->and($ids)->toHaveCount(2);
});

it('keeps the assignments whose range intersects the date window, both ends counted (AC-26)', function () {
    $w = attAssignmentsWorld();

    expect(attAssignmentStarts(attListAssignments($w['employee'], ['from' => '2026-02-28', 'to' => '2026-03-01'])))->toBe(['2026-01-01', '2026-03-01'])
        ->and(attAssignmentStarts(attListAssignments($w['employee'], ['from' => '2026-03-01', 'to' => '2026-03-01'])))->toBe(['2026-03-01'])
        ->and(attAssignmentStarts(attListAssignments($w['employee'], ['from' => '2026-10-31'])))->toBe(['2026-09-01', '2026-11-01'])
        ->and(attAssignmentStarts(attListAssignments($w['employee'], ['to' => '2026-02-28'])))->toBe(['2026-01-01'])
        ->and(attAssignmentStarts(attListAssignments($w['employee'], ['from' => '2025-01-01', 'to' => '2025-06-30'])))->toBe([]);
});

it('accepts a window of 366 days and refuses 367 as range_invalid, and a reversed one as date_order (AC-26, AC-75)', function () {
    $w = attAssignmentsWorld();

    attListAssignments($w['employee'], ['from' => '2026-01-01', 'to' => '2026-12-31']);
    attListAssignments($w['employee'], ['from' => '2028-01-01', 'to' => '2028-12-31']);

    HrRefusals::expect(HrRefusal::RangeInvalid, fn () => attListAssignments($w['employee'], ['from' => '2026-01-01', 'to' => '2027-01-02']));
    HrRefusals::expect(HrRefusal::RangeInvalid, fn () => attListAssignments($w['employee'], ['from' => '2028-01-01', 'to' => '2029-01-01']));
    HrRefusals::expect(HrRefusal::DateOrder, fn () => attListAssignments($w['employee'], ['from' => '2026-02-01', 'to' => '2026-01-31']));
    HrRefusals::expect(HrRefusal::Validation, fn () => attListAssignments($w['employee'], ['from' => '2026-02-30']));
    HrRefusals::expect(HrRefusal::Validation, fn () => attListAssignments($w['employee'], ['since' => '2026-01-01']));
});

it('pages by a keyset cursor, every assignment once and in order (AC-26)', function () {
    $w = attAssignmentsWorld();

    $first = attListAssignments($w['employee'], [], 3);
    $second = attListAssignments($w['employee'], [], 3, $first->nextCursor);

    expect(attAssignmentStarts($first))->toBe(['2026-01-01', '2026-03-01', '2026-09-01'])
        ->and($first->nextCursor)->not->toBeNull()
        ->and(attAssignmentStarts($second))->toBe(['2026-11-01'])
        ->and($second->nextCursor)->toBeNull();
});

it('refuses a page size outside 1 to 200 and a foreign, half-key or malformed cursor (AC-26, AC-75)', function () {
    $w = attAssignmentsWorld();

    foreach ([0, 201, '50'] as $size) {
        HrRefusals::expect(HrRefusal::PageSizeInvalid, fn () => attListAssignments($w['employee'], [], $size));
    }

    $valid = Cursor::encode(ListShiftAssignmentsHandler::LIST, ['2026-01-01', 'X']);

    foreach (['junk', 9, Cursor::encode(ListShiftsHandler::LIST, ['A', 'B']), Cursor::encode(ListShiftAssignmentsHandler::LIST, ['2026-01-01'])] as $cursor) {
        HrRefusals::expect(HrRefusal::CursorInvalid, fn () => attListAssignments($w['employee'], [], null, $cursor));
    }

    expect(attListAssignments($w['employee'], [], null, $valid)->items)->not->toBe([]);
});

it('refuses an unknown or soft-deleted employee as not_found and a malformed id as validation (AC-26)', function () {
    $gone = AttendanceSeed::employee('gone', ['deleted_at' => AttendanceSeed::NOW]);

    HrRefusals::expect(HrRefusal::NotFound, fn () => attListAssignments(strtoupper((string) Str::ulid())));
    HrRefusals::expect(HrRefusal::NotFound, fn () => attListAssignments($gone));
    HrRefusals::expect(HrRefusal::Validation, fn () => attListAssignments('nope'));
});

it('answers an employee with no assignment an empty page (AC-26)', function () {
    $page = attListAssignments(AttendanceSeed::employee('idle'));

    expect($page->items)->toBe([])
        ->and($page->nextCursor)->toBeNull();
});
