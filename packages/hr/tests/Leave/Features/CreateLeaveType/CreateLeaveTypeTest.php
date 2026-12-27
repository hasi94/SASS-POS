<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features\CreateLeaveType;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Leave\Features\CreateLeaveType\CreateLeaveType;
use Flexipos\Hr\Leave\Features\CreateLeaveType\CreateLeaveTypeHandler;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Leave\Rows\TypeRows;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Support\HrFailingAudit;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use RuntimeException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 plan step 10 - CreateLeaveType (AC-14, AC-15, AC-64)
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
 * A valid body: the five fields that have no default, and nothing else.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function leaveCtBody(array $overrides = []): array
{
    return array_merge([
        'code' => 'ann-1', 'name' => 'Annual leave', 'is_paid' => true, 'requires_balance' => true,
        'counts_as' => 'working_day', 'allows_half_day' => true, 'allows_negative_balance' => false,
    ], $overrides);
}

/**
 * @param  array<array-key, mixed>  $fields
 */
function leaveCtCreate(array $fields, ?string $actor = null): string
{
    return app(CreateLeaveTypeHandler::class)->handle(
        new CreateLeaveType($fields, $actor ?? LeaveSeed::actor('creator'.uniqid(), [LeavePermissions::MANAGE_TYPES])),
    )->leaveTypeId;
}

it('has no type before anything is created, and creates an active one with the entitlement 0, no limit and one audit row (AC-14)', function () {
    expect(LeaveSeed::count('leave_types'))->toBe(0);

    $actor = LeaveSeed::actor('creator', [LeavePermissions::MANAGE_TYPES]);

    $id = leaveCtCreate(leaveCtBody(['code' => 'ann-1', 'name' => '  Annual leave  ']), $actor);

    expect(LeaveSeed::row('leave_types', $id))->toMatchArray([
        'code' => 'ANN-1',
        'name' => 'Annual leave',
        'is_paid' => 1,
        'requires_balance' => 1,
        'counts_as' => 'working_day',
        'allows_half_day' => 1,
        'allows_negative_balance' => 0,
        'max_consecutive_days' => null,
        'is_active' => 1,
        'deleted_at' => null,
    ])->and((float) LeaveSeed::row('leave_types', $id)['annual_entitlement'])->toBe(0.0);

    $audit = HrSeed::onlyAuditRow();

    expect($audit['module'])->toBe('hr')
        ->and($audit['action'])->toBe('leave_type_created')
        ->and($audit['subject_type'])->toBe('leave_type')
        ->and($audit['subject_id'])->toBe($id)
        ->and($audit['actor_id'])->toBe($actor)
        ->and($audit['before'])->toBeNull()
        ->and($audit['after']['code'])->toBe('ANN-1')
        ->and($audit['after']['annual_entitlement'])->toBe('0.0000')
        ->and($audit['after']['counts_as'])->toBe('working_day');
});

it('stores the optional entitlement and longest request when given', function () {
    $id = leaveCtCreate(leaveCtBody(['code' => 'cal-1', 'counts_as' => 'calendar_day', 'annual_entitlement' => '14.5', 'max_consecutive_days' => 10, 'allows_negative_balance' => true, 'is_paid' => false]));

    expect(LeaveSeed::row('leave_types', $id))->toMatchArray(['counts_as' => 'calendar_day', 'max_consecutive_days' => 10, 'allows_negative_balance' => 1, 'is_paid' => 0])
        ->and((float) LeaveSeed::row('leave_types', $id)['annual_entitlement'])->toBe(14.5);
});

it('refuses a missing field that has no default, naming it, and writes nothing (AC-14)', function (string $field) {
    $body = leaveCtBody();
    unset($body[$field]);

    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => leaveCtCreate($body));

    expect($refused->field)->toBe($field)
        ->and(LeaveSeed::count('leave_types'))->toBe(0)
        ->and(HrSeed::audit())->toBe([]);
})->with(['code', 'name', 'is_paid', 'requires_balance', 'counts_as', 'allows_half_day', 'allows_negative_balance']);

it('refuses invalid input naming the field, writes nothing, and never echoes what was sent (AC-15)', function (array $override, string $field) {
    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => leaveCtCreate(leaveCtBody($override)));

    expect($refused->field === $field || in_array($field, (array) ($refused->context['fields'] ?? []), true))->toBeTrue("named [{$refused->field}] not [{$field}]")
        ->and(LeaveSeed::count('leave_types'))->toBe(0)
        ->and(HrSeed::audit())->toBe([])
        ->and($refused->getMessage())->not->toContain('SECRET');
})->with([
    'blank code' => [['code' => '   '], 'code'],
    'blank name' => [['name' => "  \t "], 'name'],
    '151-character name' => [['name' => str_repeat('n', 151)], 'name'],
    'code with a space' => [['code' => 'ANN 1'], 'code'],
    'code starting with a dot' => [['code' => '.AB'], 'code'],
    '21-character code' => [['code' => str_repeat('A', 21)], 'code'],
    'is_paid as a string' => [['is_paid' => 'yes'], 'is_paid'],
    'requires_balance as a number' => [['requires_balance' => 1], 'requires_balance'],
    'counts_as outside the set' => [['counts_as' => 'hourly'], 'counts_as'],
    'entitlement 0.3' => [['annual_entitlement' => 0.3], 'annual_entitlement'],
    'entitlement 366.5' => [['annual_entitlement' => 366.5], 'annual_entitlement'],
    'entitlement negative' => [['annual_entitlement' => -0.5], 'annual_entitlement'],
    'entitlement on a type with no balance' => [['requires_balance' => false, 'annual_entitlement' => 5], 'annual_entitlement'],
    'negative allowance on a type with no balance' => [['requires_balance' => false, 'allows_negative_balance' => true], 'allows_negative_balance'],
    'max consecutive 0' => [['max_consecutive_days' => 0], 'max_consecutive_days'],
    'max consecutive 367' => [['max_consecutive_days' => 367], 'max_consecutive_days'],
    'is_active supplied' => [['is_active' => false], 'is_active'],
    'id supplied' => [['id' => '01HZZZZZZZZZZZZZZZZZZZZZZZ'], 'id'],
    'deleted_at supplied' => [['deleted_at' => '2026-01-01'], 'deleted_at'],
    'unknown field' => [['colour' => 'SECRET'], 'colour'],
]);

it('accepts every boundary the refusals sit beside (the controls of AC-15)', function () {
    $twenty = leaveCtCreate(leaveCtBody(['code' => str_repeat('a', 20), 'name' => str_repeat('n', 150)]));
    $zero = leaveCtCreate(leaveCtBody(['code' => 'E0', 'annual_entitlement' => 0]));
    $half = leaveCtCreate(leaveCtBody(['code' => 'E05', 'annual_entitlement' => 0.5]));
    $full = leaveCtCreate(leaveCtBody(['code' => 'E366', 'annual_entitlement' => 366]));
    $one = leaveCtCreate(leaveCtBody(['code' => 'M1', 'max_consecutive_days' => 1]));
    $most = leaveCtCreate(leaveCtBody(['code' => 'M366', 'max_consecutive_days' => 366]));
    $noBalance = leaveCtCreate(leaveCtBody(['code' => 'NB', 'requires_balance' => false, 'is_paid' => false]));

    expect(LeaveSeed::row('leave_types', $twenty))->toMatchArray(['code' => str_repeat('A', 20)])
        ->and((float) LeaveSeed::row('leave_types', $zero)['annual_entitlement'])->toBe(0.0)
        ->and((float) LeaveSeed::row('leave_types', $half)['annual_entitlement'])->toBe(0.5)
        ->and((float) LeaveSeed::row('leave_types', $full)['annual_entitlement'])->toBe(366.0)
        ->and(LeaveSeed::row('leave_types', $one)['max_consecutive_days'])->toBe(1)
        ->and(LeaveSeed::row('leave_types', $most)['max_consecutive_days'])->toBe(366)
        ->and(LeaveSeed::row('leave_types', $noBalance)['requires_balance'])->toBe(0);
});

it('refuses a code held by a live or a soft-deleted type, and accepts a fresh one (AC-15)', function () {
    LeaveSeed::type('LIVE1');
    LeaveSeed::type('GONE1', ['deleted_at' => LeaveSeed::NOW]);

    HrRefusals::expect(HrRefusal::CodeInUse, fn () => leaveCtCreate(leaveCtBody(['code' => 'live1'])));
    HrRefusals::expect(HrRefusal::CodeInUse, fn () => leaveCtCreate(leaveCtBody(['code' => 'GONE1'])));

    expect(LeaveSeed::count('leave_types'))->toBe(2)
        ->and(HrSeed::audit())->toBe([]);

    leaveCtCreate(leaveCtBody(['code' => 'FRESH1']));

    expect(LeaveSeed::count('leave_types'))->toBe(3);
});

it('maps the unique index to code_in_use when a racing pre-check sees nothing (the backstop)', function () {
    LeaveSeed::type('RACE1');

    // A pre-check blind to the winner, as a concurrent create would leave it.
    app()->bind(TypeRows::class, fn () => new class(app(TenantConnection::class)) extends TypeRows
    {
        public function byCodeShared(string $code): ?object
        {
            return null;
        }
    });

    $refused = HrRefusals::expect(HrRefusal::CodeInUse, fn () => leaveCtCreate(leaveCtBody(['code' => 'race1'])));

    expect($refused->field)->toBe('code')
        ->and(LeaveSeed::count('leave_types'))->toBe(1)
        ->and(HrSeed::audit())->toBe([])
        ->and(LeaveSeed::connection()->transactionLevel())->toBe(0);
});

it('refuses a caller without the key before it reads anything, even a malformed body (AC-11)', function () {
    $refused = HrRefusals::expect(HrRefusal::NotPermitted, fn () => leaveCtCreate(['colour' => 'SECRET'], LeaveSeed::actor('viewer', [LeavePermissions::VIEW])));

    expect($refused->context)->toBe(['permission' => LeavePermissions::MANAGE_TYPES])
        ->and(LeaveSeed::count('leave_types'))->toBe(0);
});

it('persists neither the type nor the audit row when the audit write fails after them (AC-64)', function () {
    $actor = LeaveSeed::actor('creator', [LeavePermissions::MANAGE_TYPES]);

    expect(fn () => HrFailingAudit::during(fn () => leaveCtCreate(leaveCtBody(), $actor)))->toThrow(RuntimeException::class)
        ->and(LeaveSeed::count('leave_types'))->toBe(0)
        ->and(HrSeed::audit())->toBe([])
        ->and(LeaveSeed::connection()->transactionLevel())->toBe(0);

    // The control: without the forced failure both persist.
    leaveCtCreate(leaveCtBody(), $actor);

    expect(LeaveSeed::count('leave_types'))->toBe(1)
        ->and(HrSeed::audit())->toHaveCount(1);
});
