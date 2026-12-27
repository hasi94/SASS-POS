<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features\GetLeaveBalances;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Leave\Features\GetLeaveBalances\GetLeaveBalances;
use Flexipos\Hr\Leave\Features\GetLeaveBalances\GetLeaveBalancesHandler;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 plan step 11 - GetLeaveBalances (AC-25, AC-11)
|--------------------------------------------------------------------------
|
| Own balance: `hr.leave.request` at the stated branch. Another's: `hr.leave.view`.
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
 * @return list<array<string, mixed>>
 */
function leaveGbRead(mixed $employee, ?string $actor, mixed $branch = null, mixed $type = null, mixed $year = null): array
{
    return app(GetLeaveBalancesHandler::class)->handle(new GetLeaveBalances($employee, $branch, $type, $year, $actor));
}

/**
 * @param  list<array<string, mixed>>  $rows
 * @return list<string>
 */
function leaveGbOrder(array $rows): array
{
    return array_map(static fn (array $row): string => $row['period_year'].'/'.$row['leave_type_id'], $rows);
}

it('reads another employee\'s balances with the view key, ordered by year descending then type code (AC-25)', function () {
    $employee = LeaveSeed::employee('gb-employee');
    $b = LeaveSeed::type('GB-B');
    $a = LeaveSeed::type('GB-A');

    LeaveSeed::balance($employee, $b, ['period_year' => 2026, 'entitled' => '10.0000', 'available' => '10.0000']);
    LeaveSeed::balance($employee, $a, ['period_year' => 2026, 'entitled' => '5.5000', 'taken' => '1.0000', 'pending' => '0.5000', 'adjusted' => '-1.0000', 'available' => '3.0000']);
    LeaveSeed::balance($employee, $a, ['period_year' => 2027, 'entitled' => '20.0000', 'available' => '20.0000']);
    LeaveSeed::balance(LeaveSeed::employee('gb-other'), $a, ['period_year' => 2026]);

    $viewer = LeaveSeed::actor('gb-viewer', [LeavePermissions::VIEW]);
    $rows = leaveGbRead($employee, $viewer);

    expect(leaveGbOrder($rows))->toBe(['2027/'.$a, '2026/'.$a, '2026/'.$b])
        ->and(array_keys($rows[1]))->toBe(['leave_type_id', 'period_year', 'entitled', 'adjusted', 'taken', 'pending', 'available'])
        ->and($rows[1])->toBe([
            'leave_type_id' => $a, 'period_year' => 2026, 'entitled' => '5.5000', 'adjusted' => '-1.0000',
            'taken' => '1.0000', 'pending' => '0.5000', 'available' => '3.0000',
        ]);
});

it('returns nothing for a triple with no row, and filters by type and by year (AC-25)', function () {
    $employee = LeaveSeed::employee('gb-employee');
    $a = LeaveSeed::type('GB-A');
    $b = LeaveSeed::type('GB-B');
    $viewer = LeaveSeed::actor('gb-viewer', [LeavePermissions::VIEW]);

    expect(leaveGbRead($employee, $viewer))->toBe([]);

    LeaveSeed::balance($employee, $a, ['period_year' => 2026]);
    LeaveSeed::balance($employee, $a, ['period_year' => 2027]);
    LeaveSeed::balance($employee, $b, ['period_year' => 2027]);

    expect(leaveGbOrder(leaveGbRead($employee, $viewer, null, $a)))->toBe(['2027/'.$a, '2026/'.$a])
        ->and(leaveGbOrder(leaveGbRead($employee, $viewer, null, null, 2027)))->toBe(['2027/'.$a, '2027/'.$b])
        ->and(leaveGbOrder(leaveGbRead($employee, $viewer, null, $b, 2026)))->toBe([]);
});

it('keeps the balances of a deactivated type readable, and the same row after reactivation (AC-25, Q-8)', function () {
    $employee = LeaveSeed::employee('gb-employee');
    $type = LeaveSeed::type('GB-OFF');
    $viewer = LeaveSeed::actor('gb-viewer', [LeavePermissions::VIEW]);

    LeaveSeed::balance($employee, $type, ['entitled' => '4.0000', 'available' => '4.0000']);

    $active = leaveGbRead($employee, $viewer);

    LeaveSeed::connection()->table('leave_types')->where('id', $type)->update(['is_active' => false]);

    $inactive = leaveGbRead($employee, $viewer);

    LeaveSeed::connection()->table('leave_types')->where('id', $type)->update(['is_active' => true]);

    expect($inactive)->toHaveCount(1)
        ->and($inactive)->toBe($active)
        ->and(leaveGbRead($employee, $viewer))->toBe($active);
});

it('lets an employee read their own balance with the request key at the stated branch, and not with view alone (AC-25, AC-11)', function () {
    $x = LeaveSeed::branch();
    $y = LeaveSeed::branch();
    $type = LeaveSeed::type('GB-A');
    $own = LeaveSeed::actor('gb-own', [LeavePermissions::REQUEST], $x);
    $viewOnly = LeaveSeed::actor('gb-viewonly', [LeavePermissions::VIEW]);

    LeaveSeed::balance($own, $type);
    LeaveSeed::balance($viewOnly, $type);

    expect(leaveGbRead($own, $own, $x))->toHaveCount(1);

    // At another branch, or at none, or at a malformed one: not permitted, and nothing is learned.
    foreach ([$y, null, 'not-a-branch', 7] as $branch) {
        $refused = HrRefusals::expect(HrRefusal::NotPermitted, fn () => leaveGbRead($own, $own, $branch));

        expect($refused->context)->toBe(['permission' => LeavePermissions::REQUEST]);
    }

    // The view key is for another's balance: it does not open one's own.
    $refused = HrRefusals::expect(HrRefusal::NotPermitted, fn () => leaveGbRead($viewOnly, $viewOnly, $x));

    expect($refused->context)->toBe(['permission' => LeavePermissions::REQUEST]);

    // A company-wide request holder reads their own at any branch.
    $wide = LeaveSeed::actor('gb-wide', [LeavePermissions::REQUEST]);

    expect(leaveGbRead($wide, $wide, $y))->toBe([]);
});

it('refuses an employee holding only the request key for a colleague, and a view holder is unaffected by the branch (AC-25)', function () {
    $x = LeaveSeed::branch();
    $colleague = LeaveSeed::employee('gb-colleague');
    $own = LeaveSeed::actor('gb-own', [LeavePermissions::REQUEST]);

    $refused = HrRefusals::expect(HrRefusal::NotPermitted, fn () => leaveGbRead($colleague, $own, $x));

    expect($refused->context)->toBe(['permission' => LeavePermissions::VIEW]);

    $viewer = LeaveSeed::actor('gb-viewer', [LeavePermissions::VIEW]);

    expect(leaveGbRead($colleague, $viewer))->toBe([])
        ->and(leaveGbRead($colleague, $viewer, 'whatever'))->toBe([]);
});

it('reads the balances of a soft-deleted employee with the view key: a leaver\'s history stays readable (AC-25, W-3)', function () {
    $viewer = LeaveSeed::actor('gb-viewer', [LeavePermissions::VIEW]);
    $leaver = LeaveSeed::employee('gb-leaver');
    $type = LeaveSeed::type('GB-LV');

    LeaveSeed::balance($leaver, $type, ['entitled' => '8.0000', 'available' => '8.0000']);
    LeaveSeed::connection()->table('employees')->where('id', $leaver)->update(['deleted_at' => LeaveSeed::NOW]);

    $rows = leaveGbRead($leaver, $viewer);

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['available'])->toBe('8.0000')
        // Control: an id that names no employee at all is still not found.
        ->and(HrRefusals::capture(fn () => leaveGbRead('01HZZZZZZZZZZZZZZZZZZZZZZZ', $viewer))->reason)->toBe(HrRefusal::NotFound);
});

it('answers not_found for an id that names no employee and validation for a malformed input (AC-25)', function () {
    $viewer = LeaveSeed::actor('gb-viewer', [LeavePermissions::VIEW]);

    HrRefusals::expect(HrRefusal::NotFound, fn () => leaveGbRead('01HZZZZZZZZZZZZZZZZZZZZZZZ', $viewer));

    foreach ([
        ['not-an-id', null, null, 'employee_id'],
        [LeaveSeed::employee('gb-ok'), 'not-an-id', null, 'leave_type_id'],
        [LeaveSeed::employee('gb-ok2'), null, '2026', 'period_year'],
        [LeaveSeed::employee('gb-ok3'), null, 1999, 'period_year'],
        [LeaveSeed::employee('gb-ok4'), null, 10000, 'period_year'],
    ] as [$employee, $type, $year, $field]) {
        $refused = HrRefusals::expect(HrRefusal::Validation, fn () => leaveGbRead($employee, $viewer, null, $type, $year));

        expect($refused->field)->toBe($field);
    }
});

it('refuses a caller with neither key before reading anything, a malformed id included (AC-11)', function () {
    $nobody = LeaveSeed::nobody();

    foreach (['01HZZZZZZZZZZZZZZZZZZZZZZZ', 'not-an-id', $nobody] as $employee) {
        $refused = HrRefusals::expect(HrRefusal::NotPermitted, fn () => leaveGbRead($employee, $nobody, LeaveSeed::branch()));

        expect($refused->context['permission'])->toBeIn([LeavePermissions::REQUEST, LeavePermissions::VIEW]);
    }

    expect(HrRefusals::capture(fn () => leaveGbRead('01HZZZZZZZZZZZZZZZZZZZZZZZ', null))->reason)->toBe(HrRefusal::NotPermitted)
        ->and(HrSeed::audit())->toBe([]);
});

it('writes nothing and no audit row (AC-63)', function () {
    $employee = LeaveSeed::employee('gb-employee');
    $type = LeaveSeed::type('GB-A');
    $viewer = LeaveSeed::actor('gb-viewer', [LeavePermissions::VIEW]);

    LeaveSeed::balance($employee, $type);

    $before = [LeaveSeed::snapshot('leave_balances'), LeaveSeed::count('leave_ledger_entries')];

    leaveGbRead($employee, $viewer);

    expect([LeaveSeed::snapshot('leave_balances'), LeaveSeed::count('leave_ledger_entries')])->toBe($before)
        ->and(HrSeed::audit())->toBe([]);
});
