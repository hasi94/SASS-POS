<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features\UpdateLeaveType;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Leave\Features\UpdateLeaveType\UpdateLeaveType;
use Flexipos\Hr\Leave\Features\UpdateLeaveType\UpdateLeaveTypeHandler;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Support\HrFailingAudit;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use RuntimeException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 plan step 10 - UpdateLeaveType (AC-16, AC-64)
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

/**
 * @param  array<array-key, mixed>  $fields
 */
function leaveUtUpdate(string $id, array $fields, ?string $actor = null): void
{
    app(UpdateLeaveTypeHandler::class)->handle(
        new UpdateLeaveType($id, $fields, $actor ?? LeaveSeed::actor('updater'.uniqid(), [LeavePermissions::MANAGE_TYPES])),
    );
}

/**
 * A type with an entitlement and a longest request, ready to be changed.
 *
 * @param  array<string, mixed>  $overrides
 */
function leaveUtType(array $overrides = []): string
{
    return LeaveSeed::type('UT-1', array_merge(['annual_entitlement' => '20.0000', 'max_consecutive_days' => 10], $overrides));
}

it('updates a free field, moves updated_at, and writes one audit row with before and after (AC-16)', function () {
    $id = leaveUtType();
    $actor = LeaveSeed::actor('updater', [LeavePermissions::MANAGE_TYPES]);

    leaveUtUpdate($id, ['name' => '  Annual  ', 'annual_entitlement' => 25, 'max_consecutive_days' => null, 'allows_negative_balance' => true], $actor);

    $row = LeaveSeed::row('leave_types', $id);

    expect($row)->toMatchArray(['name' => 'Annual', 'max_consecutive_days' => null, 'allows_negative_balance' => 1, 'updated_at' => '2026-11-20 09:00:00.000'])
        ->and((float) $row['annual_entitlement'])->toBe(25.0);

    $audit = HrSeed::onlyAuditRow();

    expect($audit['action'])->toBe('leave_type_updated')
        ->and($audit['subject_type'])->toBe('leave_type')
        ->and($audit['subject_id'])->toBe($id)
        ->and($audit['actor_id'])->toBe($actor)
        ->and($audit['before']['name'])->toBe('Type UT-1')
        ->and($audit['after']['name'])->toBe('Annual')
        ->and($audit['before']['annual_entitlement'])->toBe('20.0000')
        ->and($audit['after']['annual_entitlement'])->toBe('25.0000')
        ->and($audit['changed_fields'])->toContain('name');
});

it('judges the merged result: a change that is fine alone but breaks an untouched field is refused (AC-16)', function () {
    $id = leaveUtType();

    // The stored entitlement is 20: switching the balance off alone leaves a positive entitlement on a type with none.
    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => leaveUtUpdate($id, ['requires_balance' => false]));

    expect($refused->field)->toBe('annual_entitlement')
        ->and(LeaveSeed::row('leave_types', $id)['requires_balance'])->toBe(1)
        ->and(HrSeed::audit())->toBe([]);

    // Control: with the entitlement cleared together with it, the same change succeeds.
    leaveUtUpdate($id, ['requires_balance' => false, 'annual_entitlement' => 0]);

    expect(LeaveSeed::row('leave_types', $id)['requires_balance'])->toBe(0);
});

it('refuses each rule of the create on the merged result, naming the field and writing nothing (AC-16, AC-15)', function (array $change, string $field) {
    $id = leaveUtType();
    $before = LeaveSeed::row('leave_types', $id);

    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => leaveUtUpdate($id, $change));

    expect($refused->field)->toBe($field)
        ->and(LeaveSeed::row('leave_types', $id))->toBe($before)
        ->and(HrSeed::audit())->toBe([]);
})->with([
    'blank name' => [['name' => '  '], 'name'],
    'entitlement 0.3' => [['annual_entitlement' => 0.3], 'annual_entitlement'],
    'entitlement 367' => [['annual_entitlement' => 367], 'annual_entitlement'],
    'max consecutive 0' => [['max_consecutive_days' => 0], 'max_consecutive_days'],
    'counts_as outside the set' => [['counts_as' => 'weekly'], 'counts_as'],
    'a flag as a string' => [['allows_half_day' => 'no'], 'allows_half_day'],
]);

it('refuses is_paid, requires_balance, counts_as and allows_half_day while a request names the type, and succeeds once it is gone (AC-16)', function (string $field, mixed $value) {
    $id = leaveUtType();
    $employee = LeaveSeed::employee('ut-employee');
    $request = LeaveSeed::request($employee, $id, LeaveSeed::branch());

    $refused = HrRefusals::expect(HrRefusal::InUse, fn () => leaveUtUpdate($id, [$field => $value] + ($field === 'requires_balance' ? ['annual_entitlement' => 0] : [])));

    expect($refused->context['referrers'])->toBe(['leave_requests' => 1])
        ->and(HrSeed::audit())->toBe([]);

    // The positive control: the single change that removes the cause (the reference) makes the same update succeed.
    LeaveSeed::connection()->table('leave_requests')->where('id', $request)->delete();

    leaveUtUpdate($id, [$field => $value] + ($field === 'requires_balance' ? ['annual_entitlement' => 0] : []));

    expect(HrSeed::audit())->toHaveCount(1);
})->with([
    'is_paid' => ['is_paid', false],
    'requires_balance' => ['requires_balance', false],
    'counts_as' => ['counts_as', 'calendar_day'],
    'allows_half_day' => ['allows_half_day', false],
]);

it('refuses a locked field while a ledger entry names the type, and while a balance row does (AC-16)', function () {
    $id = leaveUtType();
    $employee = LeaveSeed::employee('ut-ledger');

    $entry = LeaveSeed::entry($employee, $id, 'entitlement', '20.0000');

    $refusedByLedger = HrRefusals::expect(HrRefusal::InUse, fn () => leaveUtUpdate($id, ['is_paid' => false]));

    expect($refusedByLedger->context['referrers'])->toBe(['leave_ledger_entries' => 1]);

    LeaveSeed::connection()->table('leave_ledger_entries')->where('id', $entry)->delete();
    LeaveSeed::balance($employee, $id);

    $refusedByBalance = HrRefusals::expect(HrRefusal::InUse, fn () => leaveUtUpdate($id, ['is_paid' => false]));

    expect($refusedByBalance->context['referrers'])->toBe(['leave_balances' => 1]);

    LeaveSeed::connection()->table('leave_balances')->where('employee_id', $employee)->delete();

    leaveUtUpdate($id, ['is_paid' => false]);

    expect(LeaveSeed::row('leave_types', $id)['is_paid'])->toBe(0);
});

it('lets the free fields change while the type is in use, and rewrites nothing stored (AC-16)', function () {
    $id = leaveUtType();
    $employee = LeaveSeed::employee('ut-free');
    $request = LeaveSeed::request($employee, $id, LeaveSeed::branch());
    $entry = LeaveSeed::entry($employee, $id, 'hold', '-2.0000', ['request_id' => $request]);
    $balance = LeaveSeed::balance($employee, $id, ['pending' => '2.0000', 'available' => '-2.0000']);
    $stored = [LeaveSeed::row('leave_requests', $request), LeaveSeed::row('leave_ledger_entries', $entry), LeaveSeed::row('leave_balances', $balance)];

    leaveUtUpdate($id, ['name' => 'Renamed', 'annual_entitlement' => 30, 'max_consecutive_days' => 3, 'allows_negative_balance' => true]);

    expect([LeaveSeed::row('leave_requests', $request), LeaveSeed::row('leave_ledger_entries', $entry), LeaveSeed::row('leave_balances', $balance)])->toBe($stored)
        ->and(LeaveSeed::row('leave_types', $id)['name'])->toBe('Renamed');
});

it('succeeds on switching allows_negative_balance off over a negative balance, and leaves the balance as it is (AC-16)', function () {
    $id = leaveUtType(['allows_negative_balance' => true]);
    $employee = LeaveSeed::employee('ut-negative');
    $balance = LeaveSeed::balance($employee, $id, ['adjusted' => '-0.5000', 'available' => '-0.5000']);
    $before = LeaveSeed::row('leave_balances', $balance);

    leaveUtUpdate($id, ['allows_negative_balance' => false]);

    expect(LeaveSeed::row('leave_types', $id)['allows_negative_balance'])->toBe(0)
        ->and(LeaveSeed::row('leave_balances', $balance))->toBe($before);
});

it('refuses code, is_active, id and deleted_at as not_updatable_here, and any unknown field as validation, writing nothing (AC-16)', function () {
    $id = leaveUtType();
    $before = LeaveSeed::row('leave_types', $id);

    foreach (['code' => 'NEW', 'is_active' => false, 'id' => '01HZZZZZZZZZZZZZZZZZZZZZZZ', 'deleted_at' => '2026-01-01'] as $field => $value) {
        $refused = HrRefusals::expect(HrRefusal::NotUpdatableHere, fn () => leaveUtUpdate($id, [$field => $value]), $field);

        expect($refused->context['fields'])->toBe([$field]);
    }

    $unknown = HrRefusals::expect(HrRefusal::Validation, fn () => leaveUtUpdate($id, ['colour' => 'SECRET']));

    expect($unknown->context['fields'])->toBe(['colour'])
        ->and($unknown->getMessage())->not->toContain('SECRET')
        ->and(LeaveSeed::row('leave_types', $id))->toBe($before)
        ->and(HrSeed::audit())->toBe([]);
});

it('succeeds on a request that changes nothing, writes no audit row and does not move updated_at (AC-16)', function () {
    $id = leaveUtType();
    $before = LeaveSeed::row('leave_types', $id);

    leaveUtUpdate($id, []);
    leaveUtUpdate($id, ['name' => 'Type UT-1', 'annual_entitlement' => '20', 'is_paid' => true, 'counts_as' => 'working_day']);

    expect(LeaveSeed::row('leave_types', $id))->toBe($before)
        ->and(HrSeed::audit())->toBe([]);

    // A same-valued locked field is not a change, so it is not refused even while the type is in use.
    LeaveSeed::request(LeaveSeed::employee('ut-same'), $id, LeaveSeed::branch());

    leaveUtUpdate($id, ['is_paid' => true]);

    expect(HrSeed::audit())->toBe([]);
});

it('refuses an unknown or soft-deleted type as not_found, and a malformed id as validation, with the control that it exists (AC-16)', function () {
    $id = leaveUtType();
    $gone = LeaveSeed::type('UT-GONE', ['deleted_at' => LeaveSeed::NOW]);

    HrRefusals::expect(HrRefusal::NotFound, fn () => leaveUtUpdate('01HZZZZZZZZZZZZZZZZZZZZZZZ', ['name' => 'X']));
    HrRefusals::expect(HrRefusal::NotFound, fn () => leaveUtUpdate($gone, ['name' => 'X']));
    HrRefusals::expect(HrRefusal::Validation, fn () => leaveUtUpdate('not-an-id', ['name' => 'X']));

    leaveUtUpdate($id, ['name' => 'X']);

    expect(LeaveSeed::row('leave_types', $id)['name'])->toBe('X');
});

it('refuses a caller without the key before it reads anything (AC-11)', function () {
    $id = leaveUtType();

    $refused = HrRefusals::expect(HrRefusal::NotPermitted, fn () => leaveUtUpdate($id, ['name' => 'X'], LeaveSeed::actor('viewer', [LeavePermissions::VIEW])));

    expect($refused->context)->toBe(['permission' => LeavePermissions::MANAGE_TYPES])
        ->and(LeaveSeed::row('leave_types', $id)['name'])->toBe('Type UT-1');
});

it('persists neither the change nor the audit row when the audit write fails after them (AC-64)', function () {
    $id = leaveUtType();
    $actor = LeaveSeed::actor('updater', [LeavePermissions::MANAGE_TYPES]);
    $before = LeaveSeed::row('leave_types', $id);

    expect(fn () => HrFailingAudit::during(fn () => leaveUtUpdate($id, ['name' => 'Changed'], $actor)))->toThrow(RuntimeException::class)
        ->and(LeaveSeed::row('leave_types', $id))->toBe($before)
        ->and(HrSeed::audit())->toBe([]);

    leaveUtUpdate($id, ['name' => 'Changed'], $actor);

    expect(LeaveSeed::row('leave_types', $id)['name'])->toBe('Changed')
        ->and(HrSeed::audit())->toHaveCount(1);
});
