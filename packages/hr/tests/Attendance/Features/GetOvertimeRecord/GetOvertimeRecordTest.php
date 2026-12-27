<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features\GetOvertimeRecord;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Features\GetOvertimeRecord\GetOvertimeRecord;
use Flexipos\Hr\Attendance\Features\GetOvertimeRecord\GetOvertimeRecordHandler;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceDayWorld as World;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 18 - GetOvertimeRecord (AC-66)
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

it('reads one record with every field, the multiplier as a four-decimal string (AC-66)', function () {
    $w = World::make();
    $day = AttendanceSeed::day($w['employee'], '2026-03-04');
    $id = AttendanceSeed::overtime($w['employee'], '2026-03-04', $day, $w['branch'], [
        'status' => 'approved', 'approved_by' => $w['manager'], 'approved_at' => AttendanceSeed::NOW, 'rate_multiplier' => '2.0000', 'minutes' => 45,
    ]);

    $read = app(GetOvertimeRecordHandler::class)->handle(new GetOvertimeRecord($id, $w['viewer']));

    expect($read)->toBe([
        'id' => $id,
        'employee_id' => $w['employee'],
        'business_date' => '2026-03-04',
        'attendance_day_id' => $day,
        'branch_id' => $w['branch'],
        'minutes' => 45,
        'rate_multiplier' => '2.0000',
        'type' => 'normal',
        'status' => 'approved',
        'approved_by' => $w['manager'],
        'approved_at' => AttendanceSeed::NOW,
        'rejected_by' => null,
        'rejected_at' => null,
        'decision_note' => null,
        'note' => null,
        'created_at' => AttendanceSeed::NOW,
        'updated_at' => AttendanceSeed::NOW,
    ]);
});

it('refuses an unknown or malformed id, and a caller without the view key (AC-66, AC-11)', function () {
    $w = World::make();
    $day = AttendanceSeed::day($w['employee'], '2026-03-04');
    $id = AttendanceSeed::overtime($w['employee'], '2026-03-04', $day, $w['branch']);
    $get = static fn (string $id, ?string $actor) => app(GetOvertimeRecordHandler::class)->handle(new GetOvertimeRecord($id, $actor));

    HrRefusals::expect(HrRefusal::NotFound, fn () => $get(strtoupper((string) Str::ulid()), $w['viewer']));
    HrRefusals::expect(HrRefusal::Validation, fn () => $get('nope', $w['viewer']));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => $get($id, $w['manager']));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => $get($id, null));
});
