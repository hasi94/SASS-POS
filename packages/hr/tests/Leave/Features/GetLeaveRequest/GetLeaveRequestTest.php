<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features\GetLeaveRequest;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Leave\Features\GetLeaveRequest\GetLeaveRequest;
use Flexipos\Hr\Leave\Features\GetLeaveRequest\GetLeaveRequestHandler;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 plan step 13 - GetLeaveRequest (AC-45)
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
function leaveGrqRead(mixed $id, ?string $actor = null): array
{
    return app(GetLeaveRequestHandler::class)->handle(new GetLeaveRequest($id, $actor ?? LeaveSeed::actor('reader'.uniqid(), [LeavePermissions::VIEW])));
}

it('returns the fields of the list and the counted dates with their quantities in date order (AC-45)', function () {
    $employee = LeaveSeed::employee('grq-employee');
    $type = LeaveSeed::type('GRQ-A');
    $request = LeaveSeed::request($employee, $type, LeaveSeed::branch(), ['days' => '1.5000', 'reason' => 'A typed reason', 'cancel_note' => 'A cancel note']);

    LeaveSeed::requestDay($request, $employee, '2026-12-08', ['quantity' => '0.5000']);
    LeaveSeed::requestDay($request, $employee, '2026-12-07');

    $read = leaveGrqRead($request);

    expect($read['id'])->toBe($request)
        ->and($read['days'])->toBe('1.5000')
        ->and($read['reason'])->toBe('A typed reason')
        ->and($read['cancel_note'])->toBe('A cancel note')
        ->and($read['counted_dates'])->toBe([['date' => '2026-12-07', 'quantity' => '1.0000'], ['date' => '2026-12-08', 'quantity' => '0.5000']])
        ->and(array_slice(array_keys($read), 0, 3))->toBe(['id', 'employee_id', 'leave_type_id']);
});

it('returns a request with no counted dates as an empty list, and reads an id in lower case (AC-45)', function () {
    $request = LeaveSeed::request(LeaveSeed::employee('grq-employee'), LeaveSeed::type('GRQ-A'), LeaveSeed::branch());

    expect(leaveGrqRead(strtolower($request))['counted_dates'])->toBe([]);
});

it('reads a request of a soft-deleted employee and of an inactive type (AC-45, lesson 4)', function () {
    $gone = LeaveSeed::employee('grq-gone', ['deleted_at' => LeaveSeed::NOW]);
    $inactive = LeaveSeed::type('GRQ-OFF', ['is_active' => false]);
    $request = LeaveSeed::request($gone, $inactive, LeaveSeed::branch());

    expect(leaveGrqRead($request)['id'])->toBe($request);
});

it('answers not_found for an unknown id and validation for a malformed one (AC-45)', function () {
    HrRefusals::expect(HrRefusal::NotFound, fn () => leaveGrqRead('01HZZZZZZZZZZZZZZZZZZZZZZZ'));
    HrRefusals::expect(HrRefusal::Validation, fn () => leaveGrqRead('nope'));
    HrRefusals::expect(HrRefusal::Validation, fn () => leaveGrqRead(null));
});

it('refuses a caller without the view key before reading anything, and writes nothing (AC-11, AC-63)', function () {
    $request = LeaveSeed::request(LeaveSeed::employee('grq-employee'), LeaveSeed::type('GRQ-A'), LeaveSeed::branch());

    foreach ([LeaveSeed::actor('grq-manager', [LeavePermissions::APPROVE, LeavePermissions::REQUEST]), LeaveSeed::nobody(), null] as $actor) {
        $refused = HrRefusals::capture(fn () => app(GetLeaveRequestHandler::class)->handle(new GetLeaveRequest($request, $actor)));

        expect($refused->reason)->toBe(HrRefusal::NotPermitted)
            ->and($refused->context)->toBe(['permission' => LeavePermissions::VIEW]);
    }

    expect(HrSeed::audit())->toBe([]);
});
