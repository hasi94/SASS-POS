<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features\ListAttendanceDays;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Features\ListAttendanceDays\ListAttendanceDays;
use Flexipos\Hr\Attendance\Features\ListAttendanceDays\ListAttendanceDaysHandler;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Support\Cursor;
use Flexipos\Hr\Support\Page;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceDayWorld as World;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 17 - ListAttendanceDays and GetAttendanceDay (AC-60, AC-66,
| AC-68, AC-75, D-52)
|--------------------------------------------------------------------------
|
| The clock stands at Tuesday 2026-03-10 03:00Z: a date is over in every
| timezone, and so final, only up to 2026-03-08.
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
function attListDays(?string $actor, array $filters = [], mixed $size = null, mixed $cursor = null): Page
{
    return app(ListAttendanceDaysHandler::class)->handle(new ListAttendanceDays($filters, $size, $cursor, $actor));
}

it('lists the stored days by date then employee, each with every field and the two flags (AC-66)', function () {
    $w = World::make();
    $other = AttendanceSeed::employee('other');
    $shift = AttendanceSeed::shift('S1');
    $first = AttendanceSeed::day($w['employee'], '2026-03-02', [
        'shift_id' => $shift, 'first_in' => '2026-03-02 03:30:00.000', 'last_out' => '2026-03-02 11:30:00.000', 'worked_minutes' => 480, 'break_minutes' => 30,
        'late_minutes' => 3, 'early_leave_minutes' => 4, 'overtime_minutes' => 5, 'status' => 'late',
    ]);
    AttendanceSeed::day($other, '2026-03-02');
    AttendanceSeed::day($w['employee'], '2026-03-03');

    $page = attListDays($w['viewer']);

    $ids = [$w['employee'], $other];
    sort($ids, SORT_STRING);

    expect(array_map(static fn (array $item): string => $item['business_date'].' '.$item['employee_id'], $page->items))->toBe([
        '2026-03-02 '.$ids[0], '2026-03-02 '.$ids[1], '2026-03-03 '.$w['employee'],
    ])
        ->and($page->nextCursor)->toBeNull();

    $item = array_values(array_filter($page->items, static fn (array $row): bool => $row['id'] === $first))[0];

    expect($item)->toBe([
        'id' => $first, 'employee_id' => $w['employee'], 'business_date' => '2026-03-02', 'shift_id' => $shift,
        'first_in' => '2026-03-02T03:30:00.000Z', 'last_out' => '2026-03-02T11:30:00.000Z',
        'worked_minutes' => 480, 'break_minutes' => 30, 'late_minutes' => 3, 'early_leave_minutes' => 4, 'overtime_minutes' => 5,
        'status' => 'late', 'needs_review' => false, 'review_reason' => null, 'is_locked' => false, 'locked_at' => null, 'locked_ref' => null,
        'recalculated_at' => AttendanceSeed::NOW, 'final' => true,
        'leave_request_id' => null, 'leave_paid_quantity' => '0.0000', 'leave_unpaid_quantity' => '0.0000',
    ]);
});

it('says a day is final only when its date is over in every timezone: the UTC date minus two days (AC-68)', function () {
    $w = World::make();

    foreach (['2026-03-07', '2026-03-08', '2026-03-09', '2026-03-10'] as $date) {
        AttendanceSeed::day($w['employee'], $date);
    }

    $final = array_column(attListDays($w['viewer'])->items, 'final', 'business_date');

    expect($final)->toBe(['2026-03-07' => true, '2026-03-08' => true, '2026-03-09' => false, '2026-03-10' => false]);
});

it('does not call a day final while a live open session that is not stale sits on its date, and calls a stale one review-worthy but final (AC-60, AC-68, D-52)', function () {
    $w = World::make();
    $late = AttendanceSeed::employee('night-worker');
    $stale = AttendanceSeed::employee('forgetful');

    // The session limit of 48 hours: a clock-in on Sunday evening is still live on Tuesday morning.
    AttendanceSeed::setting('company', null, 'hr.attendance.max_session_hours', 48);
    AttendanceSeed::punch($late, $w['branch'], 'clock_in', '2026-03-08T17:30:00Z', '2026-03-08');
    AttendanceSeed::day($late, '2026-03-08', ['first_in' => '2026-03-08 17:30:00.000']);
    // Seven days ago: far past 48 hours.
    AttendanceSeed::punch($stale, $w['branch'], 'clock_in', '2026-03-05T04:00:00Z', '2026-03-05');
    AttendanceSeed::day($stale, '2026-03-05', ['first_in' => '2026-03-05 04:00:00.000']);

    $items = array_column(attListDays($w['viewer'])->items, null, 'employee_id');

    expect($items[$late]['final'])->toBeFalse()
        ->and($items[$late]['needs_review'])->toBeFalse()
        ->and($items[$stale]['final'])->toBeTrue()
        ->and($items[$stale]['needs_review'])->toBeTrue();
});

it('filters on the flag as the clock stands, so a stale open session shows and is found by needs_review (AC-66, D-52)', function () {
    $w = World::make();
    $stale = AttendanceSeed::employee('forgetful');
    $fine = AttendanceSeed::employee('tidy');

    AttendanceSeed::punch($stale, $w['branch'], 'clock_in', '2026-03-05T04:00:00Z', '2026-03-05');
    $flagged = AttendanceSeed::day($stale, '2026-03-05', ['first_in' => '2026-03-05 04:00:00.000']);
    $stored = AttendanceSeed::day($fine, '2026-03-05', ['needs_review' => true, 'review_reason' => 'missed_clock_out']);
    $clean = AttendanceSeed::day($fine, '2026-03-04');

    $ids = static fn (array $filters): array => array_column(attListDays($w['viewer'], $filters)->items, 'id');

    expect($ids(['needs_review' => true]))->toEqualCanonicalizing([$flagged, $stored])
        ->and($ids(['needs_review' => false]))->toBe([$clean]);
});

it('filters by employee, status and the date window (AC-66)', function () {
    $w = World::make();
    $other = AttendanceSeed::employee('other');
    $a = AttendanceSeed::day($w['employee'], '2026-03-02', ['status' => 'present']);
    $b = AttendanceSeed::day($w['employee'], '2026-03-03', ['status' => 'late']);
    $c = AttendanceSeed::day($other, '2026-03-03', ['status' => 'late']);
    $ids = static fn (array $filters): array => array_column(attListDays($w['viewer'], $filters)->items, 'id');

    expect($ids(['employee_id' => $w['employee']]))->toBe([$a, $b])
        ->and($ids(['status' => 'late']))->toEqualCanonicalizing([$b, $c])
        ->and($ids(['from' => '2026-03-03', 'to' => '2026-03-03', 'employee_id' => $other]))->toBe([$c])
        ->and($ids(['to' => '2026-03-02']))->toBe([$a])
        ->and($ids(['status' => 'half_day']))->toBe([]);
});

it('pages by a keyset cursor, every day once, also under the needs_review filter (AC-66, AC-75)', function () {
    $w = World::make();
    $other = AttendanceSeed::employee('other');
    $expected = [];

    foreach (['2026-03-02', '2026-03-03', '2026-03-04'] as $date) {
        $expected[] = AttendanceSeed::day($w['employee'], $date, ['needs_review' => $date !== '2026-03-03']);
        $expected[] = AttendanceSeed::day($other, $date, ['needs_review' => $date !== '2026-03-03']);
    }

    $walk = static function (array $filters) use ($w): array {
        $seen = [];
        $cursor = null;

        do {
            $page = attListDays($w['viewer'], $filters, 2, $cursor);
            $seen = [...$seen, ...array_column($page->items, 'id')];
            $cursor = $page->nextCursor;
        } while ($cursor !== null);

        return $seen;
    };

    expect($walk([]))->toEqualCanonicalizing($expected)
        ->and(count($walk([])))->toBe(6)
        ->and(count($walk(['needs_review' => true])))->toBe(4)
        ->and(count($walk(['needs_review' => false])))->toBe(2);
});

it('refuses a bad filter, a page size outside 1 to 200, a window over 366 days, a reversed one and a bad cursor (AC-75)', function () {
    $w = World::make();
    $list = fn (array $filters = [], mixed $size = null, mixed $cursor = null) => fn () => attListDays($w['viewer'], $filters, $size, $cursor);

    HrRefusals::expect(HrRefusal::Validation, $list(['nope' => 1]));
    HrRefusals::expect(HrRefusal::Validation, $list(['status' => 'holiday']));
    HrRefusals::expect(HrRefusal::Validation, $list(['needs_review' => 'yes']));
    HrRefusals::expect(HrRefusal::Validation, $list(['employee_id' => 'x']));
    HrRefusals::expect(HrRefusal::PageSizeInvalid, $list([], 0));
    HrRefusals::expect(HrRefusal::PageSizeInvalid, $list([], 201));
    HrRefusals::expect(HrRefusal::RangeInvalid, $list(['from' => '2026-01-01', 'to' => '2027-01-02']));
    HrRefusals::expect(HrRefusal::DateOrder, $list(['from' => '2026-03-05', 'to' => '2026-03-04']));
    HrRefusals::expect(HrRefusal::CursorInvalid, $list([], null, 'not-a-cursor'));
    HrRefusals::expect(HrRefusal::CursorInvalid, $list([], null, Cursor::encode('shifts', ['a', 'b'])));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => attListDays(null));
});
