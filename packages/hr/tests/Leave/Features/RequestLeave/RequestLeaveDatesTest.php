<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features\RequestLeave;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Leave\Settings\LeaveSettings;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Leave\Support\LeaveRequestWorld as World;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use LogicException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 plan step 12 - RequestLeave: the type's longest request, the year, the
| backdate window and the branch's own date (AC-32, AC-33, AC-66)
|--------------------------------------------------------------------------
|
| The fixture clock stands at 2026-11-10 09:00 UTC unless a test moves it. The
| branch's date, not the server's, decides the backdate window.
*/

uses(TestCase::class);

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');
    LeaveSeed::fixClock();
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * A calendar-day type with a very large balance for the world's employee.
 *
 * @param  array<string, string>  $w
 * @param  array<string, mixed>  $type
 */
function leaveDtCalendar(array $w, array $type = [], int $year = 2026): string
{
    $id = LeaveSeed::type('RQ-X'.uniqid(), array_merge(['counts_as' => 'calendar_day'], $type));

    World::fund($w['employee'], $id, '900.0000', $year);

    return $id;
}

it('accepts a span equal to the type\'s longest request and refuses one day more, naming to_date (AC-32)', function () {
    $w = World::make();
    $type = leaveDtCalendar($w, ['max_consecutive_days' => 3]);

    expect(World::request($w, ['leave_type_id' => $type, 'from_date' => World::MONDAY, 'to_date' => '2026-12-09'])->days)->toBe('3.0000');

    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => World::request($w, ['leave_type_id' => $type, 'from_date' => '2026-12-14', 'to_date' => '2026-12-17']));

    expect($refused->field)->toBe('to_date');
});

it('refuses a request beyond the current UTC year plus one, naming from_date, and accepts the next year (S-1)', function () {
    $w = World::make();
    $type = leaveDtCalendar($w, [], 2027);

    expect(World::request($w, ['leave_type_id' => $type, 'from_date' => '2027-06-01', 'to_date' => '2027-06-01'])->days)->toBe('1.0000');

    $before = World::counts();
    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => World::request($w, ['leave_type_id' => $type, 'from_date' => '2028-01-03', 'to_date' => '2028-01-03']));

    expect($refused->field)->toBe('from_date')
        ->and(World::counts())->toBe($before);
});

it('accepts a request of 366 days and refuses 367, naming to_date, whatever the type says (AC-32)', function () {
    // 2028 is within the year bound only from 2027 on (S-1): the clock stands in December 2027.
    LeaveSeed::fixClock('2027-12-01 09:00:00.000');

    $w = World::make();
    $type = leaveDtCalendar($w, [], 2028);

    expect(World::request($w, ['leave_type_id' => $type, 'from_date' => '2028-01-01', 'to_date' => '2028-12-31'])->days)->toBe('366.0000');

    $other = World::make();
    $unlimited = leaveDtCalendar($other, ['max_consecutive_days' => null], 2028);

    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => World::request($other, ['leave_type_id' => $unlimited, 'from_date' => '2028-01-01', 'to_date' => '2029-01-01']));

    expect($refused->field)->toBe('to_date');
});

it('refuses a request across 31 December naming to_date, and two requests either side succeed (AC-33)', function () {
    $w = World::make();
    $type = leaveDtCalendar($w);
    leaveDtCalendar($w, [], 2027);

    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => World::request($w, ['leave_type_id' => $type, 'from_date' => '2026-12-31', 'to_date' => '2027-01-01']));

    expect($refused->field)->toBe('to_date');

    expect(World::request($w, ['leave_type_id' => $type, 'from_date' => '2026-12-31', 'to_date' => '2026-12-31'])->days)->toBe('1.0000');
});

it('records the year of from_date as the period year, and reads the balance of that year (AC-33)', function () {
    $w = World::make();
    $type = LeaveSeed::type('RQ-Y'.uniqid(), ['counts_as' => 'calendar_day']);
    World::fund($w['employee'], $type, '5.0000', 2027);

    $result = World::request($w, ['leave_type_id' => $type, 'from_date' => '2027-02-01', 'to_date' => '2027-02-02']);

    expect(World::onlyRequest()['period_year'])->toBe(2027)
        ->and($result->days)->toBe('2.0000')
        ->and(World::figures($w['employee'], $type, 2027)['pending'])->toBe(2.0);
});

it('accepts a request starting today and refuses one starting yesterday when the backdate setting is 0 (AC-33)', function () {
    $w = World::make();
    $type = leaveDtCalendar($w);

    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => World::request($w, ['leave_type_id' => $type, 'from_date' => '2026-11-09', 'to_date' => '2026-11-09']));

    expect($refused->field)->toBe('from_date');

    expect(World::request($w, ['leave_type_id' => $type, 'from_date' => '2026-11-10', 'to_date' => '2026-11-10'])->days)->toBe('1.0000');
});

it('accepts a start 7 days back and refuses 8 when the setting is 7, a branch value beating the company one (AC-12, AC-13, AC-33)', function () {
    $w = World::make();
    $type = leaveDtCalendar($w);
    LeaveSeed::registerSettings();
    AttendanceSeed::setting('company', null, LeaveSettings::MAX_BACKDATE_DAYS, 7);

    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => World::request($w, ['leave_type_id' => $type, 'from_date' => '2026-11-02', 'to_date' => '2026-11-02']));

    expect($refused->field)->toBe('from_date');

    expect(World::request($w, ['leave_type_id' => $type, 'from_date' => '2026-11-03', 'to_date' => '2026-11-03'])->days)->toBe('1.0000');

    // A branch value wins over the company value; cleared, the company value applies again.
    $branchRow = AttendanceSeed::setting('branch', $w['branch'], LeaveSettings::MAX_BACKDATE_DAYS, 0);

    HrRefusals::expect(HrRefusal::Validation, fn () => World::request($w, ['leave_type_id' => $type, 'from_date' => '2026-11-04', 'to_date' => '2026-11-04']));

    LeaveSeed::connection()->table('settings')->where('id', $branchRow)->delete();

    expect(World::request($w, ['leave_type_id' => $type, 'from_date' => '2026-11-04', 'to_date' => '2026-11-04'])->replayed)->toBeFalse();
});

it('uses the default of 0 when the registry row is removed, and does not fail (AC-12)', function () {
    $w = World::make();
    $type = leaveDtCalendar($w);

    LeaveSeed::connection()->table('settings_registry')->where('key', LeaveSettings::MAX_BACKDATE_DAYS)->delete();

    HrRefusals::expect(HrRefusal::Validation, fn () => World::request($w, ['leave_type_id' => $type, 'from_date' => '2026-11-09', 'to_date' => '2026-11-09']));

    expect(World::request($w, ['leave_type_id' => $type, 'from_date' => '2026-11-10', 'to_date' => '2026-11-10'])->replayed)->toBeFalse();
});

it('moves the backdate boundary by one second at the branch\'s local midnight (AC-33, AC-66)', function () {
    $w = World::make();
    $type = leaveDtCalendar($w);
    $request = fn () => World::request($w, ['leave_type_id' => $type, 'from_date' => '2026-11-10', 'to_date' => '2026-11-10']);

    // Asia/Colombo is UTC+05:30: its midnight is 18:30 UTC.
    LeaveSeed::fixClock('2026-11-10 18:30:00.000');

    $refused = HrRefusals::expect(HrRefusal::Validation, $request);

    expect($refused->field)->toBe('from_date');

    LeaveSeed::fixClock('2026-11-10 18:29:59.000');

    expect($request()->replayed)->toBeFalse();
});

it('decides by the branch\'s own date at one instant, whatever the server\'s default timezone (AC-33, AC-66)', function (string $serverZone) {
    $previous = date_default_timezone_get();

    // 2026-11-10 12:00 UTC is already 11 November in Auckland and still 10 November in Los Angeles.
    LeaveSeed::fixClock('2026-11-10 12:00:00.000');

    try {
        date_default_timezone_set($serverZone);

        $auckland = LeaveSeed::branch('Pacific/Auckland');
        $losAngeles = LeaveSeed::branch('America/Los_Angeles');
        $wide = LeaveSeed::actor('rq-wide'.uniqid(), [LeavePermissions::REQUEST_OTHERS]);
        $w = World::make();
        $type = leaveDtCalendar($w);
        $ask = fn (string $branch) => World::request($w, ['leave_type_id' => $type, 'branch_id' => $branch, 'from_date' => '2026-11-10', 'to_date' => '2026-11-10'], $wide);

        $refused = HrRefusals::expect(HrRefusal::Validation, fn () => $ask($auckland));

        expect($refused->field)->toBe('from_date')
            ->and($ask($losAngeles)->replayed)->toBeFalse();
    } finally {
        date_default_timezone_set($previous);
    }
})->with(['UTC', 'Pacific/Kiritimati', 'America/Adak']);

it('fails closed on a branch with no readable timezone, never falling back to UTC (Ruling 5)', function () {
    $w = World::make();
    $type = leaveDtCalendar($w);

    LeaveSeed::connection()->table('branches')->where('id', $w['branch'])->update(['timezone' => '']);

    expect(fn () => World::request($w, ['leave_type_id' => $type]))->toThrow(LogicException::class);
});
