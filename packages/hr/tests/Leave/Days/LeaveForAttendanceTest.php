<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Days;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Leave\Days\LeaveDayFact;
use Flexipos\Hr\Leave\Days\LeaveForAttendance;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceLockProbe;
use Flexipos\Hr\Tests\Attendance\Support\LockMarkingGrammar;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| LeaveForAttendance: the one door from attendance into leave (T-045 plan
| step 5, Ruling 1; AC-5 read half, AC-10 read half, AC-37 read half, AC-48)
|--------------------------------------------------------------------------
|
| Only approved requests count. The facts carry the quantity as halves and as a
| four-decimal string, the request's half-day period and the paid flag of its
| type. The read is plain: no statement it sends is a locking read.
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

function lfaDoor(): LeaveForAttendance
{
    return app(LeaveForAttendance::class);
}

/**
 * One request over one date, in a status, with its counted date.
 *
 * @param  array<string, mixed>  $request  overrides of the request row
 * @param  array<string, mixed>  $day  overrides of the counted date
 */
function lfaRequest(string $employee, string $type, string $branch, string $date, string $status = 'approved', array $request = [], array $day = []): string
{
    $id = LeaveSeed::request($employee, $type, $branch, $request + [
        'status' => $status, 'from_date' => $date, 'to_date' => $date, 'days' => '1.0000',
    ]);
    LeaveSeed::requestDay($id, $employee, $date, $day);

    return $id;
}

/**
 * @return array{employee: string, branch: string, type: string}
 */
function lfaWorld(): array
{
    $branch = LeaveSeed::branch();

    return [
        'employee' => LeaveSeed::employee('lfa-worker'.uniqid()),
        'branch' => $branch,
        'type' => LeaveSeed::type('LFA'.strtoupper(substr(uniqid(), -8))),
    ];
}

it('returns only approved requests: a pending, a rejected and a cancelled one give nothing, one at a time (AC-10)', function () {
    $w = lfaWorld();

    foreach (['pending' => '2026-12-07', 'rejected' => '2026-12-08', 'cancelled' => '2026-12-09'] as $status => $date) {
        $id = lfaRequest($w['employee'], $w['type'], $w['branch'], $date, $status);

        expect([$status => lfaDoor()->factsOf($w['employee'], '2026-12-01', '2026-12-31')])->toBe([$status => []]);

        // Control: the same request once approved is returned, and nothing else changed.
        LeaveSeed::connection()->table('leave_requests')->where('id', $id)->update(['status' => 'approved']);

        $facts = lfaDoor()->factsOf($w['employee'], '2026-12-01', '2026-12-31');

        expect(array_keys($facts))->toBe([$date])
            ->and($facts[$date][0]->requestId)->toBe($id);

        LeaveSeed::connection()->table('leave_requests')->where('id', $id)->update(['status' => $status]);
    }
});

it('reads the quantity as halves and a four-decimal string, from the engine string and from the stand-in numbers (AC-10)', function () {
    $w = lfaWorld();
    $dates = ['2026-12-07' => '1.0000', '2026-12-08' => '0.5000', '2026-12-09' => 1, '2026-12-10' => 0.5, '2026-12-11' => '1', '2026-12-14' => '0.5'];

    foreach ($dates as $date => $quantity) {
        lfaRequest($w['employee'], $w['type'], $w['branch'], $date, 'approved', ['is_half_day' => false], ['quantity' => $quantity]);
    }

    $facts = lfaDoor()->factsOf($w['employee'], '2026-12-01', '2026-12-31');

    $seen = [];

    foreach ($facts as $date => $list) {
        expect($list)->toHaveCount(1);
        $seen[$date] = [$list[0]->halves, $list[0]->quantity];
    }

    expect($seen)->toBe([
        '2026-12-07' => [2, '1.0000'], '2026-12-08' => [1, '0.5000'], '2026-12-09' => [2, '1.0000'],
        '2026-12-10' => [1, '0.5000'], '2026-12-11' => [2, '1.0000'], '2026-12-14' => [1, '0.5000'],
    ]);

    // A stored quantity that is not a multiple of half a day is a defect, not a case to guess at.
    lfaRequest($w['employee'], $w['type'], $w['branch'], '2026-12-15', 'approved', [], ['quantity' => '0.3000']);

    expect(fn () => lfaDoor()->factsOf($w['employee'], '2026-12-01', '2026-12-31'))->toThrow(LogicException::class);
});

it('carries the half-day period and the paid flag, and nothing about the type (AC-12)', function () {
    $w = lfaWorld();
    $unpaid = LeaveSeed::type('LFAU'.strtoupper(substr(uniqid(), -6)), ['is_paid' => false]);

    $paidMorning = lfaRequest($w['employee'], $w['type'], $w['branch'], '2026-12-07', 'approved', ['is_half_day' => true, 'half_day_period' => 'morning'], ['quantity' => '0.5000']);
    $unpaidAfternoon = lfaRequest($w['employee'], $unpaid, $w['branch'], '2026-12-07', 'approved', ['is_half_day' => true, 'half_day_period' => 'afternoon'], ['quantity' => '0.5000']);
    $whole = lfaRequest($w['employee'], $unpaid, $w['branch'], '2026-12-08');

    $facts = lfaDoor()->factsOf($w['employee'], '2026-12-01', '2026-12-31');

    $byRequest = [];

    foreach ($facts as $list) {
        foreach ($list as $fact) {
            $byRequest[$fact->requestId] = [$fact->date, $fact->halves, $fact->isPaid, $fact->halfDayPeriod];
        }
    }

    expect($byRequest)->toBe([
        $paidMorning => ['2026-12-07', 1, true, 'morning'],
        $unpaidAfternoon => ['2026-12-07', 1, false, 'afternoon'],
        $whole => ['2026-12-08', 2, false, null],
    ]);

    // The value names no type, code, reason or note.
    expect(array_map(static fn (\ReflectionProperty $property): string => $property->getName(), (new \ReflectionClass(LeaveDayFact::class))->getProperties()))
        ->toBe(['requestId', 'date', 'halves', 'quantity', 'isPaid', 'halfDayPeriod']);
});

it('answers by date and then by request id, whatever the order the rows were written in (AC-22)', function () {
    $w = lfaWorld();
    $ids = [strtoupper((string) Str::ulid()), strtoupper((string) Str::ulid())];

    sort($ids);

    // The higher id is written first, and a later date before an earlier one.
    $high = lfaRequest($w['employee'], $w['type'], $w['branch'], '2026-12-09', 'approved', ['id' => $ids[1], 'is_half_day' => true, 'half_day_period' => 'afternoon'], ['quantity' => '0.5000']);
    $low = lfaRequest($w['employee'], $w['type'], $w['branch'], '2026-12-09', 'approved', ['id' => $ids[0], 'is_half_day' => true, 'half_day_period' => 'morning'], ['quantity' => '0.5000']);
    $earlier = lfaRequest($w['employee'], $w['type'], $w['branch'], '2026-12-08');

    $facts = lfaDoor()->factsOf($w['employee'], '2026-12-01', '2026-12-31');

    expect(array_keys($facts))->toBe(['2026-12-08', '2026-12-09'])
        ->and(array_map(static fn (LeaveDayFact $fact): string => $fact->requestId, $facts['2026-12-09']))->toBe([$low, $high])
        ->and($facts['2026-12-08'][0]->requestId)->toBe($earlier);
});

it('bounds the range inclusively and reads only the named employee (AC-27)', function () {
    $w = lfaWorld();
    $other = LeaveSeed::employee('lfa-other'.uniqid());

    foreach (['2026-12-06', '2026-12-07', '2026-12-10', '2026-12-11'] as $date) {
        lfaRequest($w['employee'], $w['type'], $w['branch'], $date);
    }

    lfaRequest($other, $w['type'], $w['branch'], '2026-12-08');

    expect(array_keys(lfaDoor()->factsOf($w['employee'], '2026-12-07', '2026-12-10')))->toBe(['2026-12-07', '2026-12-10'])
        ->and(array_keys(lfaDoor()->factsOf($other, '2026-12-07', '2026-12-10')))->toBe(['2026-12-08'])
        ->and(lfaDoor()->factsOf(LeaveSeed::employee('lfa-none'.uniqid()), '2026-12-01', '2026-12-31'))->toBe([]);
});

it('still reads the request of a deactivated type and of a soft-deleted employee: history stays readable (lesson 4)', function () {
    $w = lfaWorld();
    $leaver = LeaveSeed::employee('lfa-leaver'.uniqid());

    lfaRequest($w['employee'], $w['type'], $w['branch'], '2026-12-07');
    lfaRequest($leaver, $w['type'], $w['branch'], '2026-12-08');

    LeaveSeed::connection()->table('leave_types')->where('id', $w['type'])->update(['is_active' => false, 'deleted_at' => '2026-12-01 00:00:00.000']);
    LeaveSeed::connection()->table('employees')->where('id', $leaver)->update(['deleted_at' => '2026-12-01 00:00:00.000', 'status' => 'terminated']);

    expect(array_keys(lfaDoor()->factsOf($w['employee'], '2026-12-01', '2026-12-31')))->toBe(['2026-12-07'])
        ->and(array_keys(lfaDoor()->factsOf($leaver, '2026-12-01', '2026-12-31')))->toBe(['2026-12-08'])
        ->and(lfaDoor()->employeesWithLeave('2026-12-01', '2026-12-31'))->toContain($leaver);
});

it('lists the employees whose approved request overlaps the range, in id order, once each, and not a pending one (AC-34)', function () {
    $w = lfaWorld();
    $a = LeaveSeed::employee('lfa-a'.uniqid());
    $b = LeaveSeed::employee('lfa-b'.uniqid());
    $pendingOnly = LeaveSeed::employee('lfa-p'.uniqid());
    $outside = LeaveSeed::employee('lfa-o'.uniqid());

    // Two approved requests for one employee, a pending one for another, an approved one outside the range for a third.
    lfaRequest($a, $w['type'], $w['branch'], '2026-12-08');
    lfaRequest($a, $w['type'], $w['branch'], '2026-12-09');
    LeaveSeed::request($b, $w['type'], $w['branch'], ['status' => 'approved', 'from_date' => '2026-11-30', 'to_date' => '2026-12-07', 'days' => '6.0000']);
    lfaRequest($pendingOnly, $w['type'], $w['branch'], '2026-12-08', 'pending');
    lfaRequest($outside, $w['type'], $w['branch'], '2026-11-20');

    $found = lfaDoor()->employeesWithLeave('2026-12-07', '2026-12-10');
    $expected = [$a, $b];

    sort($expected);

    // The overlap, not the counted date: the request that ends on the first day of the range is found, though it has no counted date in it.
    expect($found)->toBe($expected)
        ->and(lfaDoor()->employeesWithLeave('2027-01-01', '2027-01-31'))->toBe([]);

    // The pending employee is found once the request is approved: the control.
    LeaveSeed::connection()->table('leave_requests')->where('employee_id', $pendingOnly)->update(['status' => 'approved']);

    expect(lfaDoor()->employeesWithLeave('2026-12-07', '2026-12-10'))->toContain($pendingOnly);
});

it('sends no locking read: every statement of both questions is unmarked (AC-48)', function () {
    $w = lfaWorld();

    lfaRequest($w['employee'], $w['type'], $w['branch'], '2026-12-08');

    $log = AttendanceLockProbe::during(static function () use ($w): void {
        lfaDoor()->factsOf($w['employee'], '2026-12-01', '2026-12-31');
        lfaDoor()->employeesWithLeave('2026-12-01', '2026-12-31');
    });

    // Liveness: both questions ran and named the leave tables, so an empty log cannot pass.
    expect($log)->toHaveCount(2)
        ->and($log[0])->toContain('"leave_request_days"')
        ->and($log[1])->toContain('"leave_requests"');

    foreach ($log as $statement) {
        expect($statement)->not->toContain(LockMarkingGrammar::FOR_UPDATE);
        expect($statement)->not->toContain(LockMarkingGrammar::SHARED);
    }

    // Control: the probe does mark a locking read, so an unmarked log is a real answer.
    $locking = AttendanceLockProbe::during(static function () use ($w): void {
        LeaveSeed::connection()->table('leave_requests')->where('employee_id', $w['employee'])->lockForUpdate()->get();
    });

    expect($locking[0])->toContain(LockMarkingGrammar::FOR_UPDATE);
});

it('answers each tenant from its own rows when two hold the same ids, A then B then A (AC-5)', function () {
    $ids = [
        'employee' => strtoupper((string) Str::ulid()), 'branch' => strtoupper((string) Str::ulid()),
        'type' => strtoupper((string) Str::ulid()), 'request' => strtoupper((string) Str::ulid()),
    ];

    foreach (['tenant-a' => ['1.0000', true, 'afternoon', '2026-12-07'], 'tenant-b' => ['0.5000', false, 'morning', '2026-12-08']] as $tenant => [$quantity, $paid, $period, $date]) {
        AccessTenantFixture::switchTo($tenant);
        LeaveSeed::fixClock();
        LeaveSeed::employee('same-worker', ['id' => $ids['employee']]);
        LeaveSeed::connection()->table('branches')->where('id', LeaveSeed::branch())->update(['id' => $ids['branch']]);
        LeaveSeed::type('SAME', ['id' => $ids['type'], 'is_paid' => $paid]);
        LeaveSeed::request($ids['employee'], $ids['type'], $ids['branch'], [
            'id' => $ids['request'], 'status' => 'approved', 'from_date' => $date, 'to_date' => $date, 'half_day_period' => $period,
        ]);
        LeaveSeed::requestDay($ids['request'], $ids['employee'], $date, ['quantity' => $quantity]);
    }

    $read = function (string $tenant) use ($ids): array {
        AccessTenantFixture::switchTo($tenant);

        $facts = lfaDoor()->factsOf($ids['employee'], '2026-12-01', '2026-12-31');

        return [array_keys($facts), array_map(static fn (array $list): array => [$list[0]->halves, $list[0]->isPaid, $list[0]->halfDayPeriod], array_values($facts)), lfaDoor()->employeesWithLeave('2026-12-01', '2026-12-31')];
    };

    $a = $read('tenant-a');
    $b = $read('tenant-b');
    $again = $read('tenant-a');

    expect($a)->toBe([['2026-12-07'], [[2, true, 'afternoon']], [$ids['employee']]])
        ->and($b)->toBe([['2026-12-08'], [[1, false, 'morning']], [$ids['employee']]])
        ->and($again)->toBe($a);
});

it('writes nothing: both questions are reads (AC-37)', function () {
    $w = lfaWorld();

    lfaRequest($w['employee'], $w['type'], $w['branch'], '2026-12-08');

    $tables = ['leave_requests', 'leave_request_days', 'leave_ledger_entries', 'leave_balances', 'attendance_days', 'attendance_records', 'overtime_records', 'audit_logs'];
    $before = array_map(static fn (string $table): int => LeaveSeed::count($table), $tables);

    lfaDoor()->factsOf($w['employee'], '2026-12-01', '2026-12-31');
    lfaDoor()->employeesWithLeave('2026-12-01', '2026-12-31');

    expect(array_map(static fn (string $table): int => LeaveSeed::count($table), $tables))->toBe($before)
        ->and($before[0])->toBe(1);
});
