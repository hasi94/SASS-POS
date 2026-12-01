<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Features\GetAttendanceDay\GetAttendanceDay;
use Flexipos\Hr\Attendance\Features\GetAttendanceDay\GetAttendanceDayHandler;
use Flexipos\Hr\Attendance\Features\ListAttendanceDays\ListAttendanceDays;
use Flexipos\Hr\Attendance\Features\ListAttendanceDays\ListAttendanceDaysHandler;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Support\Page;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceDayWorld as World;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-045 plan step 10 - the day reads carry the leave (AC-44, AC-24)
|--------------------------------------------------------------------------
|
| The list and the detail return the link and the two quantities with the day;
| the status filter accepts on_leave and still refuses a value outside the five;
| the needs_review filter works on the effective flag, so a stored
| worked_on_leave flag is found by true and excluded by false; the detail's
| `final` follows the boundary of AC-24. The clock stands at Tuesday 2026-03-10
| 03:00Z, so a date is final only up to 2026-03-08.
|
| The roster is S1, Monday to Friday, with no scheduled break. 2026-03-02 is a
| Monday. Leave is by fixture: approved requests with their counted dates.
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
function alrdList(?string $actor, array $filters = []): Page
{
    return app(ListAttendanceDaysHandler::class)->handle(new ListAttendanceDays($filters, null, null, $actor));
}

/**
 * A rostered worker and the week of the 2nd, with leave in the shapes AC-44 reads: a paid whole day (Monday), an unpaid
 * morning half (Tuesday), a whole day worked on (Wednesday), a Thursday with nothing, and a leave day on a later date.
 *
 * @return array{w: array<string, string>, employee: string, ids: array<string, string>}
 */
function alrdWeek(): array
{
    $w = World::make();
    $employee = AttendanceSeed::employee('alrd-worker');
    $shift = AttendanceSeed::shift('ALRD', ['break_minutes' => 0]);
    AttendanceSeed::assignment($employee, $shift, ['weekdays' => [1, 2, 3, 4, 5]]);

    $paid = LeaveSeed::type('ALRDP');
    $unpaid = LeaveSeed::type('ALRDU', ['is_paid' => false]);
    $ids = [];

    foreach ([
        'whole' => ['2026-03-02', $paid, 'days' => '1.0000', 'quantity' => '1.0000', 'period' => null],
        'half' => ['2026-03-03', $unpaid, 'days' => '0.5000', 'quantity' => '0.5000', 'period' => 'morning'],
        'worked' => ['2026-03-04', $paid, 'days' => '1.0000', 'quantity' => '1.0000', 'period' => null],
        'future' => ['2026-03-20', $paid, 'days' => '1.0000', 'quantity' => '1.0000', 'period' => null],
    ] as $name => $spec) {
        $ids[$name] = LeaveSeed::request($employee, $spec[1], $w['branch'], [
            'status' => 'approved', 'from_date' => $spec[0], 'to_date' => $spec[0], 'days' => $spec['days'],
            'is_half_day' => $spec['period'] !== null, 'half_day_period' => $spec['period'],
        ]);
        LeaveSeed::requestDay($ids[$name], $employee, $spec[0], ['quantity' => $spec['quantity']]);
    }

    World::session($employee, $w['branch'], '2026-03-04', '09:00', '17:00');
    World::rebuild('2026-03-02', '2026-03-20', $w['rebuilder'], ['employee_id' => $employee]);

    return ['w' => $w, 'employee' => $employee, 'ids' => $ids];
}

it('returns the link and the two quantities with each day in the list and in the detail (AC-44)', function () {
    ['w' => $w, 'employee' => $employee, 'ids' => $ids] = alrdWeek();

    $items = [];

    foreach (alrdList($w['viewer'], ['employee_id' => $employee])->items as $item) {
        $items[$item['business_date']] = $item;
    }

    // Liveness: the week has its days, so the per-day comparison below is over something.
    expect(array_keys($items))->toBe(['2026-03-02', '2026-03-03', '2026-03-04', '2026-03-05', '2026-03-06', '2026-03-20']);

    $of = static fn (array $item): array => [$item['status'], $item['leave_request_id'], $item['leave_paid_quantity'], $item['leave_unpaid_quantity']];

    expect($of($items['2026-03-02']))->toBe(['on_leave', $ids['whole'], '1.0000', '0.0000'])
        ->and($of($items['2026-03-03']))->toBe(['on_leave', $ids['half'], '0.0000', '0.5000'])
        ->and($of($items['2026-03-04']))->toBe(['on_leave', $ids['worked'], '1.0000', '0.0000'])
        ->and($of($items['2026-03-05']))->toBe(['absent', null, '0.0000', '0.0000']);

    // The detail returns the same fields as the list for the same day.
    $get = static fn (string $id): array => app(GetAttendanceDayHandler::class)->handle(new GetAttendanceDay($id, $w['viewer']));
    $detail = $get($items['2026-03-03']['id']);

    expect($of($detail))->toBe($of($items['2026-03-03']))
        ->and(array_slice(array_keys($items['2026-03-02']), -3))->toBe(['leave_request_id', 'leave_paid_quantity', 'leave_unpaid_quantity']);
});

it('filters by status on_leave and refuses a value outside the five (AC-44)', function () {
    ['w' => $w, 'employee' => $employee] = alrdWeek();

    $dates = array_column(alrdList($w['viewer'], ['employee_id' => $employee, 'status' => 'on_leave'])->items, 'business_date');
    $absent = array_column(alrdList($w['viewer'], ['employee_id' => $employee, 'status' => 'absent'])->items, 'business_date');

    // The status order of AC-16: the three leave days and the future one are on leave; the Thursday and Friday are absent.
    expect($dates)->toBe(['2026-03-02', '2026-03-03', '2026-03-04', '2026-03-20'])
        ->and($absent)->toBe(['2026-03-05', '2026-03-06']);

    foreach (['holiday', 'weekend', 'no_pay', 'leave', 'On_Leave', ''] as $value) {
        HrRefusals::expect(HrRefusal::Validation, fn () => alrdList($w['viewer'], ['status' => $value]));
    }
});

it('finds a stored worked_on_leave flag by needs_review true and excludes it by false (AC-44)', function () {
    ['w' => $w, 'employee' => $employee] = alrdWeek();

    $flagged = array_column(alrdList($w['viewer'], ['employee_id' => $employee, 'needs_review' => true])->items, 'business_date');
    $clear = array_column(alrdList($w['viewer'], ['employee_id' => $employee, 'needs_review' => false])->items, 'business_date');

    expect($flagged)->toBe(['2026-03-04'])
        ->and($clear)->toBe(['2026-03-02', '2026-03-03', '2026-03-05', '2026-03-06', '2026-03-20'])
        ->and(alrdList($w['viewer'], ['employee_id' => $employee, 'needs_review' => true])->items[0]['review_reason'])->toBe('worked_on_leave');
});

it('says a leave day is final only once its date is over in every timezone: the future leave day is not (AC-24, AC-44)', function () {
    ['w' => $w, 'employee' => $employee] = alrdWeek();

    $get = static fn (string $date): array => (static function (string $date) use ($w, $employee): array {
        $items = alrdList($w['viewer'], ['employee_id' => $employee, 'from' => $date, 'to' => $date])->items;

        return app(GetAttendanceDayHandler::class)->handle(new GetAttendanceDay($items[0]['id'], $w['viewer']));
    })($date);

    // On 2026-03-10 the 2nd is final (the 8th is the last that is), the 20th is not, and both are on leave.
    expect($get('2026-03-02')['final'])->toBeTrue()
        ->and($get('2026-03-02')['status'])->toBe('on_leave')
        ->and($get('2026-03-20')['final'])->toBeFalse()
        ->and($get('2026-03-20')['status'])->toBe('on_leave');
});
