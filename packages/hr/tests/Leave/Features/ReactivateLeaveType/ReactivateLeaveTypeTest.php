<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features\ReactivateLeaveType;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Leave\Features\ReactivateLeaveType\ReactivateLeaveType;
use Flexipos\Hr\Leave\Features\ReactivateLeaveType\ReactivateLeaveTypeHandler;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Support\HrFailingAudit;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use RuntimeException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 plan step 10 - ReactivateLeaveType (AC-17, AC-64)
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');
    LeaveSeed::fixClock('2026-11-20 09:00:00.000');
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

function leaveRtReactivate(string $id, ?string $actor = null): void
{
    app(ReactivateLeaveTypeHandler::class)->handle(
        new ReactivateLeaveType($id, $actor ?? LeaveSeed::actor('reactivator'.uniqid(), [LeavePermissions::MANAGE_TYPES])),
    );
}

it('reactivates an inactive type, moves updated_at, and writes one audit row with before and after (AC-17)', function () {
    $id = LeaveSeed::type('RT-1', ['is_active' => false]);
    $actor = LeaveSeed::actor('reactivator', [LeavePermissions::MANAGE_TYPES]);

    leaveRtReactivate($id, $actor);

    expect(LeaveSeed::row('leave_types', $id))->toMatchArray(['is_active' => 1, 'deleted_at' => null, 'updated_at' => '2026-11-20 09:00:00.000']);

    $audit = HrSeed::onlyAuditRow();

    expect($audit['action'])->toBe('leave_type_reactivated')
        ->and($audit['subject_type'])->toBe('leave_type')
        ->and($audit['subject_id'])->toBe($id)
        ->and($audit['actor_id'])->toBe($actor)
        ->and($audit['before']['is_active'])->toBeFalse()
        ->and($audit['after']['is_active'])->toBeTrue();
});

it('refuses reactivating an active type as already_active, with no audit row (AC-17)', function () {
    $id = LeaveSeed::type('RT-2');

    HrRefusals::expect(HrRefusal::AlreadyActive, fn () => leaveRtReactivate($id));

    expect(HrSeed::audit())->toBe([])
        ->and(LeaveSeed::row('leave_types', $id)['updated_at'])->toBe(LeaveSeed::NOW);

    // The control: the same call succeeds once the type is inactive.
    LeaveSeed::connection()->table('leave_types')->where('id', $id)->update(['is_active' => false]);

    leaveRtReactivate($id);

    expect(LeaveSeed::row('leave_types', $id)['is_active'])->toBe(1);
});

it('refuses an unknown or soft-deleted type as not_found and a malformed id as validation (AC-17)', function () {
    $gone = LeaveSeed::type('RT-3', ['is_active' => false, 'deleted_at' => LeaveSeed::NOW]);

    HrRefusals::expect(HrRefusal::NotFound, fn () => leaveRtReactivate('01HZZZZZZZZZZZZZZZZZZZZZZZ'));
    HrRefusals::expect(HrRefusal::NotFound, fn () => leaveRtReactivate($gone));
    HrRefusals::expect(HrRefusal::Validation, fn () => leaveRtReactivate('not-an-id'));

    expect(HrSeed::audit())->toBe([])
        ->and(LeaveSeed::row('leave_types', $gone)['is_active'])->toBe(0);
});

it('refuses a caller without the key before it reads anything (AC-11)', function () {
    $id = LeaveSeed::type('RT-4', ['is_active' => false]);

    $refused = HrRefusals::expect(HrRefusal::NotPermitted, fn () => leaveRtReactivate($id, LeaveSeed::actor('viewer', [LeavePermissions::VIEW])));

    expect($refused->context)->toBe(['permission' => LeavePermissions::MANAGE_TYPES])
        ->and(LeaveSeed::row('leave_types', $id)['is_active'])->toBe(0);
});

it('persists neither the change nor the audit row when the audit write fails after them (AC-64)', function () {
    $id = LeaveSeed::type('RT-5', ['is_active' => false]);
    $actor = LeaveSeed::actor('reactivator', [LeavePermissions::MANAGE_TYPES]);

    expect(fn () => HrFailingAudit::during(fn () => leaveRtReactivate($id, $actor)))->toThrow(RuntimeException::class)
        ->and(LeaveSeed::row('leave_types', $id)['is_active'])->toBe(0)
        ->and(HrSeed::audit())->toBe([]);

    leaveRtReactivate($id, $actor);

    expect(LeaveSeed::row('leave_types', $id)['is_active'])->toBe(1)
        ->and(HrSeed::audit())->toHaveCount(1);
});
