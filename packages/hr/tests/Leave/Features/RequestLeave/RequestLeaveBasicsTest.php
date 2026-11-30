<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features\RequestLeave;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Tests\Leave\Support\LeaveLedgerCheck;
use Flexipos\Hr\Tests\Leave\Support\LeaveRequestWorld as World;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 plan step 12 - RequestLeave: the basic case, who may request, shape,
| employee and branch (AC-28 to AC-31)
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

it('records a pending request with its counted days, one hold, the balance and one audit row without the reason (AC-28)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '5.0000');

    $result = World::request($w, ['reason' => 'Medical appointment at the clinic']);

    expect($result->replayed)->toBeFalse()
        ->and($result->status)->toBe('pending')
        ->and($result->days)->toBe('2.0000');

    $row = World::onlyRequest();

    expect($row)->toMatchArray([
        'id' => $result->id, 'employee_id' => $w['employee'], 'leave_type_id' => $w['type'], 'branch_id' => $w['branch'],
        'period_year' => 2026, 'from_date' => '2026-12-07', 'to_date' => '2026-12-08', 'is_half_day' => 0, 'half_day_period' => null,
        'reason' => 'Medical appointment at the clinic', 'status' => 'pending', 'requested_by' => $w['employee'],
        'decided_by' => null, 'decided_at' => null, 'decision_note' => null, 'cancelled_by' => null, 'cancelled_at' => null,
        'cancel_note' => null, 'created_at' => LeaveSeed::NOW, 'updated_at' => LeaveSeed::NOW,
    ])
        ->and((float) $row['days'])->toBe(2.0);

    $days = LeaveSeed::connection()->table('leave_request_days')->orderBy('leave_date')->get();

    expect($days->pluck('leave_date')->all())->toBe(['2026-12-07', '2026-12-08'])
        ->and($days->pluck('employee_id')->unique()->all())->toBe([$w['employee']])
        ->and($days->map(fn (object $day): float => (float) $day->quantity)->all())->toBe([1.0, 1.0]);

    $hold = LeaveSeed::connection()->table('leave_ledger_entries')->where('kind', 'hold')->sole();

    expect($hold->request_id)->toBe($result->id)
        ->and((float) $hold->days)->toBe(-2.0)
        ->and(World::figures($w['employee'], $w['type']))->toBe(['entitled' => 5.0, 'adjusted' => 0.0, 'taken' => 0.0, 'pending' => 2.0, 'available' => 3.0])
        ->and(LeaveLedgerCheck::mismatches())->toBe([]);

    $audit = HrSeed::onlyAuditRow();

    expect($audit['action'])->toBe('leave_requested')
        ->and($audit['subject_type'])->toBe('leave_request')
        ->and($audit['subject_id'])->toBe($result->id)
        ->and($audit['actor_id'])->toBe($w['employee'])
        ->and($audit['before'])->toBeNull()
        ->and($audit['after'])->toMatchArray(['status' => 'pending', 'days' => '2.0000', 'from_date' => '2026-12-07', 'to_date' => '2026-12-08'])
        ->and($audit['after'])->not->toHaveKey('reason')
        ->and(json_encode($audit))->not->toContain('clinic');

    // The control: the same request again, without an id, is not a replay but an overlap.
    HrRefusals::expect(HrRefusal::Overlap, fn () => World::request($w, ['reason' => 'Medical appointment at the clinic']));
});

it('lets a person request for themselves with the request key and for another with request_others, and records who filed it (AC-29)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '10.0000');

    $own = World::request($w);
    $filed = World::request($w, ['from_date' => World::NEXT_MONDAY, 'to_date' => '2026-12-15'], $w['manager']);

    expect(LeaveSeed::row('leave_requests', $own->id)['requested_by'])->toBe($w['employee'])
        ->and(LeaveSeed::row('leave_requests', $filed->id)['requested_by'])->toBe($w['manager'])
        ->and(LeaveSeed::row('leave_requests', $filed->id)['employee_id'])->toBe($w['employee']);
});

it('refuses the wrong one of the two keys, each naming the key it needed (AC-29)', function () {
    $w = World::make();
    $other = LeaveSeed::employee('rq-other'.uniqid());

    // The manager holds request_others alone: for themselves that is the request key.
    $refused = HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::request($w, ['employee_id' => $w['manager']], $w['manager']));

    expect($refused->context)->toBe(['permission' => LeavePermissions::REQUEST]);

    // The employee holds request alone: for someone else that is request_others.
    $refused = HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::request($w, ['employee_id' => $other], $w['employee']));

    expect($refused->context)->toBe(['permission' => LeavePermissions::REQUEST_OTHERS])
        ->and(World::counts())->toBe(['leave_requests' => 0, 'leave_request_days' => 0, 'leave_ledger_entries' => 0, 'leave_balances' => 0, 'audit_logs' => 0]);
});

it('asks the key at the stated branch: a holder at another branch, at none or at a malformed one is not permitted (AC-11)', function () {
    $w = World::make();
    $y = LeaveSeed::branch();
    World::fund($w['employee'], $w['calendar'], '5.0000');

    foreach ([$y, null, 'not-a-branch'] as $branch) {
        $refused = HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::request($w, ['leave_type_id' => $w['calendar'], 'branch_id' => $branch]));

        expect($refused->context)->toBe(['permission' => LeavePermissions::REQUEST]);
    }

    // A company-wide holder is permitted at any branch, and the holder at X at X.
    $wide = LeaveSeed::actor('rq-wide'.uniqid(), [LeavePermissions::REQUEST_OTHERS]);

    expect(World::request($w, ['leave_type_id' => $w['calendar'], 'branch_id' => $y], $wide)->replayed)->toBeFalse()
        ->and(World::request($w, ['leave_type_id' => $w['calendar'], 'from_date' => World::NEXT_MONDAY, 'to_date' => World::NEXT_MONDAY])->replayed)->toBeFalse();
});

it('needs no profile: a cashier with none can request (AC-29)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '5.0000');

    expect(LeaveSeed::count('employee_profiles'))->toBe(0)
        ->and(World::request($w)->days)->toBe('2.0000');
});

it('refuses each malformed input naming the field, writes nothing, and the unmodified request succeeds (AC-30)', function (array $over, string $field) {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '5.0000');

    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => World::request($w, $over));

    expect(LeaveSeed::names($refused, $field))->toBeTrue("named [{$refused->field}] not [{$field}]")
        ->and(World::counts())->toBe(['leave_requests' => 0, 'leave_request_days' => 0, 'leave_ledger_entries' => 1, 'leave_balances' => 1, 'audit_logs' => 0]);

    expect(World::request($w)->replayed)->toBeFalse();
})->with([
    'leave type not an id' => [['leave_type_id' => 'nope'], 'leave_type_id'],
    'from date not real' => [['from_date' => '2026-02-29', 'to_date' => '2026-03-02'], 'from_date'],
    'to date wrong form' => [['to_date' => '08/12/2026'], 'to_date'],
    'is_half_day not a boolean' => [['is_half_day' => 'yes'], 'is_half_day'],
    'is_half_day null' => [['is_half_day' => null], 'is_half_day'],
    'half day with no period' => [['is_half_day' => true, 'to_date' => World::MONDAY], 'half_day_period'],
    'half day period outside the two' => [['is_half_day' => true, 'to_date' => World::MONDAY, 'half_day_period' => 'noon'], 'half_day_period'],
    'period without a half day' => [['half_day_period' => 'morning'], 'half_day_period'],
    'period with the flag false' => [['is_half_day' => false, 'half_day_period' => 'morning'], 'half_day_period'],
    'half day across two dates' => [['is_half_day' => true, 'half_day_period' => 'morning'], 'to_date'],
    'reason blank' => [['reason' => '   '], 'reason'],
    'reason 501' => [['reason' => str_repeat('r', 501)], 'reason'],
    'reason not text' => [['reason' => 7], 'reason'],
    'id not a ulid' => [['id' => 'abc'], 'id'],
    'id null' => [['id' => null], 'id'],
    'unknown field' => [['colour' => 'red'], 'colour'],
    'system field days' => [['days' => 2], 'days'],
    'system field status' => [['status' => 'approved'], 'status'],
    'system field period_year' => [['period_year' => 2026], 'period_year'],
    'system field requested_by' => [['requested_by' => 'x'], 'requested_by'],
    'system field decided_by' => [['decided_by' => 'x'], 'decided_by'],
    'system field created_at' => [['created_at' => '2026-01-01'], 'created_at'],
]);

it('refuses a missing required field naming it (AC-30)', function (string $field) {
    $w = World::make();
    $body = World::body($w);
    unset($body[$field]);

    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => World::send($body, $w['employee']));

    expect($refused->field)->toBe($field);
})->with(['leave_type_id', 'from_date', 'to_date']);

it('refuses from_date after to_date as date_order, after the other shape rules (AC-30)', function () {
    $w = World::make();

    $refused = HrRefusals::expect(HrRefusal::DateOrder, fn () => World::request($w, ['from_date' => World::TUESDAY, 'to_date' => World::MONDAY]));

    expect($refused->field)->toBe('from_date');

    // A shape refusal is judged first.
    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => World::request($w, ['from_date' => World::TUESDAY, 'to_date' => World::MONDAY, 'reason' => ' ']));

    expect($refused->field)->toBe('reason');
});

it('accepts a one-character and a 500-character reason, from_date equal to to_date, and no is_half_day (AC-30)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '10.0000');

    World::request($w, ['reason' => 'r', 'from_date' => World::MONDAY, 'to_date' => World::MONDAY]);
    World::request($w, ['reason' => str_repeat('r', 500), 'from_date' => World::TUESDAY, 'to_date' => World::TUESDAY]);
    World::request($w, ['reason' => null, 'is_half_day' => false, 'from_date' => World::FRIDAY, 'to_date' => World::FRIDAY]);

    expect(LeaveSeed::count('leave_requests'))->toBe(3);
});

it('trims the reason and upper-cases the ids it stores (AC-30)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '5.0000');

    World::request($w, ['reason' => '  Family wedding  ', 'employee_id' => strtolower($w['employee']), 'leave_type_id' => strtolower($w['type'])]);

    expect(World::onlyRequest())->toMatchArray(['reason' => 'Family wedding', 'employee_id' => $w['employee'], 'leave_type_id' => $w['type']]);
});

it('refuses an employee who is not in an acting status, naming the employee, and accepts active and probation (AC-31)', function (string $status, bool $acts) {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '5.0000');
    LeaveSeed::connection()->table('employees')->where('id', $w['employee'])->update(['status' => $status]);

    if ($acts) {
        expect(World::request($w, [], $w['manager'])->replayed)->toBeFalse();

        return;
    }

    $refused = HrRefusals::expect(HrRefusal::EmployeeNotActive, fn () => World::request($w, [], $w['manager']));

    expect($refused->field)->toBe('employee_id')
        ->and(World::counts()['leave_requests'])->toBe(0);

    // The control: once the status is active the same request succeeds.
    LeaveSeed::connection()->table('employees')->where('id', $w['employee'])->update(['status' => 'active']);

    expect(World::request($w, [], $w['manager'])->replayed)->toBeFalse();
})->with([
    'on_leave' => ['on_leave', false],
    'suspended' => ['suspended', false],
    'resigned' => ['resigned', false],
    'terminated' => ['terminated', false],
    'active' => ['active', true],
    'probation' => ['probation', true],
]);

it('refuses an unknown or soft-deleted employee as not_found (AC-31)', function () {
    $w = World::make();
    $gone = LeaveSeed::employee('rq-gone'.uniqid(), ['deleted_at' => LeaveSeed::NOW]);

    HrRefusals::expect(HrRefusal::NotFound, fn () => World::request($w, ['employee_id' => '01HZZZZZZZZZZZZZZZZZZZZZZZ'], $w['manager']));
    HrRefusals::expect(HrRefusal::NotFound, fn () => World::request($w, ['employee_id' => $gone], $w['manager']));
});

it('refuses an unknown, soft-deleted or inactive branch, and a reactivated branch succeeds (AC-31)', function () {
    $w = World::make();
    $wide = LeaveSeed::actor('rq-wide'.uniqid(), [LeavePermissions::REQUEST_OTHERS]);
    $inactive = LeaveSeed::branch('Asia/Colombo', false);
    $deleted = LeaveSeed::branch();
    LeaveSeed::connection()->table('branches')->where('id', $deleted)->update(['deleted_at' => LeaveSeed::NOW]);
    World::fund($w['employee'], $w['calendar'], '5.0000');

    $ask = fn (string $branch) => World::request($w, ['leave_type_id' => $w['calendar'], 'branch_id' => $branch], $wide);

    $refused = HrRefusals::expect(HrRefusal::ReferenceNotFound, fn () => $ask('01HZZZZZZZZZZZZZZZZZZZZZZZ'));
    expect($refused->field)->toBe('branch_id');
    HrRefusals::expect(HrRefusal::ReferenceNotFound, fn () => $ask($deleted));
    $refused = HrRefusals::expect(HrRefusal::ReferenceInactive, fn () => $ask($inactive));
    expect($refused->field)->toBe('branch_id');

    LeaveSeed::connection()->table('branches')->where('id', $inactive)->update(['is_active' => true]);

    expect($ask($inactive)->replayed)->toBeFalse();
});

it('requires the branch to equal the profile\'s branch when the profile names one, and allows any branch otherwise (AC-31)', function () {
    $w = World::make();
    $wide = LeaveSeed::actor('rq-wide'.uniqid(), [LeavePermissions::REQUEST_OTHERS]);
    $elsewhere = LeaveSeed::branch();
    World::fund($w['employee'], $w['calendar'], '10.0000');

    HrSeed::profile($w['employee'], ['branch_id' => $elsewhere]);

    $refused = HrRefusals::expect(HrRefusal::BranchMismatch, fn () => World::request($w, ['leave_type_id' => $w['calendar']]));

    expect($refused->field)->toBe('branch_id');

    // The control: at the profile's own branch it succeeds (for a company-wide requester, the actor holds the key there too).
    expect(World::request($w, ['leave_type_id' => $w['calendar'], 'branch_id' => $elsewhere], $wide)->replayed)->toBeFalse();

    // With no profile any active branch will do.
    LeaveSeed::connection()->table('employee_profiles')->where('employee_id', $w['employee'])->delete();

    expect(World::request($w, ['leave_type_id' => $w['calendar'], 'from_date' => World::NEXT_MONDAY, 'to_date' => World::NEXT_MONDAY])->replayed)->toBeFalse();
});

it('refuses an unknown, soft-deleted or inactive type, and a reactivated type succeeds (AC-32)', function () {
    $w = World::make();
    $deleted = LeaveSeed::type('RQ-D'.uniqid(), ['deleted_at' => LeaveSeed::NOW]);
    $inactive = LeaveSeed::type('RQ-I'.uniqid(), ['is_active' => false, 'requires_balance' => false]);

    $refused = HrRefusals::expect(HrRefusal::ReferenceNotFound, fn () => World::request($w, ['leave_type_id' => '01HZZZZZZZZZZZZZZZZZZZZZZZ']));
    expect($refused->field)->toBe('leave_type_id');
    HrRefusals::expect(HrRefusal::ReferenceNotFound, fn () => World::request($w, ['leave_type_id' => $deleted]));
    HrRefusals::expect(HrRefusal::ReferenceInactive, fn () => World::request($w, ['leave_type_id' => $inactive]));

    LeaveSeed::connection()->table('leave_types')->where('id', $inactive)->update(['is_active' => true]);

    expect(World::request($w, ['leave_type_id' => $inactive])->replayed)->toBeFalse();
});
