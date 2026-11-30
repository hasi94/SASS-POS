<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features\RequestLeave;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Leave\Rows\RequestRows;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Hr\Tests\Leave\Support\LeaveLedgerCheck;
use Flexipos\Hr\Tests\Leave\Support\LeaveRequestWorld as World;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 plan step 12 - RequestLeave: event identity and idempotent replay
| (AC-41, AC-42, D-47)
|--------------------------------------------------------------------------
|
| A caller-supplied id makes a send safe to repeat: the same payload answers the
| original result (status `pending`, whatever the request is now) and writes
| nothing; another payload is `replay_conflict`. A replay wins over every state
| rule, and over nothing before it: a caller without the key learns nothing.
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

function leaveRpId(): string
{
    return strtoupper((string) Str::ulid());
}

it('leaves one request, one hold and one audit row after two sends and after ten (AC-41)', function (int $sends) {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '5.0000');
    $id = leaveRpId();

    $results = [];

    foreach (range(1, $sends) as $ignored) {
        $results[] = World::request($w, ['id' => $id]);
    }

    expect($results[0]->replayed)->toBeFalse()
        ->and(array_unique(array_map(fn ($r): string => $r->id.$r->days.$r->status, $results)))->toHaveCount(1);

    foreach (array_slice($results, 1) as $replay) {
        expect($replay->replayed)->toBeTrue();
    }

    expect(World::counts())->toBe(['leave_requests' => 1, 'leave_request_days' => 2, 'leave_ledger_entries' => 2, 'leave_balances' => 1, 'audit_logs' => 1])
        ->and(World::figures($w['employee'], $w['type'])['pending'])->toBe(2.0)
        ->and(LeaveLedgerCheck::mismatches())->toBe([]);
})->with(['two sends' => [2], 'ten sends' => [10]]);

it('answers the original result with status pending after the request was decided or its employee changed (AC-41, AC-42)', function (string $change) {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '5.0000');
    $id = leaveRpId();

    $first = World::request($w, ['id' => $id], $w['manager']);

    match ($change) {
        'approved', 'rejected', 'cancelled' => LeaveSeed::connection()->table('leave_requests')->where('id', $id)->update(['status' => $change]),
        'suspended' => LeaveSeed::connection()->table('employees')->where('id', $w['employee'])->update(['status' => 'suspended']),
        'deleted' => LeaveSeed::connection()->table('employees')->where('id', $w['employee'])->update(['deleted_at' => LeaveSeed::NOW]),
        default => throw new InvalidArgumentException($change),
    };

    $before = World::counts();
    $again = World::request($w, ['id' => $id], $w['manager']);

    expect($again->replayed)->toBeTrue()
        ->and($again->status)->toBe('pending')
        ->and($again->id)->toBe($first->id)
        ->and($again->days)->toBe('2.0000')
        ->and(World::counts())->toBe($before);

    if (in_array($change, ['approved', 'rejected', 'cancelled'], true)) {
        expect(World::onlyRequest()['status'])->toBe($change);
    }
})->with(['approved', 'rejected', 'cancelled', 'suspended', 'deleted']);

it('refuses a stored id sent with any different field as replay_conflict and changes nothing (AC-42)', function (array $change) {
    $w = World::make();
    $wide = LeaveSeed::actor('rq-wide'.uniqid(), [LeavePermissions::REQUEST_OTHERS]);
    $elsewhere = LeaveSeed::branch();
    $stranger = LeaveSeed::employee('rq-stranger'.uniqid());
    World::fund($w['employee'], $w['type'], '5.0000');
    World::fund($w['employee'], $w['calendar'], '5.0000');
    World::fund($stranger, $w['type'], '5.0000');
    $id = leaveRpId();

    World::request($w, ['id' => $id, 'reason' => 'Annual trip'], $wide);

    $stored = World::onlyRequest();
    $before = World::counts();

    $over = array_map(fn (mixed $value): mixed => match ($value) {
        '@other-employee' => $stranger,
        '@other-type' => $w['calendar'],
        '@other-branch' => $elsewhere,
        default => $value,
    }, $change);

    HrRefusals::expect(HrRefusal::ReplayConflict, fn () => World::request($w, array_merge(['id' => $id, 'reason' => 'Annual trip'], $over), $wide));

    expect(World::onlyRequest())->toBe($stored)
        ->and(World::counts())->toBe($before);

    // The control: the identical payload still replays.
    expect(World::request($w, ['id' => $id, 'reason' => 'Annual trip'], $wide)->replayed)->toBeTrue();
})->with([
    'employee' => [['employee_id' => '@other-employee']],
    'type' => [['leave_type_id' => '@other-type']],
    'branch' => [['branch_id' => '@other-branch']],
    'from date' => [['from_date' => World::TUESDAY]],
    'to date' => [['to_date' => World::FRIDAY]],
    'half day flag' => [['is_half_day' => true, 'half_day_period' => 'morning', 'to_date' => World::MONDAY]],
    'reason changed' => [['reason' => 'Another reason']],
    'reason dropped' => [['reason' => null]],
]);

it('treats a reason differing only in surrounding spaces, an omitted is_half_day and a lower-case id as the same payload (AC-41)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '5.0000');
    $id = leaveRpId();

    World::request($w, ['id' => $id, 'reason' => 'Annual trip', 'is_half_day' => false]);

    expect(World::request($w, ['id' => strtolower($id), 'reason' => '  Annual trip  '])->replayed)->toBeTrue()
        ->and(World::counts()['leave_requests'])->toBe(1);
});

it('replays a half-day request with its period, and a different period is a conflict (AC-41, AC-42)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '5.0000');
    $id = leaveRpId();
    $half = ['id' => $id, 'is_half_day' => true, 'half_day_period' => 'morning', 'from_date' => World::MONDAY, 'to_date' => World::MONDAY];

    $first = World::request($w, $half);

    expect($first->days)->toBe('0.5000')
        ->and(World::request($w, $half)->days)->toBe('0.5000');

    HrRefusals::expect(HrRefusal::ReplayConflict, fn () => World::request($w, ['half_day_period' => 'afternoon'] + $half));
});

it('answers a stored id sent with a malformed body as validation, and never as a replay (AC-30, AC-41)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '5.0000');
    $id = leaveRpId();

    World::request($w, ['id' => $id]);

    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => World::request($w, ['id' => $id, 'is_half_day' => true, 'to_date' => World::MONDAY]));

    expect($refused->field)->toBe('half_day_period');
});

it('tells a holder without the key nothing about a stored id (AC-41)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '5.0000');
    $id = leaveRpId();

    World::request($w, ['id' => $id]);

    foreach ([LeaveSeed::nobody(), null] as $actor) {
        $refused = HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::send(World::body($w, ['id' => $id]), $actor));

        expect($refused->context)->toBe(['permission' => LeavePermissions::REQUEST_OTHERS]);
    }
});

/**
 * A rows gateway that does not see the request a racing send already stored, on the lookups before the insert, so the
 * unique key is what stops the second insert.
 */
function leaveRpBlindRows(int $unlockedBlind, int $sharedBlind): RequestRows
{
    return new class(app(TenantConnection::class), $unlockedBlind, $sharedBlind) extends RequestRows
    {
        public function __construct(TenantConnection $tenant, private int $unlockedBlind, private int $sharedBlind)
        {
            parent::__construct($tenant);
        }

        public function byIdUnlocked(string $id): ?object
        {
            return $this->unlockedBlind-- > 0 ? null : parent::byIdUnlocked($id);
        }

        public function byIdShared(string $id): ?object
        {
            return $this->sharedBlind-- > 0 ? null : parent::byIdShared($id);
        }
    };
}

it('turns a racing send that the lookups missed into a replay through the unique key and one re-read (AC-41, AC-44 stand-in)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '5.0000');
    $id = leaveRpId();

    $first = World::request($w, ['id' => $id]);

    // The stored request no longer blocks as an overlap, so the insert is what meets it. The lookup before the
    // transaction and the re-check inside it (a plain read, W-1: a locking read of an absent key takes a gap lock)
    // both answer null once, as if the other send had not committed yet.
    LeaveSeed::connection()->table('leave_requests')->where('id', $id)->update(['status' => 'rejected']);
    app()->instance(RequestRows::class, leaveRpBlindRows(2, 1));

    $before = World::counts();
    $raced = World::request($w, ['id' => $id]);

    expect($raced->replayed)->toBeTrue()
        ->and($raced->id)->toBe($first->id)
        ->and(World::counts())->toBe($before)
        ->and(LeaveLedgerCheck::mismatches())->toBe([]);
});

it('turns a racing send with another employee in its payload into replay_conflict, writing nothing (AC-42 stand-in)', function () {
    $w = World::make();
    $wide = LeaveSeed::actor('rq-wide'.uniqid(), [LeavePermissions::REQUEST_OTHERS]);
    $stranger = LeaveSeed::employee('rq-stranger'.uniqid());
    World::fund($w['employee'], $w['calendar'], '5.0000');
    World::fund($stranger, $w['calendar'], '5.0000');
    $id = leaveRpId();

    World::request($w, ['id' => $id, 'leave_type_id' => $w['calendar']], $wide);

    LeaveSeed::connection()->table('leave_requests')->where('id', $id)->update(['status' => 'rejected']);
    app()->instance(RequestRows::class, leaveRpBlindRows(2, 1));

    $before = World::counts();

    HrRefusals::expect(HrRefusal::ReplayConflict, fn () => World::request($w, ['id' => $id, 'leave_type_id' => $w['calendar'], 'employee_id' => $stranger], $wide));

    expect(World::counts())->toBe($before);
});

it('rethrows a unique violation that no stored request explains (AC-41)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '5.0000');
    $id = leaveRpId();

    World::request($w, ['id' => $id]);

    // Every lookup is blind: the insert collides and the re-read finds nothing it can call a replay.
    LeaveSeed::connection()->table('leave_requests')->where('id', $id)->update(['status' => 'rejected']);
    app()->instance(RequestRows::class, leaveRpBlindRows(PHP_INT_MAX, PHP_INT_MAX));

    expect(fn () => World::request($w, ['id' => $id]))->toThrow(UniqueConstraintViolationException::class);
});

it('does not replay a request sent without an id: a second send is an overlap, not a replay (AC-41)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '5.0000');

    World::request($w);

    HrRefusals::expect(HrRefusal::Overlap, fn () => World::request($w));
});
