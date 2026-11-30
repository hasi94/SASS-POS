<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features\DeactivateLeaveType;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Leave\Features\DeactivateLeaveType\DeactivateLeaveType;
use Flexipos\Hr\Leave\Features\DeactivateLeaveType\DeactivateLeaveTypeHandler;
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
| T-044 plan step 10 - DeactivateLeaveType (AC-17, AC-64)
|--------------------------------------------------------------------------
|
| Reactivation has its own folder and its own file; the two are exercised
| together here only where the control of one is the other.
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

function leaveDtDeactivate(string $id, ?string $actor = null): void
{
    app(DeactivateLeaveTypeHandler::class)->handle(
        new DeactivateLeaveType($id, $actor ?? LeaveSeed::actor('deactivator'.uniqid(), [LeavePermissions::MANAGE_TYPES])),
    );
}

function leaveDtReactivate(string $id): void
{
    app(ReactivateLeaveTypeHandler::class)->handle(
        new ReactivateLeaveType($id, LeaveSeed::actor('reactivator'.uniqid(), [LeavePermissions::MANAGE_TYPES])),
    );
}

it('deactivates an active type, moves updated_at, and writes one audit row with before and after (AC-17)', function () {
    $id = LeaveSeed::type('DT-1');
    $actor = LeaveSeed::actor('deactivator', [LeavePermissions::MANAGE_TYPES]);

    leaveDtDeactivate($id, $actor);

    expect(LeaveSeed::row('leave_types', $id))->toMatchArray(['is_active' => 0, 'deleted_at' => null, 'updated_at' => '2026-11-20 09:00:00.000']);

    $audit = HrSeed::onlyAuditRow();

    expect($audit['action'])->toBe('leave_type_deactivated')
        ->and($audit['subject_type'])->toBe('leave_type')
        ->and($audit['subject_id'])->toBe($id)
        ->and($audit['actor_id'])->toBe($actor)
        ->and($audit['before']['is_active'])->toBeTrue()
        ->and($audit['after']['is_active'])->toBeFalse();
});

it('keeps every request, balance and ledger entry that names the type, and rewrites none (AC-17)', function () {
    $id = LeaveSeed::type('DT-2');
    $employee = LeaveSeed::employee('dt-employee');
    $request = LeaveSeed::request($employee, $id, LeaveSeed::branch());
    $entry = LeaveSeed::entry($employee, $id, 'hold', '-2.0000', ['request_id' => $request]);
    $balance = LeaveSeed::balance($employee, $id, ['pending' => '2.0000', 'available' => '-2.0000']);
    $stored = [LeaveSeed::row('leave_requests', $request), LeaveSeed::row('leave_ledger_entries', $entry), LeaveSeed::row('leave_balances', $balance)];

    leaveDtDeactivate($id);

    expect([LeaveSeed::row('leave_requests', $request), LeaveSeed::row('leave_ledger_entries', $entry), LeaveSeed::row('leave_balances', $balance)])->toBe($stored);
});

it('refuses a second deactivation as already_inactive, with no second audit row (AC-17)', function () {
    $id = LeaveSeed::type('DT-3');

    leaveDtDeactivate($id);

    HrRefusals::expect(HrRefusal::AlreadyInactive, fn () => leaveDtDeactivate($id));

    expect(HrSeed::audit())->toHaveCount(1);

    // The control: reactivation restores the ability, and deactivating again is allowed.
    leaveDtReactivate($id);
    leaveDtDeactivate($id);

    expect(LeaveSeed::row('leave_types', $id)['is_active'])->toBe(0)
        ->and(HrSeed::audit())->toHaveCount(3);
});

it('refuses an unknown or soft-deleted type as not_found and a malformed id as validation (AC-17)', function () {
    $gone = LeaveSeed::type('DT-4', ['deleted_at' => LeaveSeed::NOW]);

    HrRefusals::expect(HrRefusal::NotFound, fn () => leaveDtDeactivate('01HZZZZZZZZZZZZZZZZZZZZZZZ'));
    HrRefusals::expect(HrRefusal::NotFound, fn () => leaveDtDeactivate($gone));
    HrRefusals::expect(HrRefusal::Validation, fn () => leaveDtDeactivate('not-an-id'));

    expect(HrSeed::audit())->toBe([]);
});

it('refuses a caller without the key before it reads anything (AC-11)', function () {
    $id = LeaveSeed::type('DT-5');

    $refused = HrRefusals::expect(HrRefusal::NotPermitted, fn () => leaveDtDeactivate($id, LeaveSeed::actor('viewer', [LeavePermissions::VIEW])));

    expect($refused->context)->toBe(['permission' => LeavePermissions::MANAGE_TYPES])
        ->and(LeaveSeed::row('leave_types', $id)['is_active'])->toBe(1);
});

it('persists neither the change nor the audit row when the audit write fails after them (AC-64)', function () {
    $id = LeaveSeed::type('DT-6');
    $actor = LeaveSeed::actor('deactivator', [LeavePermissions::MANAGE_TYPES]);

    expect(fn () => HrFailingAudit::during(fn () => leaveDtDeactivate($id, $actor)))->toThrow(RuntimeException::class)
        ->and(LeaveSeed::row('leave_types', $id)['is_active'])->toBe(1)
        ->and(HrSeed::audit())->toBe([]);

    leaveDtDeactivate($id, $actor);

    expect(LeaveSeed::row('leave_types', $id)['is_active'])->toBe(0)
        ->and(HrSeed::audit())->toHaveCount(1);
});
