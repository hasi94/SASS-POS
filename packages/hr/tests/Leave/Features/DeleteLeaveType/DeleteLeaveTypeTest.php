<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features\DeleteLeaveType;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Leave\Features\CreateLeaveType\CreateLeaveType;
use Flexipos\Hr\Leave\Features\CreateLeaveType\CreateLeaveTypeHandler;
use Flexipos\Hr\Leave\Features\DeleteLeaveType\DeleteLeaveType;
use Flexipos\Hr\Leave\Features\DeleteLeaveType\DeleteLeaveTypeHandler;
use Flexipos\Hr\Leave\Features\GetLeaveType\GetLeaveType;
use Flexipos\Hr\Leave\Features\GetLeaveType\GetLeaveTypeHandler;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Support\HrFailingAudit;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use RuntimeException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 plan step 10 - DeleteLeaveType (AC-18, AC-64)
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

function leaveDlDelete(string $id, ?string $actor = null): void
{
    app(DeleteLeaveTypeHandler::class)->handle(
        new DeleteLeaveType($id, $actor ?? LeaveSeed::actor('deleter'.uniqid(), [LeavePermissions::MANAGE_TYPES])),
    );
}

it('soft-deletes a type nothing names, writes one audit row, and the type reads as not_found thereafter (AC-18)', function () {
    $id = LeaveSeed::type('DL-1');
    $actor = LeaveSeed::actor('deleter', [LeavePermissions::MANAGE_TYPES]);

    leaveDlDelete($id, $actor);

    expect(LeaveSeed::row('leave_types', $id)['deleted_at'])->toBe('2026-11-20 09:00:00.000');

    $audit = HrSeed::onlyAuditRow();

    expect($audit['action'])->toBe('leave_type_deleted')
        ->and($audit['subject_type'])->toBe('leave_type')
        ->and($audit['subject_id'])->toBe($id)
        ->and($audit['actor_id'])->toBe($actor)
        ->and($audit['before']['deleted_at'])->toBeNull()
        ->and($audit['after']['deleted_at'])->toBe('2026-11-20 09:00:00.000');

    HrRefusals::expect(HrRefusal::NotFound, fn () => app(GetLeaveTypeHandler::class)->handle(new GetLeaveType($id, LeaveSeed::admin())));
    HrRefusals::expect(HrRefusal::NotFound, fn () => leaveDlDelete($id));
});

it('keeps the code reserved after a delete: a new type with that code is refused code_in_use (AC-18)', function () {
    $id = LeaveSeed::type('DL-2');

    leaveDlDelete($id);

    HrRefusals::expect(HrRefusal::CodeInUse, fn () => app(CreateLeaveTypeHandler::class)->handle(new CreateLeaveType([
        'code' => 'dl-2', 'name' => 'Again', 'is_paid' => true, 'requires_balance' => true, 'counts_as' => 'working_day',
        'allows_half_day' => true, 'allows_negative_balance' => false,
    ], LeaveSeed::actor('creator', [LeavePermissions::MANAGE_TYPES]))));
});

it('refuses a type a request names, whatever the status of the request, and succeeds once the request is gone (AC-18)', function (string $status) {
    $id = LeaveSeed::type('DL-3');
    $request = LeaveSeed::request(LeaveSeed::employee('dl-employee'), $id, LeaveSeed::branch(), ['status' => $status]);

    $refused = HrRefusals::expect(HrRefusal::InUse, fn () => leaveDlDelete($id), $status);

    expect($refused->context['referrers'])->toBe(['leave_requests' => 1])
        ->and(LeaveSeed::row('leave_types', $id)['deleted_at'])->toBeNull()
        ->and(HrSeed::audit())->toBe([]);

    LeaveSeed::connection()->table('leave_requests')->where('id', $request)->delete();

    leaveDlDelete($id);

    expect(LeaveSeed::row('leave_types', $id)['deleted_at'])->not->toBeNull();
})->with(['pending', 'approved', 'rejected', 'cancelled']);

it('refuses a type a balance names, and a type a ledger entry names, and says which (AC-18)', function () {
    $balanceType = LeaveSeed::type('DL-4');
    $ledgerType = LeaveSeed::type('DL-5');
    $employee = LeaveSeed::employee('dl-ledger');

    LeaveSeed::balance($employee, $balanceType);
    LeaveSeed::entry($employee, $ledgerType, 'adjustment', '1.0000');

    $byBalance = HrRefusals::expect(HrRefusal::InUse, fn () => leaveDlDelete($balanceType));
    $byLedger = HrRefusals::expect(HrRefusal::InUse, fn () => leaveDlDelete($ledgerType));

    expect($byBalance->context['referrers'])->toBe(['leave_balances' => 1])
        ->and($byLedger->context['referrers'])->toBe(['leave_ledger_entries' => 1])
        ->and(HrSeed::audit())->toBe([]);

    // The control: a type nothing names deletes beside them.
    leaveDlDelete(LeaveSeed::type('DL-6'));

    expect(HrSeed::audit())->toHaveCount(1);
});

it('refuses a deactivated type that is still referenced as in_use too (AC-18)', function () {
    $id = LeaveSeed::type('DL-7', ['is_active' => false]);
    LeaveSeed::request(LeaveSeed::employee('dl-inactive'), $id, LeaveSeed::branch());

    HrRefusals::expect(HrRefusal::InUse, fn () => leaveDlDelete($id));

    expect(LeaveSeed::row('leave_types', $id)['deleted_at'])->toBeNull();
});

it('names every kind of reference at once when there are several', function () {
    $id = LeaveSeed::type('DL-8');
    $employee = LeaveSeed::employee('dl-all');
    $request = LeaveSeed::request($employee, $id, LeaveSeed::branch());
    LeaveSeed::entry($employee, $id, 'hold', '-2.0000', ['request_id' => $request]);
    LeaveSeed::balance($employee, $id);

    $refused = HrRefusals::expect(HrRefusal::InUse, fn () => leaveDlDelete($id));

    expect($refused->context['referrers'])->toBe(['leave_requests' => 1, 'leave_ledger_entries' => 1, 'leave_balances' => 1]);
});

it('refuses an unknown or already deleted type as not_found and a malformed id as validation (AC-18)', function () {
    $gone = LeaveSeed::type('DL-9', ['deleted_at' => LeaveSeed::NOW]);

    HrRefusals::expect(HrRefusal::NotFound, fn () => leaveDlDelete('01HZZZZZZZZZZZZZZZZZZZZZZZ'));
    HrRefusals::expect(HrRefusal::NotFound, fn () => leaveDlDelete($gone));
    HrRefusals::expect(HrRefusal::Validation, fn () => leaveDlDelete('not-an-id'));

    expect(HrSeed::audit())->toBe([]);
});

it('refuses a caller without the key before it reads anything (AC-11)', function () {
    $id = LeaveSeed::type('DL-10');

    $refused = HrRefusals::expect(HrRefusal::NotPermitted, fn () => leaveDlDelete($id, LeaveSeed::actor('viewer', [LeavePermissions::VIEW])));

    expect($refused->context)->toBe(['permission' => LeavePermissions::MANAGE_TYPES])
        ->and(LeaveSeed::row('leave_types', $id)['deleted_at'])->toBeNull();
});

it('persists neither the delete nor the audit row when the audit write fails after them (AC-64)', function () {
    $id = LeaveSeed::type('DL-11');
    $actor = LeaveSeed::actor('deleter', [LeavePermissions::MANAGE_TYPES]);

    expect(fn () => HrFailingAudit::during(fn () => leaveDlDelete($id, $actor)))->toThrow(RuntimeException::class)
        ->and(LeaveSeed::row('leave_types', $id)['deleted_at'])->toBeNull()
        ->and(HrSeed::audit())->toBe([]);

    leaveDlDelete($id, $actor);

    expect(LeaveSeed::row('leave_types', $id)['deleted_at'])->not->toBeNull()
        ->and(HrSeed::audit())->toHaveCount(1);
});
