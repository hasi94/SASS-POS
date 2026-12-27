<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features\ListOpenSessions;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Features\ListOpenSessions\ListOpenSessions;
use Flexipos\Hr\Attendance\Features\ListOpenSessions\ListOpenSessionsHandler;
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
| T-041 plan step 15 - ListOpenSessions, the missed clock-out report (AC-53,
| AC-75)
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');
    // Monday 2026-03-02, 03:30Z.
    AttendanceSeed::fixClock('2026-03-02 03:30:00.000');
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
function attListOpen(array $filters = [], mixed $size = null, mixed $cursor = null, ?string $actor = null): Page
{
    return app(ListOpenSessionsHandler::class)->handle(
        new ListOpenSessions($filters, $size, $cursor, $actor ?? AttendanceSeed::actor('lister'.uniqid(), [AttendancePermissions::ATTENDANCE_VIEW])),
    );
}

/**
 * @return list<string>
 */
function attOpenEmployees(Page $page): array
{
    return array_map(static fn (array $item): string => $item['employee_id'], $page->items);
}

it('lists each employee with an open session, ordered by when it began then by employee, with the AC-53 fields (AC-53)', function () {
    $branch = AttendanceSeed::branch();
    $late = AttendanceSeed::employee('late');
    $early = AttendanceSeed::employee('early');
    $closed = AttendanceSeed::employee('closed');
    $voided = AttendanceSeed::employee('voided');

    AttendanceSeed::punch($late, $branch, 'clock_in', '2026-03-02T03:00:00Z', '2026-03-02');
    AttendanceSeed::punch($early, $branch, 'clock_in', '2026-03-02T01:00:00Z', '2026-03-02');
    AttendanceSeed::punch($closed, $branch, 'clock_in', '2026-03-02T00:00:00Z', '2026-03-02');
    AttendanceSeed::punch($closed, $branch, 'clock_out', '2026-03-02T02:00:00Z', '2026-03-02');
    $voidedIn = AttendanceSeed::punch($voided, $branch, 'clock_in', '2026-03-02T00:30:00Z', '2026-03-02');
    AttendanceSeed::void($voidedIn, AttendanceSeed::correction($voided, $branch, $voided, '2026-03-02'), $voided);

    $page = attListOpen();

    expect(attOpenEmployees($page))->toBe([$early, $late])
        ->and($page->items[0])->toBe(['employee_id' => $early, 'branch_id' => $branch, 'since' => '2026-03-02T01:00:00.000Z', 'stale' => false, 'business_date' => '2026-03-02']);
});

it('ties on one instant are ordered by employee id (AC-53)', function () {
    $branch = AttendanceSeed::branch();
    $a = AttendanceSeed::employee('a');
    $b = AttendanceSeed::employee('b');

    // Stored in the opposite order to the ids.
    AttendanceSeed::punch($b, $branch, 'clock_in', '2026-03-02T01:00:00Z', '2026-03-02');
    AttendanceSeed::punch($a, $branch, 'clock_in', '2026-03-02T01:00:00Z', '2026-03-02');

    $expected = [$a, $b];
    sort($expected, SORT_STRING);

    expect(attOpenEmployees(attListOpen()))->toBe($expected);
});

it('drops a session when a clock-out, a system close included, follows it, and brings it back when that is voided (AC-53)', function () {
    $branch = AttendanceSeed::branch();
    $employee = AttendanceSeed::employee('worker');
    AttendanceSeed::punch($employee, $branch, 'clock_in', '2026-03-01T01:00:00Z', '2026-03-01');
    $close = AttendanceSeed::punch($employee, $branch, 'clock_out', '2026-03-01T01:00:00Z', '2026-03-01', ['source' => 'system', 'note' => 'missed_clock_out']);

    expect(attListOpen()->items)->toBe([]);

    AttendanceSeed::void($close, AttendanceSeed::correction($employee, $branch, $employee, '2026-03-01'), $employee);

    $page = attListOpen();

    expect(attOpenEmployees($page))->toBe([$employee])
        ->and($page->items[0]['stale'])->toBeTrue();
});

it('flags a session stale strictly past the limit now, and stale_only keeps only those (AC-53, AC-36)', function () {
    $branch = AttendanceSeed::branch();
    $fresh = AttendanceSeed::employee('fresh');
    $edge = AttendanceSeed::employee('edge');
    $old = AttendanceSeed::employee('old');

    AttendanceSeed::punch($fresh, $branch, 'clock_in', '2026-03-02T01:00:00Z', '2026-03-02');
    // Exactly sixteen hours before now: not stale.
    AttendanceSeed::punch($edge, $branch, 'clock_in', '2026-03-01T11:30:00Z', '2026-03-01');
    // One millisecond over.
    AttendanceSeed::punch($old, $branch, 'clock_in', '2026-03-01T11:29:59.999Z', '2026-03-01');

    $all = array_column(attListOpen()->items, 'stale', 'employee_id');

    expect($all)->toBe([$old => true, $edge => false, $fresh => false])
        ->and(attOpenEmployees(attListOpen(['stale_only' => true])))->toBe([$old])
        ->and(attOpenEmployees(attListOpen(['stale_only' => false])))->toBe([$old, $edge, $fresh]);
});

it('filters by branch (AC-53)', function () {
    $x = AttendanceSeed::branch();
    $y = AttendanceSeed::branch();
    $atX = AttendanceSeed::employee('x');
    $atY = AttendanceSeed::employee('y');
    AttendanceSeed::punch($atX, $x, 'clock_in', '2026-03-02T01:00:00Z', '2026-03-02');
    AttendanceSeed::punch($atY, $y, 'clock_in', '2026-03-02T02:00:00Z', '2026-03-02');

    expect(attOpenEmployees(attListOpen(['branch_id' => strtolower($y)])))->toBe([$atY])
        ->and(attOpenEmployees(attListOpen(['branch_id' => $x])))->toBe([$atX]);
});

it('pages by a keyset cursor, also under stale_only, every session once and in order (AC-53)', function () {
    $branch = AttendanceSeed::branch();
    $ids = [];

    foreach (range(1, 5) as $n) {
        $ids[$n] = AttendanceSeed::employee('e'.$n);
        // Odd ones are stale, even ones are fresh; the since order is the number.
        AttendanceSeed::punch($ids[$n], $branch, 'clock_in', $n % 2 === 1 ? '2026-02-2'.$n.'T01:00:00Z' : '2026-03-02T0'.$n.':00:00Z', $n % 2 === 1 ? '2026-02-2'.$n : '2026-03-02');
    }

    $first = attListOpen([], 2);
    $second = attListOpen([], 2, $first->nextCursor);
    $third = attListOpen([], 2, $second->nextCursor);

    expect(attOpenEmployees($first))->toBe([$ids[1], $ids[3]])
        ->and(attOpenEmployees($second))->toBe([$ids[5], $ids[2]])
        ->and(attOpenEmployees($third))->toBe([$ids[4]])
        ->and($third->nextCursor)->toBeNull();

    $stale1 = attListOpen(['stale_only' => true], 2);
    $stale2 = attListOpen(['stale_only' => true], 2, $stale1->nextCursor);

    expect(attOpenEmployees($stale1))->toBe([$ids[1], $ids[3]])
        ->and($stale1->nextCursor)->not->toBeNull()
        ->and(attOpenEmployees($stale2))->toBe([$ids[5]])
        ->and($stale2->nextCursor)->toBeNull();
});

it('pages across a tie on the instant: the cursor sits between two sessions that began together, and the second is not skipped (AC-53)', function () {
    $branch = AttendanceSeed::branch();
    $together = [AttendanceSeed::employee('tie-a'), AttendanceSeed::employee('tie-b'), AttendanceSeed::employee('tie-c')];
    $later = AttendanceSeed::employee('later');
    sort($together, SORT_STRING);

    foreach ($together as $employee) {
        AttendanceSeed::punch($employee, $branch, 'clock_in', '2026-03-02T01:00:00Z', '2026-03-02');
    }

    AttendanceSeed::punch($later, $branch, 'clock_in', '2026-03-02T02:00:00Z', '2026-03-02');

    // A page of one: every cursor but the last lands inside the tie.
    $seen = [];
    $cursor = null;

    do {
        $page = attListOpen([], 1, $cursor);
        $seen = [...$seen, ...attOpenEmployees($page)];
        $cursor = $page->nextCursor;
    } while ($cursor !== null);

    expect($seen)->toBe([...$together, $later]);
});

it('refuses a bad filter, a page size outside 1 to 200 and a foreign or half-key cursor (AC-53, AC-75)', function () {
    foreach ([['stale_only' => 'yes'], ['branch_id' => 'nope'], ['colour' => 'red']] as $filters) {
        HrRefusals::expect(HrRefusal::Validation, fn () => attListOpen($filters));
    }

    foreach ([0, 201, '50'] as $size) {
        HrRefusals::expect(HrRefusal::PageSizeInvalid, fn () => attListOpen([], $size));
    }

    foreach (['junk', Cursor::encode(ListShiftsHandler::LIST, ['A', 'B']), Cursor::encode(ListOpenSessionsHandler::LIST, ['2026-03-02 01:00:00.000'])] as $cursor) {
        HrRefusals::expect(HrRefusal::CursorInvalid, fn () => attListOpen([], null, $cursor));
    }
});

it('answers an empty report with an empty page (AC-53)', function () {
    $page = attListOpen();

    expect($page->items)->toBe([])
        ->and($page->nextCursor)->toBeNull();
});
