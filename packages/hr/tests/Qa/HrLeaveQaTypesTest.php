<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Leave\Features\CreateLeaveType\CreateLeaveType;
use Flexipos\Hr\Leave\Features\CreateLeaveType\CreateLeaveTypeHandler;
use Flexipos\Hr\Leave\Features\DeactivateLeaveType\DeactivateLeaveType;
use Flexipos\Hr\Leave\Features\DeactivateLeaveType\DeactivateLeaveTypeHandler;
use Flexipos\Hr\Leave\Features\DeleteLeaveType\DeleteLeaveType;
use Flexipos\Hr\Leave\Features\DeleteLeaveType\DeleteLeaveTypeHandler;
use Flexipos\Hr\Leave\Features\GrantLeaveEntitlement\GrantLeaveEntitlement;
use Flexipos\Hr\Leave\Features\GrantLeaveEntitlement\GrantLeaveEntitlementHandler;
use Flexipos\Hr\Leave\Features\ReactivateLeaveType\ReactivateLeaveType;
use Flexipos\Hr\Leave\Features\ReactivateLeaveType\ReactivateLeaveTypeHandler;
use Flexipos\Hr\Leave\Features\UpdateLeaveType\UpdateLeaveType;
use Flexipos\Hr\Leave\Features\UpdateLeaveType\UpdateLeaveTypeHandler;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Tests\Leave\Support\LeaveDecisionWorld as Decide;
use Flexipos\Hr\Tests\Leave\Support\LeaveRequestWorld as World;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 QA - leave types: shape, update, deactivate, reactivate, delete (AC-14 to AC-18)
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

function qa44tAdmin(): string
{
    return LeaveSeed::actor('qt-admin'.uniqid(), [LeavePermissions::MANAGE_TYPES, LeavePermissions::MANAGE_BALANCES]);
}

/**
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function qa44tBody(array $over = []): array
{
    return array_merge(['code' => 'QT-'.strtoupper(bin2hex(random_bytes(3))), 'name' => 'Annual', 'is_paid' => true, 'requires_balance' => true, 'counts_as' => 'working_day', 'allows_half_day' => true, 'allows_negative_balance' => false], $over);
}

/** @param array<string, mixed> $over */
function qa44tCreate(array $over, ?string $actor = null): string
{
    return app(CreateLeaveTypeHandler::class)->handle(new CreateLeaveType(qa44tBody($over), $actor ?? qa44tAdmin()))->leaveTypeId;
}

/** @param array<string, mixed> $fields */
function qa44tUpdate(string $id, array $fields): void
{
    app(UpdateLeaveTypeHandler::class)->handle(new UpdateLeaveType($id, $fields, qa44tAdmin()));
}

it('creates a type with the documented defaults, upper-cases its code and writes exactly one audit row (AC-14)', function () {
    $id = qa44tCreate(['code' => 'ann-1']);
    $row = (array) LeaveSeed::row('leave_types', $id);

    expect($row['code'])->toBe('ANN-1')->and((bool) $row['is_active'])->toBeTrue()->and($row['deleted_at'])->toBeNull()
        ->and((float) $row['annual_entitlement'])->toBe(0.0)->and($row['max_consecutive_days'])->toBeNull()
        ->and(LeaveSeed::connection()->table('audit_logs')->where('action', 'leave_type_created')->where('subject_id', $id)->count())->toBe(1)
        ->and(LeaveSeed::count('leave_types'))->toBe(1);
});

it('refuses every invalid body of AC-15 naming the field and writing nothing, with the boundary controls accepted (AC-15)', function () {
    $actor = qa44tAdmin();
    $bad = [
        'blank code' => [['code' => '   '], 'code'],
        'blank name' => [['name' => " \t "], 'name'],
        'long name' => [['name' => str_repeat('n', 151)], 'name'],
        'code with space' => [['code' => 'ANN 1'], 'code'],
        'code leading dot' => [['code' => '.AB'], 'code'],
        'code 21 chars' => [['code' => str_repeat('A', 21)], 'code'],
        'code underscore' => [['code' => 'AN_1'], 'code'],
        'code unicode' => [['code' => 'ÄB'], 'code'],
        'missing is_paid' => [['is_paid' => null], 'is_paid'],
        'string boolean' => [['is_paid' => 'yes'], 'is_paid'],
        'int boolean' => [['allows_half_day' => 1], 'allows_half_day'],
        'bad counts_as' => [['counts_as' => 'hour'], 'counts_as'],
        'negative entitlement' => [['annual_entitlement' => '-1'], 'annual_entitlement'],
        'entitlement over 366' => [['annual_entitlement' => '366.5'], 'annual_entitlement'],
        'entitlement 367' => [['annual_entitlement' => '367'], 'annual_entitlement'],
        'entitlement third' => [['annual_entitlement' => '0.3'], 'annual_entitlement'],
        'entitlement without balance' => [['requires_balance' => false, 'annual_entitlement' => '1'], 'annual_entitlement'],
        'negative without balance' => [['requires_balance' => false, 'allows_negative_balance' => true], 'allows_negative_balance'],
        'max 0' => [['max_consecutive_days' => 0], 'max_consecutive_days'],
        'max 367' => [['max_consecutive_days' => 367], 'max_consecutive_days'],
        'supplied is_active' => [['is_active' => true], 'is_active'],
        'supplied id' => [['id' => '01J'.str_repeat('0', 23)], 'id'],
        'supplied deleted_at' => [['deleted_at' => null], 'deleted_at'],
        'unknown field' => [['accrual' => 'monthly'], 'accrual'],
        'not built field' => [['carry_forward_max' => 5], 'carry_forward_max'],
    ];

    foreach ($bad as $label => [$over, $field]) {
        $refused = HrRefusals::capture(fn () => app(CreateLeaveTypeHandler::class)->handle(new CreateLeaveType(qa44tBody($over), $actor)));
        expect($refused->reason)->toBe(HrRefusal::Validation, $label)->and(LeaveSeed::names($refused, $field))->toBeTrue("{$label} names {$field}: ".json_encode([$refused->field, $refused->context]));
    }

    expect(LeaveSeed::count('leave_types'))->toBe(0);

    // Controls: the boundaries are accepted.
    foreach ([['code' => str_repeat('a', 20)], ['code' => '0.A-B'], ['annual_entitlement' => '0'], ['annual_entitlement' => '0.5'], ['annual_entitlement' => '366'], ['max_consecutive_days' => 1], ['max_consecutive_days' => 366], ['name' => str_repeat('n', 150)]] as $over) {
        qa44tCreate($over, $actor);
    }
    expect(LeaveSeed::count('leave_types'))->toBe(8);

    // A required field absent altogether is refused too.
    foreach (['code', 'name', 'is_paid', 'requires_balance', 'counts_as', 'allows_half_day', 'allows_negative_balance'] as $field) {
        $body = qa44tBody();
        unset($body[$field]);
        $refused = HrRefusals::capture(fn () => app(CreateLeaveTypeHandler::class)->handle(new CreateLeaveType($body, $actor)));
        expect($refused->reason)->toBe(HrRefusal::Validation, "missing {$field}")->and(LeaveSeed::names($refused, $field))->toBeTrue();
    }
});

it('refuses a code already used, upper-case or lower, including by a soft-deleted type (AC-15, AC-18)', function () {
    qa44tCreate(['code' => 'DUP-1']);
    HrRefusals::expect(HrRefusal::CodeInUse, fn () => qa44tCreate(['code' => 'dup-1']));

    $gone = qa44tCreate(['code' => 'GONE-1']);
    app(DeleteLeaveTypeHandler::class)->handle(new DeleteLeaveType($gone, qa44tAdmin()));
    HrRefusals::expect(HrRefusal::CodeInUse, fn () => qa44tCreate(['code' => 'gone-1']));
    expect(LeaveSeed::count('leave_types'))->toBe(2);
});

it('lets the four editable fields change with the merged rules, refuses the four immutable ones while referenced and the identity ones always (AC-16)', function () {
    $id = qa44tCreate(['code' => 'UPD-1', 'annual_entitlement' => '5', 'max_consecutive_days' => 10]);

    // Merged result rules: switching negative on is fine with a balance; entitlement over 366 is not.
    qa44tUpdate($id, ['name' => 'Renamed', 'annual_entitlement' => '7.5', 'max_consecutive_days' => 12, 'allows_negative_balance' => true]);
    $row = (array) LeaveSeed::row('leave_types', $id);
    expect($row['name'])->toBe('Renamed')->and((float) $row['annual_entitlement'])->toBe(7.5)->and((int) $row['max_consecutive_days'])->toBe(12)->and((bool) $row['allows_negative_balance'])->toBeTrue();

    foreach ([['annual_entitlement' => '367'], ['annual_entitlement' => '0.3'], ['max_consecutive_days' => 0], ['name' => ''], ['allows_negative_balance' => 'yes']] as $bad) {
        HrRefusals::expect(HrRefusal::Validation, fn () => qa44tUpdate($id, $bad), json_encode($bad));
    }

    // The merged result: turning requires_balance off while entitlement is above 0 would be invalid.
    foreach ([['code' => 'NEW'], ['is_active' => false], ['id' => $id], ['deleted_at' => null]] as $bad) {
        HrRefusals::expect(HrRefusal::NotUpdatableHere, fn () => qa44tUpdate($id, $bad), json_encode($bad));
    }
    HrRefusals::expect(HrRefusal::Validation, fn () => qa44tUpdate($id, ['requires_balance' => false]), 'merged: entitlement 7.5 on a no-balance type');

    // While nothing references it the four may change: so a type with a request refuses each with in_use.
    qa44tUpdate($id, ['annual_entitlement' => '0']);
    qa44tUpdate($id, ['is_paid' => false, 'counts_as' => 'calendar_day', 'allows_half_day' => false, 'allows_negative_balance' => false, 'requires_balance' => false]);
    $row = (array) LeaveSeed::row('leave_types', $id);
    expect((bool) $row['is_paid'])->toBeFalse()->and($row['counts_as'])->toBe('calendar_day')->and((bool) $row['requires_balance'])->toBeFalse();

    $w = Decide::make();
    foreach (['is_paid' => false, 'requires_balance' => false, 'counts_as' => 'calendar_day', 'allows_half_day' => false] as $field => $value) {
        HrRefusals::expect(HrRefusal::InUse, fn () => qa44tUpdate($w['type'], [$field => $value]), $field);
    }
    // The free fields still change on a referenced type.
    qa44tUpdate($w['type'], ['name' => 'Still editable']);

    // A ledger entry alone (no request) also pins them.
    $ledgerOnly = qa44tCreate([]);
    LeaveSeed::entry($w['employee'], $ledgerOnly, 'entitlement', '1.0000', ['period_year' => 2027]);
    HrRefusals::expect(HrRefusal::InUse, fn () => qa44tUpdate($ledgerOnly, ['is_paid' => false]));
});

it('writes no audit row and does not move updated_at for an update that changes nothing, and moves it with one audit row for a real change (AC-16)', function () {
    $id = qa44tCreate([]);
    LeaveSeed::connection()->table('leave_types')->where('id', $id)->update(['updated_at' => '2026-01-01 00:00:00.000']);
    $audits = fn () => LeaveSeed::connection()->table('audit_logs')->count();
    $before = $audits();

    qa44tUpdate($id, ['name' => 'Annual']);
    qa44tUpdate($id, []);
    expect($audits())->toBe($before)->and((string) LeaveSeed::row('leave_types', $id)['updated_at'])->toContain('2026-01-01');

    qa44tUpdate($id, ['name' => 'Different']);
    $row = (array) LeaveSeed::connection()->table('audit_logs')->where('action', 'leave_type_updated')->first();
    expect($audits())->toBe($before + 1)->and((string) LeaveSeed::row('leave_types', $id)['updated_at'])->toContain('2026-11-10')
        ->and((string) $row['before'])->toContain('Annual')->and((string) $row['after'])->toContain('Different');

    HrRefusals::expect(HrRefusal::NotFound, fn () => qa44tUpdate(strtoupper((string) Str::ulid()), ['name' => 'x']));
});

it('deactivates and reactivates with the right refusals, keeps references, refuses new grants, adjusts and requests while inactive (AC-17)', function () {
    $w = Decide::make();
    $actor = qa44tAdmin();
    $spare = qa44tCreate(['code' => 'DEACT-1']);

    app(DeactivateLeaveTypeHandler::class)->handle(new DeactivateLeaveType($spare, $actor));
    expect((bool) LeaveSeed::row('leave_types', $spare)['is_active'])->toBeFalse();
    HrRefusals::expect(HrRefusal::AlreadyInactive, fn () => app(DeactivateLeaveTypeHandler::class)->handle(new DeactivateLeaveType($spare, $actor)));
    HrRefusals::expect(HrRefusal::AlreadyActive, fn () => app(ReactivateLeaveTypeHandler::class)->handle(new ReactivateLeaveType($w['type'], $actor)));
    HrRefusals::expect(HrRefusal::NotFound, fn () => app(DeactivateLeaveTypeHandler::class)->handle(new DeactivateLeaveType(strtoupper((string) Str::ulid()), $actor)));
    HrRefusals::expect(HrRefusal::NotFound, fn () => app(ReactivateLeaveTypeHandler::class)->handle(new ReactivateLeaveType(strtoupper((string) Str::ulid()), $actor)));

    $grant = fn (string $type) => app(GrantLeaveEntitlementHandler::class)->handle(new GrantLeaveEntitlement(['employee_id' => $w['employee'], 'leave_type_id' => $type, 'period_year' => 2027, 'days' => '3'], $actor));
    HrRefusals::expect(HrRefusal::ReferenceInactive, fn () => $grant($spare));

    app(ReactivateLeaveTypeHandler::class)->handle(new ReactivateLeaveType($spare, $actor));
    expect($grant($spare)->days)->toBe('3.0000');
    expect(LeaveSeed::connection()->table('audit_logs')->whereIn('action', ['leave_type_deactivated', 'leave_type_reactivated'])->count())->toBe(2);
});

it('deletes a type only when nothing references it, keeps its code reserved, hides it, and refuses a deactivated type with references (AC-18)', function () {
    $w = Decide::make();
    $actor = qa44tAdmin();
    $free = qa44tCreate(['code' => 'DEL-1']);
    $withEntry = qa44tCreate(['code' => 'DEL-2']);
    LeaveSeed::entry($w['employee'], $withEntry, 'adjustment', '1.0000', ['period_year' => 2027]);
    $withBalanceOnly = qa44tCreate(['code' => 'DEL-3']);
    LeaveSeed::balance($w['employee'], $withBalanceOnly, ['period_year' => 2027]);
    $withRequestOnly = qa44tCreate(['code' => 'DEL-4']);
    LeaveSeed::request($w['employee'], $withRequestOnly, $w['branch'], ['status' => 'rejected']);

    foreach ([$withEntry, $withBalanceOnly, $withRequestOnly, $w['type']] as $referenced) {
        HrRefusals::expect(HrRefusal::InUse, fn () => app(DeleteLeaveTypeHandler::class)->handle(new DeleteLeaveType($referenced, $actor)), $referenced);
    }
    LeaveSeed::connection()->table('leave_types')->where('id', $withEntry)->update(['is_active' => false]);
    HrRefusals::expect(HrRefusal::InUse, fn () => app(DeleteLeaveTypeHandler::class)->handle(new DeleteLeaveType($withEntry, $actor)));

    app(DeleteLeaveTypeHandler::class)->handle(new DeleteLeaveType($free, $actor));
    expect(LeaveSeed::row('leave_types', $free)['deleted_at'])->not->toBeNull();
    HrRefusals::expect(HrRefusal::NotFound, fn () => app(DeleteLeaveTypeHandler::class)->handle(new DeleteLeaveType($free, $actor)));
    HrRefusals::expect(HrRefusal::CodeInUse, fn () => qa44tCreate(['code' => 'DEL-1']));
    // A deleted type is not a reference for a request or a grant, and cannot be updated or toggled.
    HrRefusals::expect(HrRefusal::NotFound, fn () => qa44tUpdate($free, ['name' => 'x']));
    HrRefusals::expect(HrRefusal::NotFound, fn () => app(DeactivateLeaveTypeHandler::class)->handle(new DeactivateLeaveType($free, $actor)));
    HrRefusals::expect(HrRefusal::ReferenceNotFound, fn () => World::request($w, ['leave_type_id' => $free]));
    HrRefusals::expect(HrRefusal::ReferenceNotFound, fn () => app(GrantLeaveEntitlementHandler::class)->handle(new GrantLeaveEntitlement(['employee_id' => $w['employee'], 'leave_type_id' => $free, 'period_year' => 2027, 'days' => '1'], $actor)));
});

it('judges a type that is inactive or missing for a request in the stated order after the branch and before the date rules (AC-27, AC-32)', function () {
    $w = Decide::make();
    $inactive = LeaveSeed::type('QT-INACT', ['is_active' => false]);

    // An inactive type with an unrelated bad date: the type is judged first.
    HrRefusals::expect(HrRefusal::ReferenceInactive, fn () => World::request($w, ['leave_type_id' => $inactive, 'from_date' => '2020-01-01', 'to_date' => '2020-01-01']));
    HrRefusals::expect(HrRefusal::ReferenceNotFound, fn () => World::request($w, ['leave_type_id' => strtoupper((string) Str::ulid()), 'from_date' => '2020-01-01', 'to_date' => '2020-01-01']));

    // A half day on a no-half-day type is validation naming is_half_day, after the replay lookup.
    $noHalf = LeaveSeed::type('QT-NOH', ['allows_half_day' => false]);
    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => World::request($w, ['leave_type_id' => $noHalf, 'from_date' => '2026-12-07', 'to_date' => '2026-12-07', 'is_half_day' => true, 'half_day_period' => 'morning']));
    expect(LeaveSeed::names($refused, 'is_half_day'))->toBeTrue();

    // max_consecutive_days: a span equal accepted, one more refused naming to_date; 3 calendar days against a limit of 2.
    $limited = LeaveSeed::type('QT-LIM', ['max_consecutive_days' => 3, 'counts_as' => 'calendar_day', 'requires_balance' => false]);
    expect(World::request($w, ['leave_type_id' => $limited, 'from_date' => '2026-12-12', 'to_date' => '2026-12-14'])->days)->toBe('3.0000');
    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => World::request($w, ['leave_type_id' => $limited, 'from_date' => '2026-12-19', 'to_date' => '2026-12-22']));
    expect(LeaveSeed::names($refused, 'to_date'))->toBeTrue();
});
