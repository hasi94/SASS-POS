<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features\GetAttendanceDay;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Features\GetAttendanceDay\GetAttendanceDay;
use Flexipos\Hr\Attendance\Features\GetAttendanceDay\GetAttendanceDayHandler;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceDayWorld as World;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 17 - GetAttendanceDay (AC-60, AC-66, AC-68, D-52)
|--------------------------------------------------------------------------
|
| The clock stands at Tuesday 2026-03-10 03:00Z: a date is final only up to
| 2026-03-08.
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

it('reads one day with its overtime record and the two flags (AC-66)', function () {
    $w = World::make();
    $day = AttendanceSeed::day($w['employee'], '2026-03-02', ['overtime_minutes' => 90, 'worked_minutes' => 570, 'status' => 'present']);
    $overtime = AttendanceSeed::overtime($w['employee'], '2026-03-02', $day, $w['branch']);
    $bare = AttendanceSeed::day($w['employee'], '2026-03-03');
    $get = static fn (string $id) => app(GetAttendanceDayHandler::class)->handle(new GetAttendanceDay($id, $w['viewer']));

    expect($get($day))->toMatchArray(['id' => $day, 'final' => true, 'needs_review' => false, 'worked_minutes' => 570])
        ->and($get($day)['overtime'])->toMatchArray(['id' => $overtime, 'minutes' => 90, 'status' => 'pending', 'rate_multiplier' => '1.5000', 'attendance_day_id' => $day])
        ->and($get($bare)['overtime'])->toBeNull();
});

it('says a day in progress is not final and one over in every timezone is (AC-68)', function () {
    $w = World::make();
    $over = AttendanceSeed::day($w['employee'], '2026-03-08');
    $recent = AttendanceSeed::day($w['employee'], '2026-03-09');
    $get = static fn (string $id) => app(GetAttendanceDayHandler::class)->handle(new GetAttendanceDay($id, $w['viewer']));

    expect($get($over)['final'])->toBeTrue()
        ->and($get($recent)['final'])->toBeFalse();
});

it('refuses an unknown or malformed id, and a caller without the view key (AC-66, AC-11)', function () {
    $w = World::make();
    $day = AttendanceSeed::day($w['employee'], '2026-03-02');
    $get = static fn (string $id, ?string $actor) => app(GetAttendanceDayHandler::class)->handle(new GetAttendanceDay($id, $actor));

    HrRefusals::expect(HrRefusal::NotFound, fn () => $get(strtoupper((string) Str::ulid()), $w['viewer']));
    HrRefusals::expect(HrRefusal::Validation, fn () => $get('nope', $w['viewer']));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => $get($day, $w['rebuilder']));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => $get($day, null));
});
