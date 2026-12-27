<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features\ListShifts;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Features\ListShiftAssignments\ListShiftAssignmentsHandler;
use Flexipos\Hr\Attendance\Features\ListShifts\ListShifts;
use Flexipos\Hr\Attendance\Features\ListShifts\ListShiftsHandler;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Support\Cursor;
use Flexipos\Hr\Support\Page;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 11 - ListShifts (AC-20, AC-75)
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
function attListShifts(array $filters = [], mixed $size = null, mixed $cursor = null, ?string $actor = null): Page
{
    return app(ListShiftsHandler::class)->handle(
        new ListShifts($filters, $size, $cursor, $actor ?? AttendanceSeed::actor('lister'.uniqid(), [AttendancePermissions::SHIFTS_VIEW])),
    );
}

/**
 * @return list<string>
 */
function attShiftCodes(Page $page): array
{
    return array_map(static fn (array $item): string => $item['code'], $page->items);
}

it('lists live shifts ordered by code with the AC-20 fields, and never a deleted one', function () {
    $branch = AttendanceSeed::branch();
    AttendanceSeed::shift('C3');
    AttendanceSeed::shift('A1', ['branch_id' => $branch, 'overtime_after_minutes' => null, 'half_day_hours' => '3.5000']);
    AttendanceSeed::shift('B2', ['is_active' => false, 'start_time' => '22:00:00', 'end_time' => '06:00:00', 'crosses_midnight' => true]);
    AttendanceSeed::shift('D4', ['deleted_at' => AttendanceSeed::NOW]);

    $page = attListShifts();

    expect(attShiftCodes($page))->toBe(['A1', 'B2', 'C3'])
        ->and($page->nextCursor)->toBeNull()
        ->and(array_keys($page->items[0]))->toBe([
            'id', 'code', 'name', 'start_time', 'end_time', 'crosses_midnight', 'break_minutes', 'grace_minutes',
            'half_day_hours', 'full_day_hours', 'overtime_after_minutes', 'branch_id', 'is_active',
        ])
        ->and($page->items[0])->toMatchArray([
            'code' => 'A1', 'start_time' => '09:00', 'end_time' => '17:00', 'crosses_midnight' => false,
            'break_minutes' => 60, 'grace_minutes' => 10, 'half_day_hours' => '3.50', 'full_day_hours' => '8.00',
            'overtime_after_minutes' => null, 'branch_id' => $branch, 'is_active' => true,
        ])
        ->and($page->items[1])->toMatchArray(['code' => 'B2', 'start_time' => '22:00', 'end_time' => '06:00', 'crosses_midnight' => true, 'is_active' => false]);
});

it('filters by is_active, branch_id and a case-insensitive name contains, taking % and _ literally (AC-20)', function () {
    $branch = AttendanceSeed::branch();
    AttendanceSeed::shift('F1', ['name' => 'Front Counter', 'branch_id' => $branch]);
    AttendanceSeed::shift('F2', ['name' => 'Back counter', 'is_active' => false]);
    AttendanceSeed::shift('F3', ['name' => '100% Night_Owl']);
    AttendanceSeed::shift('F4', ['name' => '100 X NightXOwl']);

    expect(attShiftCodes(attListShifts(['is_active' => false])))->toBe(['F2'])
        ->and(attShiftCodes(attListShifts(['is_active' => true])))->toBe(['F1', 'F3', 'F4'])
        ->and(attShiftCodes(attListShifts(['branch_id' => strtolower($branch)])))->toBe(['F1'])
        ->and(attShiftCodes(attListShifts(['name' => 'COUNTER'])))->toBe(['F1', 'F2'])
        ->and(attShiftCodes(attListShifts(['name' => '0% night_o'])))->toBe(['F3'])
        ->and(attShiftCodes(attListShifts(['name' => '  front  '])))->toBe(['F1'])
        ->and(attShiftCodes(attListShifts(['is_active' => true, 'name' => 'counter'])))->toBe(['F1']);
});

it('refuses an invalid filter, naming it (AC-20)', function (array $filters) {
    HrRefusals::expect(HrRefusal::Validation, fn () => attListShifts($filters));
})->with([
    'is_active as a string' => [['is_active' => 'true']],
    'branch_id malformed' => [['branch_id' => 'nope']],
    'name too long' => [['name' => str_repeat('n', 151)]],
    'an unknown filter' => [['colour' => 'red']],
]);

it('pages by a keyset cursor, every shift once and in order (AC-20)', function () {
    foreach (['S1', 'S2', 'S3', 'S4', 'S5'] as $code) {
        AttendanceSeed::shift($code);
    }

    $first = attListShifts([], 2);
    $second = attListShifts([], 2, $first->nextCursor);
    $third = attListShifts([], 2, $second->nextCursor);

    expect(attShiftCodes($first))->toBe(['S1', 'S2'])
        ->and($first->nextCursor)->not->toBeNull()
        ->and(attShiftCodes($second))->toBe(['S3', 'S4'])
        ->and(attShiftCodes($third))->toBe(['S5'])
        ->and($third->nextCursor)->toBeNull();

    // A page that ends exactly at the last row has no next cursor.
    expect(attListShifts([], 5)->nextCursor)->toBeNull();
});

it('defaults the page size to 50 and accepts 1 and 200, refusing 0, 201, a string and a float, never clamping (AC-20, AC-75)', function () {
    foreach (range(1, 51) as $n) {
        AttendanceSeed::shift('P'.str_pad((string) $n, 2, '0', STR_PAD_LEFT));
    }

    $default = attListShifts();

    expect($default->items)->toHaveCount(50)
        ->and($default->nextCursor)->not->toBeNull()
        ->and(attListShifts([], 1)->items)->toHaveCount(1)
        ->and(attListShifts([], 200)->items)->toHaveCount(51);

    foreach ([0, 201, -1, '50', 50.0, true] as $size) {
        $refused = HrRefusals::expect(HrRefusal::PageSizeInvalid, fn () => attListShifts([], $size));

        expect($refused->field)->toBe('page_size');
    }
});

it('refuses a malformed, foreign or half-key cursor as cursor_invalid (AC-20, AC-75)', function () {
    AttendanceSeed::shift('K1');

    $foreign = Cursor::encode(ListShiftAssignmentsHandler::LIST, ['2026-01-01', 'X']);
    $half = Cursor::encode(ListShiftsHandler::LIST, ['K1']);
    $valid = Cursor::encode(ListShiftsHandler::LIST, ['K1', 'X']);

    foreach (['not a cursor', '', 7, $foreign, $half, $valid.'=', 'AAAA'] as $cursor) {
        HrRefusals::expect(HrRefusal::CursorInvalid, fn () => attListShifts([], null, $cursor), json_encode($cursor) ?: '');
    }

    // The control: a cursor of this list is accepted.
    expect(attListShifts([], null, $valid)->items)->toBe([]);
});
