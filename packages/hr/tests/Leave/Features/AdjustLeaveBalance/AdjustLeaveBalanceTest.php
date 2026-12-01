<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features\AdjustLeaveBalance;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Leave\Features\AdjustLeaveBalance\AdjustLeaveBalance;
use Flexipos\Hr\Leave\Features\AdjustLeaveBalance\AdjustLeaveBalanceHandler;
use Flexipos\Hr\Leave\Features\AdjustLeaveBalance\AdjustLeaveBalanceResult;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceLockProbe;
use Flexipos\Hr\Tests\Attendance\Support\LockMarkingGrammar;
use Flexipos\Hr\Tests\Leave\Support\LeaveLedgerCheck;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Support\HrFailingAudit;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use RuntimeException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 plan step 11 - AdjustLeaveBalance (AC-23, AC-24, AC-64; lock probe)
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
 * @param  array<string, mixed>  $type
 * @return array{employee: string, actor: string, type: string}
 */
function leaveAdWorld(array $type = []): array
{
    return [
        'employee' => LeaveSeed::employee('ad-employee'.uniqid()),
        'actor' => LeaveSeed::actor('ad-actor'.uniqid(), [LeavePermissions::MANAGE_BALANCES]),
        'type' => LeaveSeed::type('AD-A'.uniqid(), $type),
    ];
}

/**
 * @param  array<string, mixed>  $fields
 */
function leaveAdAdjust(array $fields, ?string $actor): AdjustLeaveBalanceResult
{
    return app(AdjustLeaveBalanceHandler::class)->handle(new AdjustLeaveBalance($fields, $actor));
}

/**
 * @param  array<string, string>  $w
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function leaveAdBody(array $w, array $over = []): array
{
    return array_merge(['employee_id' => $w['employee'], 'leave_type_id' => $w['type'], 'period_year' => 2026, 'days' => 2, 'note' => 'Worked a public holiday'], $over);
}

/**
 * @return array{ledger: int, balances: int, audit: int}
 */
function leaveAdCounts(): array
{
    return ['ledger' => LeaveSeed::count('leave_ledger_entries'), 'balances' => LeaveSeed::count('leave_balances'), 'audit' => LeaveSeed::count('audit_logs')];
}

/**
 * @param  array<string, string>  $w
 */
function leaveAdAvailable(array $w): float
{
    return (float) LeaveSeed::connection()->table('leave_balances')->where('employee_id', $w['employee'])->value('available');
}

it('adjusts: one ledger entry with the note and the actor, the balance row created, and one audit row without the note (AC-23)', function () {
    $w = leaveAdWorld();

    $result = leaveAdAdjust(leaveAdBody($w), $w['actor']);

    expect($result->days)->toBe('2.0000')
        ->and(LeaveSeed::row('leave_ledger_entries', $result->entryId))->toMatchArray([
            'employee_id' => $w['employee'], 'leave_type_id' => $w['type'], 'period_year' => 2026, 'kind' => 'adjustment',
            'request_id' => null, 'note' => 'Worked a public holiday', 'created_by' => $w['actor'], 'entitlement_marker' => null,
        ]);

    $balance = LeaveSeed::connection()->table('leave_balances')->first();

    expect((float) $balance->adjusted)->toBe(2.0)
        ->and((float) $balance->available)->toBe(2.0)
        ->and((float) $balance->entitled)->toBe(0.0);

    $audit = HrSeed::onlyAuditRow();
    $encoded = json_encode($audit);

    expect($audit['action'])->toBe('leave_balance_adjusted')
        ->and($audit['subject_type'])->toBe('leave_ledger_entry')
        ->and($audit['subject_id'])->toBe($result->entryId)
        ->and($audit['after'])->toMatchArray(['kind' => 'adjustment', 'days' => '2.0000', 'period_year' => 2026])
        ->and($audit['after'])->not->toHaveKey('note')
        ->and($encoded)->not->toContain('public holiday')
        ->and(LeaveLedgerCheck::mismatches())->toBe([]);
});

it('adds +1 then -1 for adjusted 0 with two entries, and accepts a negative adjustment that leaves exactly zero (AC-23)', function () {
    $w = leaveAdWorld();

    leaveAdAdjust(leaveAdBody($w, ['days' => 1]), $w['actor']);
    leaveAdAdjust(leaveAdBody($w, ['days' => -1]), $w['actor']);

    $balance = LeaveSeed::connection()->table('leave_balances')->first();

    expect((float) $balance->adjusted)->toBe(0.0)
        ->and(LeaveSeed::count('leave_ledger_entries'))->toBe(2)
        ->and(LeaveSeed::count('audit_logs'))->toBe(2);

    leaveAdAdjust(leaveAdBody($w, ['days' => 3]), $w['actor']);
    leaveAdAdjust(leaveAdBody($w, ['days' => -3]), $w['actor']);

    expect(leaveAdAvailable($w))->toBe(0.0)
        ->and(LeaveLedgerCheck::mismatches())->toBe([]);
});

it('refuses a negative adjustment below zero as insufficient_balance with the figures, and a type allowing it succeeds (AC-24)', function () {
    $w = leaveAdWorld();
    $allowing = LeaveSeed::type('AD-NEG'.uniqid(), ['allows_negative_balance' => true]);

    leaveAdAdjust(leaveAdBody($w, ['days' => 2]), $w['actor']);

    $before = leaveAdCounts();
    $refused = HrRefusals::expect(HrRefusal::InsufficientBalance, fn () => leaveAdAdjust(leaveAdBody($w, ['days' => -2.5]), $w['actor']));

    expect($refused->context)->toBe(['available' => '2.0000', 'days' => '-2.5000'])
        ->and(leaveAdCounts())->toBe($before);

    // The control: the same adjustment on a type allowing negative balances takes available below zero.
    leaveAdAdjust(leaveAdBody($w, ['days' => -2.5, 'leave_type_id' => $allowing]), $w['actor']);

    expect((float) LeaveSeed::connection()->table('leave_balances')->where('leave_type_id', $allowing)->value('available'))->toBe(-2.5);
});

it('never refuses a positive adjustment for the balance, even over a negative one that stays below zero (AC-24)', function () {
    $w = leaveAdWorld(['allows_negative_balance' => true]);

    leaveAdAdjust(leaveAdBody($w, ['days' => -5]), $w['actor']);
    leaveAdAdjust(leaveAdBody($w, ['days' => 2]), $w['actor']);

    expect(leaveAdAvailable($w))->toBe(-3.0);
});

it('judges the balance from the ledger and not from a stored row that has drifted (AC-20)', function () {
    $w = leaveAdWorld();

    leaveAdAdjust(leaveAdBody($w, ['days' => 1]), $w['actor']);

    // A planted drifted cache: the stored row says 100 available while the ledger says 1.
    LeaveSeed::connection()->table('leave_balances')->update(['available' => '100.0000']);

    HrRefusals::expect(HrRefusal::InsufficientBalance, fn () => leaveAdAdjust(leaveAdBody($w, ['days' => -2]), $w['actor']));
});

it('refuses each bad input with its own reason and writes nothing, and the control succeeds (AC-24)', function (array $over, HrRefusal $reason, string $field) {
    $w = leaveAdWorld();
    $before = leaveAdCounts();

    $refused = HrRefusals::expect($reason, fn () => leaveAdAdjust(leaveAdBody($w, $over), $w['actor']));

    expect(LeaveSeed::names($refused, $field))->toBeTrue("named [{$refused->field}] not [{$field}]")
        ->and(leaveAdCounts())->toBe($before);

    leaveAdAdjust(leaveAdBody($w), $w['actor']);

    expect(LeaveSeed::count('leave_ledger_entries'))->toBe(1);
})->with([
    'days zero' => [['days' => 0], HrRefusal::Validation, 'days'],
    'days 0.3' => [['days' => 0.3], HrRefusal::Validation, 'days'],
    'days beyond 366' => [['days' => 366.5], HrRefusal::Validation, 'days'],
    'days beyond -366' => [['days' => -367], HrRefusal::Validation, 'days'],
    'days not a number' => [['days' => 'x'], HrRefusal::Validation, 'days'],
    'note missing' => [['note' => null], HrRefusal::Validation, 'note'],
    'note blank' => [['note' => '   '], HrRefusal::Validation, 'note'],
    'note two characters' => [['note' => 'ab'], HrRefusal::Validation, 'note'],
    'note 501 characters' => [['note' => 'n'.str_repeat('x', 500)], HrRefusal::Validation, 'note'],
    'year 1999' => [['period_year' => 1999], HrRefusal::Validation, 'period_year'],
    'year beyond next' => [['period_year' => 2028], HrRefusal::Validation, 'period_year'],
    'unknown field' => [['colour' => 'red'], HrRefusal::Validation, 'colour'],
    'unknown employee' => [['employee_id' => '01HZZZZZZZZZZZZZZZZZZZZZZZ'], HrRefusal::NotFound, 'employee_id'],
    'unknown type' => [['leave_type_id' => '01HZZZZZZZZZZZZZZZZZZZZZZZ'], HrRefusal::ReferenceNotFound, 'leave_type_id'],
]);

it('accepts the note bounds and the days bounds (AC-23)', function () {
    $w = leaveAdWorld(['allows_negative_balance' => true]);

    leaveAdAdjust(leaveAdBody($w, ['note' => 'abc', 'days' => 366]), $w['actor']);
    leaveAdAdjust(leaveAdBody($w, ['note' => str_repeat('n', 500), 'days' => -366]), $w['actor']);
    leaveAdAdjust(leaveAdBody($w, ['note' => '  spaced  ', 'days' => 0.5]), $w['actor']);

    expect(LeaveSeed::connection()->table('leave_ledger_entries')->orderBy('created_at')->orderBy('id')->pluck('note')->all())->toContain('spaced');
});

it('refuses a soft-deleted employee, a soft-deleted or inactive type and a type with no balance (AC-24)', function () {
    $w = leaveAdWorld();
    $gone = LeaveSeed::employee('ad-gone'.uniqid(), ['deleted_at' => LeaveSeed::NOW]);
    $deleted = LeaveSeed::type('AD-DEL'.uniqid(), ['deleted_at' => LeaveSeed::NOW]);
    $inactive = LeaveSeed::type('AD-OFF'.uniqid(), ['is_active' => false]);
    $noBalance = LeaveSeed::type('AD-NB'.uniqid(), ['requires_balance' => false]);

    HrRefusals::expect(HrRefusal::NotFound, fn () => leaveAdAdjust(leaveAdBody($w, ['employee_id' => $gone]), $w['actor']));
    HrRefusals::expect(HrRefusal::ReferenceNotFound, fn () => leaveAdAdjust(leaveAdBody($w, ['leave_type_id' => $deleted]), $w['actor']));
    HrRefusals::expect(HrRefusal::ReferenceInactive, fn () => leaveAdAdjust(leaveAdBody($w, ['leave_type_id' => $inactive]), $w['actor']));

    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => leaveAdAdjust(leaveAdBody($w, ['leave_type_id' => $noBalance]), $w['actor']));

    expect($refused->field)->toBe('leave_type_id')
        ->and(leaveAdCounts())->toBe(['ledger' => 0, 'balances' => 0, 'audit' => 0]);
});

it('refuses an adjustment to oneself as self_approval, and a third person may adjust (AC-24)', function () {
    $w = leaveAdWorld();
    $self = LeaveSeed::actor('ad-self'.uniqid(), [LeavePermissions::MANAGE_BALANCES]);

    HrRefusals::expect(HrRefusal::SelfApproval, fn () => leaveAdAdjust(leaveAdBody($w, ['employee_id' => $self]), $self));

    leaveAdAdjust(leaveAdBody($w, ['employee_id' => $self]), $w['actor']);

    expect(LeaveSeed::count('leave_ledger_entries'))->toBe(1);
});

it('returns the earlier of two adjacent refusals (AC-24)', function () {
    $w = leaveAdWorld();
    $ghost = '01HZZZZZZZZZZZZZZZZZZZZZZZ';
    $noBalance = LeaveSeed::type('AD-NB'.uniqid(), ['requires_balance' => false]);

    // shape, then the third-person rule
    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => leaveAdAdjust(leaveAdBody($w, ['employee_id' => $w['actor'], 'note' => 'ab']), $w['actor']));
    expect($refused->field)->toBe('note');

    // the third-person rule, then the employee and the type
    HrRefusals::expect(HrRefusal::SelfApproval, fn () => leaveAdAdjust(leaveAdBody($w, ['employee_id' => $w['actor'], 'leave_type_id' => $ghost]), $w['actor']));

    // the employee, then the type
    HrRefusals::expect(HrRefusal::NotFound, fn () => leaveAdAdjust(leaveAdBody($w, ['employee_id' => $ghost, 'leave_type_id' => $ghost]), $w['actor']));

    // no balance, then the balance rule
    HrRefusals::expect(HrRefusal::Validation, fn () => leaveAdAdjust(leaveAdBody($w, ['leave_type_id' => $noBalance, 'days' => -5]), $w['actor']));
});

it('refuses a caller without the key before it reads anything, valid body or not (AC-11)', function () {
    $w = leaveAdWorld();
    $viewer = LeaveSeed::actor('ad-viewer'.uniqid(), [LeavePermissions::VIEW, LeavePermissions::MANAGE_TYPES]);

    $refused = HrRefusals::expect(HrRefusal::NotPermitted, fn () => leaveAdAdjust(leaveAdBody($w), $viewer));

    expect($refused->context)->toBe(['permission' => LeavePermissions::MANAGE_BALANCES])
        ->and(HrRefusals::capture(fn () => leaveAdAdjust(['colour' => 'red'], $viewer))->reason)->toBe(HrRefusal::NotPermitted)
        ->and(HrRefusals::capture(fn () => leaveAdAdjust(leaveAdBody($w), null))->reason)->toBe(HrRefusal::NotPermitted)
        ->and(leaveAdCounts())->toBe(['ledger' => 0, 'balances' => 0, 'audit' => 0]);
});

it('persists neither the entry, the balance row nor the audit row when the audit write fails after them (AC-64)', function () {
    $w = leaveAdWorld();

    expect(fn () => HrFailingAudit::during(fn () => leaveAdAdjust(leaveAdBody($w), $w['actor'])))->toThrow(RuntimeException::class)
        ->and(leaveAdCounts())->toBe(['ledger' => 0, 'balances' => 0, 'audit' => 0]);

    leaveAdAdjust(leaveAdBody($w), $w['actor']);

    expect(leaveAdCounts())->toBe(['ledger' => 1, 'balances' => 1, 'audit' => 1]);
});

it('locks the employee and the actor exclusively in ascending id order before any leave statement, with the actor below and above (Ruling 4, lesson 6)', function (bool $actorFirst) {
    $first = LeaveSeed::employee('ad-first'.uniqid());
    $second = LeaveSeed::employee('ad-second'.uniqid());

    expect($first < $second)->toBeTrue();

    $actor = $actorFirst ? $first : $second;
    $employee = $actorFirst ? $second : $first;

    LeaveSeed::grant($actor, [LeavePermissions::MANAGE_BALANCES]);

    $type = LeaveSeed::type('AD-LK'.uniqid());
    $inside = AttendanceLockProbe::inTransaction(AttendanceLockProbe::during(
        fn () => leaveAdAdjust(['employee_id' => $employee, 'leave_type_id' => $type, 'period_year' => 2026, 'days' => 2, 'note' => 'a reason'], $actor),
    ));

    expect($inside[0])->toContain('"employees"')->and($inside[0])->toContain(LockMarkingGrammar::FOR_UPDATE)->and($inside[0])->toContain($first)
        ->and($inside[1])->toContain('"employees"')->and($inside[1])->toContain(LockMarkingGrammar::FOR_UPDATE)->and($inside[1])->toContain($second)
        ->and(AttendanceLockProbe::firstOn($inside, 'leave_types'))->toBe(2)
        ->and(AttendanceLockProbe::firstOn($inside, 'leave_ledger_entries'))->toBeGreaterThan(2);
})->with([
    'the actor\'s id below the employee\'s' => [true],
    'the actor\'s id above the employee\'s' => [false],
]);
