<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features\GetCorrection;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Features\GetCorrection\GetCorrection;
use Flexipos\Hr\Attendance\Features\GetCorrection\GetCorrectionHandler;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceCorrectionWorld as World;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 16 - GetCorrection (AC-54)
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

it('reads one correction with every field and the items as stored (AC-54)', function () {
    $w = World::make();
    $id = World::pending($w, [['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-02T11:30:00Z']], ['status' => 'rejected', 'decision_note' => 'Not this one.', 'decided_by' => $w['approver'], 'decided_at' => World::NOW]);

    $read = app(GetCorrectionHandler::class)->handle(new GetCorrection($id, $w['viewer']));

    expect($read)->toBe([
        'id' => $id,
        'employee_id' => $w['employee'],
        'branch_id' => $w['branch'],
        'business_date' => World::DATE,
        'reason' => 'A fixture correction.',
        'changes' => [['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-02T11:30:00Z']],
        'status' => 'rejected',
        'requested_by' => $w['requester'],
        'requested_at' => AttendanceSeed::NOW,
        'decided_by' => $w['approver'],
        'decided_at' => World::NOW,
        'decision_note' => 'Not this one.',
        'created_at' => AttendanceSeed::NOW,
        'updated_at' => AttendanceSeed::NOW,
    ]);
});

it('refuses an unknown or malformed id, and a caller without the view key (AC-54, AC-11)', function () {
    $w = World::make();
    $id = World::pending($w, [['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-02T11:30:00Z']]);
    $get = static fn (string $id, ?string $actor) => app(GetCorrectionHandler::class)->handle(new GetCorrection($id, $actor));

    HrRefusals::expect(HrRefusal::NotFound, fn () => $get(strtoupper((string) Str::ulid()), $w['viewer']));
    HrRefusals::expect(HrRefusal::Validation, fn () => $get('nope', $w['viewer']));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => $get($id, $w['requester']));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => $get($id, null));
});
