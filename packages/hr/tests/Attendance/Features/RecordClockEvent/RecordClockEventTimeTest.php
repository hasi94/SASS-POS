<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features\RecordClockEvent;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Attendance\Settings\AttendanceSettings;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceClockWorld as World;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 14 - RecordClockEvent, the time rules (AC-33, AC-75, D-7)
|--------------------------------------------------------------------------
|
| Only a till may carry a time of its own. It is accepted exactly at either
| limit and refused one millisecond beyond it; the limits are settings, read at
| the branch and the terminal of the punch, and moving a setting moves the
| limit. The clock is the injected one and nothing sleeps: moving it one second
| across a boundary flips the answer.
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
 * @param  array{terminal: string, worker: string}  $w
 */
function attDeviceClockIn(array $w, string $at): string
{
    return World::send(['employee_id' => $w['worker'], 'type' => 'clock_in', 'source' => 'pos_terminal', 'occurred_at' => $at], $w['worker'], $w['terminal'])->recordId;
}

it('stores a device time as the punch instant, with the server clock as the receipt time (AC-33)', function () {
    $w = World::make();

    $result = World::send(['employee_id' => $w['worker'], 'type' => 'clock_in', 'source' => 'pos_terminal', 'occurred_at' => '2026-03-02T02:00:00.123Z'], $w['worker'], $w['terminal']);

    expect(World::punches()[0])->toMatchArray([
        'punched_at' => '2026-03-02 02:00:00.123', 'time_source' => 'device', 'created_at' => '2026-03-02 03:30:00.000',
        'source' => 'pos_terminal', 'terminal_id' => $w['terminal'], 'business_date' => '2026-03-02',
    ])
        ->and($result->timeSource)->toBe('device')
        ->and($result->punchedAt)->toBe('2026-03-02T02:00:00.123Z');
});

it('takes the server clock for a till event with no device time (AC-33)', function () {
    $w = World::make();

    $result = World::send(['employee_id' => $w['worker'], 'type' => 'clock_in', 'source' => 'pos_terminal'], $w['worker'], $w['terminal']);

    expect($result->timeSource)->toBe('server')
        ->and(World::punches()[0]['punched_at'])->toBe('2026-03-02 03:30:00.000');
});

it('accepts a device time exactly at the skew limit and refuses one millisecond beyond it (AC-33)', function () {
    $w = World::make();

    World::refused(HrRefusal::TimeInFuture, fn () => attDeviceClockIn($w, '2026-03-02T03:35:00.001Z'));

    expect(World::punches())->toBe([]);

    attDeviceClockIn($w, '2026-03-02T03:35:00.000Z');

    expect(World::punches())->toHaveCount(1);
});

it('accepts a device time exactly at the age limit and refuses one millisecond older (AC-33)', function () {
    $w = World::make();

    World::refused(HrRefusal::EventTooOld, fn () => attDeviceClockIn($w, '2026-02-23T03:29:59.999Z'));

    expect(World::punches())->toBe([]);

    attDeviceClockIn($w, '2026-02-23T03:30:00.000Z');

    expect(World::punches())->toHaveCount(1)
        ->and(World::punches()[0]['business_date'])->toBe('2026-02-23');
});

it('moves the limit when the setting moves, at the company and at the branch (AC-33, AC-13)', function () {
    $w = World::make();
    AttendanceSeed::setting('company', null, AttendanceSettings::FUTURE_SKEW_SECONDS, 0);

    // With no skew, one millisecond ahead is already the future.
    World::refused(HrRefusal::TimeInFuture, fn () => attDeviceClockIn($w, '2026-03-02T03:30:00.001Z'));

    // A branch value beats the company's.
    AttendanceSeed::setting('branch', $w['branch'], AttendanceSettings::FUTURE_SKEW_SECONDS, 3600);

    attDeviceClockIn($w, '2026-03-02T04:30:00.000Z');

    expect(World::punches())->toHaveCount(1);

    World::refused(HrRefusal::TimeInFuture, fn () => World::send(['employee_id' => AttendanceSeed::employee('x'), 'type' => 'clock_in', 'source' => 'pos_terminal', 'occurred_at' => '2026-03-02T04:30:00.001Z'], $w['manager'], $w['terminal']));
});

it('moves the age limit with the setting too (AC-33)', function () {
    $w = World::make();
    AttendanceSeed::setting('company', null, AttendanceSettings::MAX_OFFLINE_AGE_HOURS, 1);

    World::refused(HrRefusal::EventTooOld, fn () => attDeviceClockIn($w, '2026-03-02T02:29:59.999Z'));

    attDeviceClockIn($w, '2026-03-02T02:30:00.000Z');

    expect(World::punches())->toHaveCount(1);
});

it('reads the limits at the branch of the punch, so another branch\'s override does not move this one (AC-13)', function () {
    $w = World::make();
    AttendanceSeed::setting('branch', $w['other'], AttendanceSettings::FUTURE_SKEW_SECONDS, 3600);

    World::refused(HrRefusal::TimeInFuture, fn () => attDeviceClockIn($w, '2026-03-02T04:30:00.000Z'));
});

it('flips a boundary with the injected clock and nothing else, one second at a time (AC-75)', function () {
    $w = World::make();

    // Five minutes and one second ahead of the clock.
    World::refused(HrRefusal::TimeInFuture, fn () => attDeviceClockIn($w, '2026-03-02T03:35:01Z'));

    // The clock moves one second: the same instant is now exactly at the limit.
    World::at('2026-03-02T03:30:01Z');

    attDeviceClockIn($w, '2026-03-02T03:35:01Z');

    expect(World::punches())->toHaveCount(1);
});

it('refuses a device time on a web or mobile event as validation, and a time that is not an instant (AC-33)', function (string $source, mixed $time) {
    $w = World::make();

    World::refused(HrRefusal::Validation, fn () => World::self($w, 'clock_in', ['source' => $source, 'occurred_at' => $time]));
})->with([
    'web' => ['web', '2026-03-02T03:00:00Z'],
    'mobile' => ['mobile', '2026-03-02T03:00:00Z'],
]);

it('refuses a till time that is not an ISO 8601 UTC instant, whatever the form (AC-33)', function (mixed $time) {
    $w = World::make();

    World::refused(HrRefusal::Validation, fn () => World::send(['employee_id' => $w['worker'], 'type' => 'clock_in', 'source' => 'pos_terminal', 'occurred_at' => $time], $w['worker'], $w['terminal']));

    expect(World::punches())->toBe([]);
})->with([
    'an offset' => ['2026-03-02T08:30:00+05:30'],
    'a local time' => ['2026-03-02 09:00:00'],
    'a number' => [1772422200],
    'null' => [null],
]);

it('asks the permission at the terminal\'s branch for a till event, not at the one the body names (AC-11, AC-30)', function () {
    $w = World::make();
    $outsider = AttendanceSeed::employee('outsider');
    AttendanceSeed::grant($outsider, [AttendancePermissions::ATTENDANCE_CLOCK_OTHERS], $w['other']);

    // Holding the key at another branch only: the till's own branch decides, and it is not that one.
    World::refused(HrRefusal::NotPermitted, fn () => World::send(['employee_id' => $w['worker'], 'type' => 'clock_in', 'source' => 'pos_terminal', 'branch_id' => $w['other']], $outsider, $w['terminal']));
});
