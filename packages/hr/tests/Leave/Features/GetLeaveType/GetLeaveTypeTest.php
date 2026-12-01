<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features\GetLeaveType;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Leave\Features\GetLeaveType\GetLeaveType;
use Flexipos\Hr\Leave\Features\GetLeaveType\GetLeaveTypeHandler;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 plan step 10 - GetLeaveType (AC-19)
|--------------------------------------------------------------------------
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
 * @return array<string, mixed>
 */
function leaveGtGet(string $id, ?string $actor = null): array
{
    return app(GetLeaveTypeHandler::class)->handle(
        new GetLeaveType($id, $actor ?? LeaveSeed::actor('reader'.uniqid(), [LeavePermissions::VIEW])),
    );
}

it('returns the type with the fields of the list, an inactive one included (AC-19)', function () {
    $id = LeaveSeed::type('GT-1', ['name' => 'Annual', 'annual_entitlement' => '14.0000', 'max_consecutive_days' => 10, 'is_active' => false]);

    expect(leaveGtGet($id))->toBe([
        'id' => $id, 'code' => 'GT-1', 'name' => 'Annual', 'is_paid' => true, 'requires_balance' => true,
        'counts_as' => 'working_day', 'allows_half_day' => true, 'allows_negative_balance' => false,
        'annual_entitlement' => '14.0000', 'max_consecutive_days' => 10, 'is_active' => false,
    ]);
});

it('refuses an unknown or soft-deleted type as not_found, and a malformed id as validation (AC-19)', function () {
    $gone = LeaveSeed::type('GT-2', ['deleted_at' => LeaveSeed::NOW]);

    HrRefusals::expect(HrRefusal::NotFound, fn () => leaveGtGet('01HZZZZZZZZZZZZZZZZZZZZZZZ'));
    HrRefusals::expect(HrRefusal::NotFound, fn () => leaveGtGet($gone));
    HrRefusals::expect(HrRefusal::Validation, fn () => leaveGtGet('not-an-id'));

    // Control: the live type beside it is read.
    expect(leaveGtGet(LeaveSeed::type('GT-3'))['code'])->toBe('GT-3');
});

it('reads an id in lower case as the upper-case id it is stored as', function () {
    $id = LeaveSeed::type('GT-4');

    expect(leaveGtGet(strtolower($id))['id'])->toBe($id);
});

it('refuses a caller without the key before it reads anything (AC-11)', function () {
    $id = LeaveSeed::type('GT-5');

    $refused = HrRefusals::expect(HrRefusal::NotPermitted, fn () => leaveGtGet($id, LeaveSeed::actor('manager', [LeavePermissions::MANAGE_TYPES])));

    expect($refused->context)->toBe(['permission' => LeavePermissions::VIEW])
        ->and(HrSeed::audit())->toBe([]);
});

it('writes no audit row and changes nothing (AC-63)', function () {
    $id = LeaveSeed::type('GT-6');
    $before = LeaveSeed::snapshot('leave_types');

    leaveGtGet($id);

    expect(LeaveSeed::snapshot('leave_types'))->toBe($before)
        ->and(HrSeed::audit())->toBe([]);
});
