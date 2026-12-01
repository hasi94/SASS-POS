<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features\ListCorrections;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Features\ListCorrections\ListCorrections;
use Flexipos\Hr\Attendance\Features\ListCorrections\ListCorrectionsHandler;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Support\Cursor;
use Flexipos\Hr\Support\Page;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceCorrectionWorld as World;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 16 - ListCorrections and GetCorrection (AC-54, AC-75)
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
function attListCorrections(string $actor, array $filters = [], mixed $size = null, mixed $cursor = null): Page
{
    return app(ListCorrectionsHandler::class)->handle(new ListCorrections($filters, $size, $cursor, $actor));
}

/**
 * Three corrections for the subject at the branch requested at 1 s, 2 s and 3 s past the clock, and a fourth for another employee at the other branch.
 *
 * @param  array<string, string>  $w
 * @return array{first: string, second: string, third: string, elsewhere: string}
 */
function attCorrectionsInOrder(array $w): array
{
    $stranger = AttendanceSeed::employee('stranger');
    $change = [['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02T03:30:00Z']];

    return [
        'first' => World::pending($w, $change, ['requested_at' => '2026-03-04 03:30:01.000', 'id' => '01HZ000000000000000000000A']),
        'second' => World::pending($w, $change, ['requested_at' => '2026-03-04 03:30:02.000', 'status' => 'approved', 'business_date' => '2026-03-03']),
        'third' => World::pending($w, $change, ['requested_at' => '2026-03-04 03:30:03.000', 'status' => 'rejected']),
        'elsewhere' => AttendanceSeed::correction($stranger, $w['other'], $w['rival'], '2026-03-01', ['requested_at' => '2026-03-04 03:30:00.000', 'changes' => $change]),
    ];
}

it('lists corrections by when they were requested then id, with every field and the items as stored (AC-54)', function () {
    $w = World::make();
    $c = attCorrectionsInOrder($w);

    $page = attListCorrections($w['viewer']);

    expect(array_column($page->items, 'id'))->toBe([$c['elsewhere'], $c['first'], $c['second'], $c['third']])
        ->and($page->nextCursor)->toBeNull()
        ->and($page->items[1])->toBe([
            'id' => $c['first'],
            'employee_id' => $w['employee'],
            'branch_id' => $w['branch'],
            'business_date' => World::DATE,
            'reason' => 'A fixture correction.',
            'changes' => [['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02T03:30:00Z']],
            'status' => 'pending',
            'requested_by' => $w['requester'],
            'requested_at' => '2026-03-04 03:30:01.000',
            'decided_by' => null,
            'decided_at' => null,
            'decision_note' => null,
            'created_at' => AttendanceSeed::NOW,
            'updated_at' => AttendanceSeed::NOW,
        ]);
});

it('filters by employee, branch, status and the business date window (AC-54)', function () {
    $w = World::make();
    $c = attCorrectionsInOrder($w);
    $ids = static fn (array $filters): array => array_column(attListCorrections($w['viewer'], $filters)->items, 'id');

    expect($ids(['employee_id' => $w['employee']]))->toBe([$c['first'], $c['second'], $c['third']])
        ->and($ids(['branch_id' => $w['other']]))->toBe([$c['elsewhere']])
        ->and($ids(['status' => 'approved']))->toBe([$c['second']])
        ->and($ids(['from' => '2026-03-03']))->toBe([$c['second']])
        ->and($ids(['from' => '2026-03-02', 'to' => '2026-03-02']))->toBe([$c['first'], $c['third']])
        ->and($ids(['to' => '2026-03-01']))->toBe([$c['elsewhere']])
        ->and($ids(['status' => 'cancelled']))->toBe([]);
});

it('pages by a keyset cursor, every correction once and in order (AC-54, AC-75)', function () {
    $w = World::make();
    $c = attCorrectionsInOrder($w);

    $seen = [];
    $cursor = null;

    do {
        $page = attListCorrections($w['viewer'], [], 1, $cursor);
        $seen = [...$seen, ...array_column($page->items, 'id')];
        $cursor = $page->nextCursor;
    } while ($cursor !== null);

    expect($seen)->toBe([$c['elsewhere'], $c['first'], $c['second'], $c['third']]);
});

it('breaks a tie on the request time by id (AC-54)', function () {
    $w = World::make();
    $change = [['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02T03:30:00Z']];
    $low = World::pending($w, $change, ['id' => '01HZ000000000000000000000B']);
    $high = World::pending($w, $change, ['id' => '01HZ000000000000000000000C']);

    expect(array_column(attListCorrections($w['viewer'])->items, 'id'))->toBe([$low, $high]);
});

it('refuses a bad filter, a page size outside 1 to 200, a window over 366 days, a reversed one and a bad cursor (AC-75)', function () {
    $w = World::make();
    $list = fn (array $filters = [], mixed $size = null, mixed $cursor = null) => fn () => attListCorrections($w['viewer'], $filters, $size, $cursor);

    HrRefusals::expect(HrRefusal::Validation, $list(['nope' => 1]));
    HrRefusals::expect(HrRefusal::Validation, $list(['status' => 'done']));
    HrRefusals::expect(HrRefusal::Validation, $list(['employee_id' => 'x']));
    HrRefusals::expect(HrRefusal::PageSizeInvalid, $list([], 0));
    HrRefusals::expect(HrRefusal::PageSizeInvalid, $list([], 201));
    HrRefusals::expect(HrRefusal::PageSizeInvalid, $list([], '50'));
    HrRefusals::expect(HrRefusal::RangeInvalid, $list(['from' => '2026-01-01', 'to' => '2027-01-02']));
    HrRefusals::expect(HrRefusal::DateOrder, $list(['from' => '2026-03-02', 'to' => '2026-03-01']));
    HrRefusals::expect(HrRefusal::CursorInvalid, $list([], null, 'not-a-cursor'));
    HrRefusals::expect(HrRefusal::CursorInvalid, $list([], null, Cursor::encode('shifts', ['a', 'b'])));
    HrRefusals::expect(HrRefusal::CursorInvalid, $list([], null, Cursor::encode('corrections', ['only-one'])));

    // 366 days are accepted and 200 per page is the ceiling.
    expect(attListCorrections($w['viewer'], ['from' => '2026-01-01', 'to' => '2027-01-01'], 200)->items)->toBe([]);
});
