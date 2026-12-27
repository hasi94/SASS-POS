<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features\ListOvertimeRecords;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Features\ListOvertimeRecords\ListOvertimeRecords;
use Flexipos\Hr\Attendance\Features\ListOvertimeRecords\ListOvertimeRecordsHandler;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Support\Cursor;
use Flexipos\Hr\Support\Page;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceDayWorld as World;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 18 - ListOvertimeRecords and GetOvertimeRecord (AC-66, AC-75)
|--------------------------------------------------------------------------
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
 * @param  array<array-key, mixed>  $filters
 */
function attListOvertime(?string $actor, array $filters = [], mixed $size = null, mixed $cursor = null): Page
{
    return app(ListOvertimeRecordsHandler::class)->handle(new ListOvertimeRecords($filters, $size, $cursor, $actor));
}

/**
 * Four records: the worker's on three dates at the branch (one rejected), and a stranger's at the other branch.
 *
 * @param  array<string, string>  $w
 * @return array{a: string, b: string, c: string, d: string, stranger: string}
 */
function attOvertimeRecords(array $w): array
{
    $stranger = AttendanceSeed::employee('stranger');
    $make = static function (string $employee, string $date, string $branch, array $overrides = []): string {
        $day = AttendanceSeed::day($employee, $date);

        return AttendanceSeed::overtime($employee, $date, $day, $branch, $overrides);
    };

    return [
        'a' => $make($w['employee'], '2026-03-02', $w['branch'], ['id' => '01HZ000000000000000000000A']),
        'b' => $make($w['employee'], '2026-03-03', $w['branch'], ['status' => 'rejected', 'rejected_by' => $w['manager'], 'rejected_at' => AttendanceSeed::NOW, 'decision_note' => 'No.']),
        'c' => $make($w['employee'], '2026-03-04', $w['branch'], ['status' => 'approved', 'approved_by' => $w['manager'], 'approved_at' => AttendanceSeed::NOW, 'rate_multiplier' => '2.0000']),
        'd' => $make($stranger, '2026-03-03', $w['other'], ['id' => '01HZ000000000000000000000B']),
        'stranger' => $stranger,
    ];
}

it('lists the records by business date then id, with every field (AC-66)', function () {
    $w = World::make();
    $r = attOvertimeRecords($w);

    $page = attListOvertime($w['viewer']);

    expect(array_column($page->items, 'id'))->toBe([$r['a'], $r['d'], $r['b'], $r['c']])
        ->and($page->nextCursor)->toBeNull()
        ->and($page->items[0])->toMatchArray([
            'id' => $r['a'], 'employee_id' => $w['employee'], 'business_date' => '2026-03-02', 'branch_id' => $w['branch'], 'minutes' => 90,
            'rate_multiplier' => '1.5000', 'type' => 'normal', 'status' => 'pending', 'approved_by' => null, 'rejected_by' => null, 'decision_note' => null,
        ])
        ->and($page->items[3])->toMatchArray(['status' => 'approved', 'approved_by' => $w['manager'], 'rate_multiplier' => '2.0000'])
        ->and($page->items[2])->toMatchArray(['status' => 'rejected', 'rejected_by' => $w['manager'], 'decision_note' => 'No.']);
});

it('filters by employee, branch, status and the date window (AC-66)', function () {
    $w = World::make();
    $r = attOvertimeRecords($w);
    $ids = static fn (array $filters): array => array_column(attListOvertime($w['viewer'], $filters)->items, 'id');

    expect($ids(['employee_id' => $w['employee']]))->toBe([$r['a'], $r['b'], $r['c']])
        ->and($ids(['branch_id' => $w['other']]))->toBe([$r['d']])
        ->and($ids(['status' => 'rejected']))->toBe([$r['b']])
        ->and($ids(['from' => '2026-03-04']))->toBe([$r['c']])
        ->and($ids(['from' => '2026-03-03', 'to' => '2026-03-03']))->toBe([$r['d'], $r['b']])
        ->and($ids(['status' => 'cancelled']))->toBe([]);
});

it('pages by a keyset cursor, every record once and in order, and breaks a tie on the date by id (AC-66, AC-75)', function () {
    $w = World::make();
    $r = attOvertimeRecords($w);

    $seen = [];
    $cursor = null;

    do {
        $page = attListOvertime($w['viewer'], [], 1, $cursor);
        $seen = [...$seen, ...array_column($page->items, 'id')];
        $cursor = $page->nextCursor;
    } while ($cursor !== null);

    expect($seen)->toBe([$r['a'], $r['d'], $r['b'], $r['c']]);
});

it('refuses a bad filter, a page size outside 1 to 200, a window over 366 days, a reversed one and a bad cursor (AC-75)', function () {
    $w = World::make();
    $list = fn (array $filters = [], mixed $size = null, mixed $cursor = null) => fn () => attListOvertime($w['viewer'], $filters, $size, $cursor);

    HrRefusals::expect(HrRefusal::Validation, $list(['nope' => 1]));
    HrRefusals::expect(HrRefusal::Validation, $list(['status' => 'paid']));
    HrRefusals::expect(HrRefusal::Validation, $list(['branch_id' => 'x']));
    HrRefusals::expect(HrRefusal::PageSizeInvalid, $list([], 0));
    HrRefusals::expect(HrRefusal::PageSizeInvalid, $list([], 201));
    HrRefusals::expect(HrRefusal::RangeInvalid, $list(['from' => '2026-01-01', 'to' => '2027-01-02']));
    HrRefusals::expect(HrRefusal::DateOrder, $list(['from' => '2026-03-05', 'to' => '2026-03-04']));
    HrRefusals::expect(HrRefusal::CursorInvalid, $list([], null, 'not-a-cursor'));
    HrRefusals::expect(HrRefusal::CursorInvalid, $list([], null, Cursor::encode('corrections', ['a', 'b'])));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => attListOvertime($w['manager']));
});
