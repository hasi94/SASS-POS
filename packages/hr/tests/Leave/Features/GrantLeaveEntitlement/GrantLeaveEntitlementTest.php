<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features\GrantLeaveEntitlement;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Leave\Features\GrantLeaveEntitlement\GrantLeaveEntitlement;
use Flexipos\Hr\Leave\Features\GrantLeaveEntitlement\GrantLeaveEntitlementHandler;
use Flexipos\Hr\Leave\Features\GrantLeaveEntitlement\GrantLeaveEntitlementResult;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Leave\Rows\LedgerRows;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceLockProbe;
use Flexipos\Hr\Tests\Attendance\Support\LockMarkingGrammar;
use Flexipos\Hr\Tests\Leave\Support\LeaveLedgerCheck;
use Flexipos\Hr\Tests\Leave\Support\LeaveQueryLog;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Support\HrFailingAudit;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Illuminate\Database\UniqueConstraintViolationException;
use PDOException;
use RuntimeException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 plan step 11 - GrantLeaveEntitlement (AC-21, AC-22, AC-64; lock probe)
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
function leaveGrWorld(array $type = []): array
{
    return [
        'employee' => LeaveSeed::employee('gr-employee'.uniqid()),
        'actor' => LeaveSeed::actor('gr-actor'.uniqid(), [LeavePermissions::MANAGE_BALANCES]),
        'type' => LeaveSeed::type('GR-A'.uniqid(), $type),
    ];
}

/**
 * @param  array<string, mixed>  $fields
 */
function leaveGrGrant(array $fields, ?string $actor): GrantLeaveEntitlementResult
{
    return app(GrantLeaveEntitlementHandler::class)->handle(new GrantLeaveEntitlement($fields, $actor));
}

/**
 * @param  array<string, string>  $w
 * @param  array<string, mixed>  $over
 * @return array<string, mixed>
 */
function leaveGrBody(array $w, array $over = []): array
{
    return array_merge(['employee_id' => $w['employee'], 'leave_type_id' => $w['type'], 'period_year' => 2026, 'days' => 20], $over);
}

/**
 * @return array{ledger: int, balances: int, audit: int}
 */
function leaveGrCounts(): array
{
    return ['ledger' => LeaveSeed::count('leave_ledger_entries'), 'balances' => LeaveSeed::count('leave_balances'), 'audit' => LeaveSeed::count('audit_logs')];
}

it('grants an entitlement: one ledger entry, the balance row, and one audit row naming the entry (AC-21)', function () {
    $w = leaveGrWorld();

    $result = leaveGrGrant(leaveGrBody($w), $w['actor']);

    expect($result->days)->toBe('20.0000')
        ->and(LeaveSeed::row('leave_ledger_entries', $result->entryId))->toMatchArray([
            'employee_id' => $w['employee'], 'leave_type_id' => $w['type'], 'period_year' => 2026, 'kind' => 'entitlement',
            'request_id' => null, 'note' => null, 'created_by' => $w['actor'], 'entitlement_marker' => $w['employee'],
        ]);

    $balance = LeaveSeed::connection()->table('leave_balances')->first();

    expect((float) $balance->entitled)->toBe(20.0)
        ->and((float) $balance->available)->toBe(20.0)
        ->and((float) $balance->adjusted)->toBe(0.0)
        ->and((float) $balance->taken)->toBe(0.0)
        ->and((float) $balance->pending)->toBe(0.0);

    $audit = HrSeed::onlyAuditRow();

    expect($audit['action'])->toBe('leave_entitlement_granted')
        ->and($audit['subject_type'])->toBe('leave_ledger_entry')
        ->and($audit['subject_id'])->toBe($result->entryId)
        ->and($audit['actor_id'])->toBe($w['actor'])
        ->and($audit['before'])->toBeNull()
        ->and($audit['after'])->toMatchArray(['employee_id' => $w['employee'], 'leave_type_id' => $w['type'], 'period_year' => 2026, 'kind' => 'entitlement', 'days' => '20.0000'])
        ->and(LeaveLedgerCheck::mismatches())->toBe([]);
});

it('uses the type\'s annual entitlement when days is omitted, and refuses an omitted amount on a type with none (AC-21, AC-22)', function () {
    $w = leaveGrWorld(['annual_entitlement' => '12.5000']);
    $body = leaveGrBody($w);
    unset($body['days']);

    $result = leaveGrGrant($body, $w['actor']);

    expect($result->days)->toBe('12.5000')
        ->and((float) LeaveSeed::connection()->table('leave_balances')->value('available'))->toBe(12.5);

    $none = leaveGrWorld(['annual_entitlement' => '0.0000']);
    $noneBody = leaveGrBody($none);
    unset($noneBody['days']);

    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => leaveGrGrant($noneBody, $none['actor']));

    expect($refused->field)->toBe('days');
});

it('may grant to a suspended or probationary employee and to one with no profile (AC-21)', function (string $status) {
    $w = leaveGrWorld();
    LeaveSeed::connection()->table('employees')->where('id', $w['employee'])->update(['status' => $status]);

    $result = leaveGrGrant(leaveGrBody($w), $w['actor']);

    expect(LeaveSeed::row('leave_ledger_entries', $result->entryId)['kind'])->toBe('entitlement')
        ->and(LeaveSeed::count('employee_profiles'))->toBe(0);
})->with(['suspended', 'probation', 'resigned']);

it('refuses each bad input with its own reason and writes nothing, and the control succeeds (AC-22)', function (array $over, HrRefusal $reason, ?string $field) {
    $w = leaveGrWorld();
    $before = leaveGrCounts();

    $refused = HrRefusals::expect($reason, fn () => leaveGrGrant(leaveGrBody($w, $over), $w['actor']));

    expect(LeaveSeed::names($refused, (string) $field))->toBeTrue("named [{$refused->field}] not [{$field}]")
        ->and(leaveGrCounts())->toBe($before);

    // The control: the unmodified body succeeds.
    leaveGrGrant(leaveGrBody($w), $w['actor']);

    expect(LeaveSeed::count('leave_ledger_entries'))->toBe(1);
})->with([
    'days zero' => [['days' => 0], HrRefusal::Validation, 'days'],
    'days 0.3' => [['days' => 0.3], HrRefusal::Validation, 'days'],
    'days negative' => [['days' => -1], HrRefusal::Validation, 'days'],
    'days 366.5' => [['days' => 366.5], HrRefusal::Validation, 'days'],
    'days a word' => [['days' => 'many'], HrRefusal::Validation, 'days'],
    'days boolean' => [['days' => true], HrRefusal::Validation, 'days'],
    'year 1999' => [['period_year' => 1999], HrRefusal::Validation, 'period_year'],
    'year as string' => [['period_year' => '2026'], HrRefusal::Validation, 'period_year'],
    'year beyond next' => [['period_year' => 2028], HrRefusal::Validation, 'period_year'],
    'unknown field' => [['colour' => 'red'], HrRefusal::Validation, 'colour'],
    'a system field' => [['available' => 5], HrRefusal::Validation, 'available'],
    'employee not an id' => [['employee_id' => 'nope'], HrRefusal::Validation, 'employee_id'],
    'type not an id' => [['leave_type_id' => 7], HrRefusal::Validation, 'leave_type_id'],
    'unknown employee' => [['employee_id' => '01HZZZZZZZZZZZZZZZZZZZZZZZ'], HrRefusal::NotFound, 'employee_id'],
    'unknown type' => [['leave_type_id' => '01HZZZZZZZZZZZZZZZZZZZZZZZ'], HrRefusal::ReferenceNotFound, 'leave_type_id'],
]);

it('refuses a missing required field naming it (AC-22)', function (string $field) {
    $w = leaveGrWorld();
    $body = leaveGrBody($w);
    unset($body[$field]);

    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => leaveGrGrant($body, $w['actor']));

    expect($refused->field)->toBe($field);
})->with(['employee_id', 'leave_type_id', 'period_year']);

it('refuses a soft-deleted employee and a soft-deleted type, an inactive type and a type with no balance (AC-22)', function () {
    $w = leaveGrWorld();
    $gone = LeaveSeed::employee('gr-gone', ['deleted_at' => LeaveSeed::NOW]);
    $deletedType = LeaveSeed::type('GR-DEL', ['deleted_at' => LeaveSeed::NOW]);
    $inactive = LeaveSeed::type('GR-OFF', ['is_active' => false]);
    $noBalance = LeaveSeed::type('GR-NB', ['requires_balance' => false]);

    HrRefusals::expect(HrRefusal::NotFound, fn () => leaveGrGrant(leaveGrBody($w, ['employee_id' => $gone]), $w['actor']));
    HrRefusals::expect(HrRefusal::ReferenceNotFound, fn () => leaveGrGrant(leaveGrBody($w, ['leave_type_id' => $deletedType]), $w['actor']));
    HrRefusals::expect(HrRefusal::ReferenceInactive, fn () => leaveGrGrant(leaveGrBody($w, ['leave_type_id' => $inactive]), $w['actor']));

    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => leaveGrGrant(leaveGrBody($w, ['leave_type_id' => $noBalance]), $w['actor']));

    expect($refused->field)->toBe('leave_type_id')
        ->and(leaveGrCounts())->toBe(['ledger' => 0, 'balances' => 0, 'audit' => 0]);

    // The control: reactivating the type makes the same grant succeed.
    LeaveSeed::connection()->table('leave_types')->where('id', $inactive)->update(['is_active' => true]);
    leaveGrGrant(leaveGrBody($w, ['leave_type_id' => $inactive]), $w['actor']);

    expect(LeaveSeed::count('leave_ledger_entries'))->toBe(1);
});

it('refuses a grant to oneself as self_approval, and a third person may grant (AC-22)', function () {
    $w = leaveGrWorld();
    $self = LeaveSeed::actor('gr-self', [LeavePermissions::MANAGE_BALANCES]);

    HrRefusals::expect(HrRefusal::SelfApproval, fn () => leaveGrGrant(leaveGrBody($w, ['employee_id' => $self]), $self));

    expect(leaveGrCounts())->toBe(['ledger' => 0, 'balances' => 0, 'audit' => 0]);

    leaveGrGrant(leaveGrBody($w, ['employee_id' => $self]), $w['actor']);

    expect(LeaveSeed::count('leave_ledger_entries'))->toBe(1);
});

it('refuses a second grant for the triple as already_granted and writes nothing; another year, type or employee succeeds (AC-22)', function () {
    $w = leaveGrWorld();
    $other = LeaveSeed::type('GR-B');

    leaveGrGrant(leaveGrBody($w), $w['actor']);

    $before = leaveGrCounts();
    $balance = LeaveSeed::snapshot('leave_balances');

    // The statements of the second identical grant. Nothing writes the ledger and nothing even names the balance table:
    // the refusal came from the application's own check, before the ledger writer was called. (A failed insert is not
    // logged by the framework, so the balance table is what tells this path from the database key's: the writer reads the
    // balance row before it inserts.)
    $log = LeaveQueryLog::attach();

    $log->during(fn () => HrRefusals::expect(HrRefusal::AlreadyGranted, fn () => leaveGrGrant(leaveGrBody($w), $w['actor'])));

    $writesToLedger = array_values(array_filter($log->entries, static fn (array $entry): bool => LeaveQueryLog::writeTarget($entry['sql']) === 'leave_ledger_entries'));
    $namesBalances = array_values(array_filter($log->entries, static fn (array $entry): bool => str_contains($entry['sql'], 'leave_balances')));

    expect($log->entries)->not->toBe([])
        ->and($writesToLedger)->toBe([]);
    expect($namesBalances)->toBe([]);

    HrRefusals::expect(HrRefusal::AlreadyGranted, fn () => leaveGrGrant(leaveGrBody($w, ['days' => 5]), $w['actor']));

    expect(leaveGrCounts())->toBe($before)
        ->and(LeaveSeed::snapshot('leave_balances'))->toBe($balance);

    leaveGrGrant(leaveGrBody($w, ['period_year' => 2027]), $w['actor']);
    leaveGrGrant(leaveGrBody($w, ['leave_type_id' => $other]), $w['actor']);
    leaveGrGrant(leaveGrBody($w, ['employee_id' => LeaveSeed::employee('gr-other')]), $w['actor']);

    expect(LeaveSeed::count('leave_ledger_entries'))->toBe(4)
        ->and(LeaveLedgerCheck::mismatches())->toBe([]);
});

it('reports a second entitlement caught only by the database key as already_granted, never a raw failure (AC-22)', function () {
    $w = leaveGrWorld();

    leaveGrGrant(leaveGrBody($w), $w['actor']);

    // The application check is bypassed: a rows gateway whose guard read never sees the existing entitlement. The re-read
    // that follows a violation is a different method (a current read), and it sees it.
    app()->instance(LedgerRows::class, new class(app(TenantConnection::class)) extends LedgerRows
    {
        public function hasEntitlementUnlocked(string $employeeId, string $typeId, int $year): bool
        {
            return false;
        }
    });

    $before = leaveGrCounts();

    HrRefusals::expect(HrRefusal::AlreadyGranted, fn () => leaveGrGrant(leaveGrBody($w, ['days' => 3]), $w['actor']));

    expect(leaveGrCounts())->toBe($before)
        ->and(LeaveLedgerCheck::mismatches())->toBe([]);
});

it('rethrows a unique violation that no stored entitlement explains instead of reporting it as already_granted (AC-22)', function () {
    $w = leaveGrWorld();

    // A different key refuses the insert (the entry's own id, say) while no entitlement exists for the triple.
    app()->instance(LedgerRows::class, new class(app(TenantConnection::class)) extends LedgerRows
    {
        public function insert(array $row): void
        {
            throw new UniqueConstraintViolationException('tenant', 'insert into "leave_ledger_entries"', [], new PDOException('UNIQUE constraint failed: leave_ledger_entries.id'));
        }
    });

    $before = leaveGrCounts();

    expect(fn () => leaveGrGrant(leaveGrBody($w), $w['actor']))->toThrow(UniqueConstraintViolationException::class)
        ->and(leaveGrCounts())->toBe($before);
});

it('moves the year bound with the clock across 1 January (AC-22, AC-66)', function () {
    $w = leaveGrWorld();

    LeaveSeed::fixClock('2026-12-31 23:59:59.000');
    leaveGrGrant(leaveGrBody($w, ['period_year' => 2027]), $w['actor']);
    HrRefusals::expect(HrRefusal::Validation, fn () => leaveGrGrant(leaveGrBody($w, ['period_year' => 2028]), $w['actor']));

    LeaveSeed::fixClock('2027-01-01 00:00:00.000');
    leaveGrGrant(leaveGrBody($w, ['period_year' => 2028]), $w['actor']);

    expect(LeaveSeed::count('leave_ledger_entries'))->toBe(2);
});

it('accepts the bounds: year 2000 and days 366 and 0.5 (AC-22)', function () {
    $w = leaveGrWorld();

    leaveGrGrant(leaveGrBody($w, ['period_year' => 2000, 'days' => 366]), $w['actor']);
    leaveGrGrant(leaveGrBody($w, ['period_year' => 2001, 'days' => 0.5]), $w['actor']);
    leaveGrGrant(leaveGrBody($w, ['period_year' => 2002, 'days' => '2.50']), $w['actor']);

    expect(LeaveSeed::count('leave_ledger_entries'))->toBe(3);
});

it('returns the earlier of two adjacent refusals (AC-22)', function () {
    $w = leaveGrWorld();
    $noBalance = LeaveSeed::type('GR-NB', ['requires_balance' => false, 'is_active' => false]);
    $none = LeaveSeed::type('GR-NONE', ['annual_entitlement' => '0.0000']);

    $ghost = '01HZZZZZZZZZZZZZZZZZZZZZZZ';
    $noDays = static function (array $body): array {
        unset($body['days']);

        return $body;
    };

    // shape, then the third-person rule
    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => leaveGrGrant(leaveGrBody($w, ['employee_id' => $w['actor'], 'days' => 0.3]), $w['actor']));
    expect($refused->field)->toBe('days');

    // the third-person rule, then the employee
    HrRefusals::expect(HrRefusal::SelfApproval, fn () => leaveGrGrant(leaveGrBody($w, ['employee_id' => $w['actor'], 'leave_type_id' => $ghost]), $w['actor']));

    // the employee, then the type
    HrRefusals::expect(HrRefusal::NotFound, fn () => leaveGrGrant(leaveGrBody($w, ['employee_id' => $ghost, 'leave_type_id' => $ghost]), $w['actor']));

    // an inactive type, then its having no balance
    HrRefusals::expect(HrRefusal::ReferenceInactive, fn () => leaveGrGrant(leaveGrBody($w, ['leave_type_id' => $noBalance]), $w['actor']));

    // no balance, then no amount
    $noBalanceActive = LeaveSeed::type('GR-NB2', ['requires_balance' => false, 'annual_entitlement' => '0.0000']);
    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => leaveGrGrant($noDays(leaveGrBody($w, ['leave_type_id' => $noBalanceActive])), $w['actor']));
    expect($refused->field)->toBe('leave_type_id');

    // no amount, then an existing entitlement
    LeaveSeed::entry($w['employee'], $none, 'entitlement', '5.0000');
    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => leaveGrGrant($noDays(leaveGrBody($w, ['leave_type_id' => $none])), $w['actor']));
    expect($refused->field)->toBe('days');

    HrRefusals::expect(HrRefusal::AlreadyGranted, fn () => leaveGrGrant(leaveGrBody($w, ['leave_type_id' => $none, 'days' => 3]), $w['actor']));
});

it('refuses a caller without the key before it reads anything, valid body or not (AC-11)', function () {
    $w = leaveGrWorld();
    $viewer = LeaveSeed::actor('gr-viewer', [LeavePermissions::VIEW, LeavePermissions::MANAGE_TYPES]);

    $refused = HrRefusals::expect(HrRefusal::NotPermitted, fn () => leaveGrGrant(leaveGrBody($w), $viewer));

    expect($refused->context)->toBe(['permission' => LeavePermissions::MANAGE_BALANCES])
        ->and(HrRefusals::capture(fn () => leaveGrGrant(['colour' => 'red'], $viewer))->reason)->toBe(HrRefusal::NotPermitted)
        ->and(HrRefusals::capture(fn () => leaveGrGrant(leaveGrBody($w), null))->reason)->toBe(HrRefusal::NotPermitted)
        ->and(leaveGrCounts())->toBe(['ledger' => 0, 'balances' => 0, 'audit' => 0]);
});

it('persists neither the entry, the balance row nor the audit row when the audit write fails after them (AC-64)', function () {
    $w = leaveGrWorld();

    expect(fn () => HrFailingAudit::during(fn () => leaveGrGrant(leaveGrBody($w), $w['actor'])))->toThrow(RuntimeException::class)
        ->and(leaveGrCounts())->toBe(['ledger' => 0, 'balances' => 0, 'audit' => 0]);

    leaveGrGrant(leaveGrBody($w), $w['actor']);

    expect(leaveGrCounts())->toBe(['ledger' => 1, 'balances' => 1, 'audit' => 1]);
});

it('locks the employee and the actor exclusively in ascending id order before any leave statement, with the actor below and above (Ruling 4, lesson 6)', function (bool $actorFirst) {
    $first = LeaveSeed::employee('gr-first');
    $second = LeaveSeed::employee('gr-second');

    expect($first < $second)->toBeTrue();

    $actor = $actorFirst ? $first : $second;
    $employee = $actorFirst ? $second : $first;

    LeaveSeed::grant($actor, [LeavePermissions::MANAGE_BALANCES]);

    $type = LeaveSeed::type('GR-LK');
    $inside = AttendanceLockProbe::inTransaction(AttendanceLockProbe::during(
        fn () => leaveGrGrant(['employee_id' => $employee, 'leave_type_id' => $type, 'period_year' => 2026, 'days' => 5], $actor),
    ));

    expect($inside[0])->toContain('"employees"')->and($inside[0])->toContain(LockMarkingGrammar::FOR_UPDATE)->and($inside[0])->toContain($first)
        ->and($inside[1])->toContain('"employees"')->and($inside[1])->toContain(LockMarkingGrammar::FOR_UPDATE)->and($inside[1])->toContain($second)
        ->and(AttendanceLockProbe::firstOn($inside, 'leave_types'))->toBe(2)
        ->and(AttendanceLockProbe::firstOn($inside, 'leave_ledger_entries'))->toBeGreaterThan(2)
        ->and(AttendanceLockProbe::firstOn($inside, 'leave_balances'))->toBeGreaterThan(2);
})->with([
    'the actor\'s id below the employee\'s' => [true],
    'the actor\'s id above the employee\'s' => [false],
]);
