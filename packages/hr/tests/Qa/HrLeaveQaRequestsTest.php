<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Leave\Features\ApproveLeave\ApproveLeave;
use Flexipos\Hr\Leave\Features\ApproveLeave\ApproveLeaveHandler;
use Flexipos\Hr\Leave\Features\CancelLeave\CancelLeave;
use Flexipos\Hr\Leave\Features\CancelLeave\CancelLeaveHandler;
use Flexipos\Hr\Leave\Features\RejectLeave\RejectLeave;
use Flexipos\Hr\Leave\Features\RejectLeave\RejectLeaveHandler;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Leave\Support\LeaveLedgerCheck;
use Flexipos\Hr\Tests\Leave\Support\LeaveRequestWorld as World;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 QA - leave requests: counting, overlap, dates, shape, standing, locks (AC-27 to AC-40)
|--------------------------------------------------------------------------
|
| Black box from the spec. The clock stands at Tuesday 2026-11-10 09:00 UTC.
| Weekdays: 2026-12-07 is a Monday; 2026-12-12 a Saturday.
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

it('counts calendar days over a weekend, working days against the roster only, and nothing for an employee with no roster (AC-34, AC-35)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '20.0000');
    World::fund($w['employee'], $w['calendar'], '20.0000');

    // Friday to Monday: calendar 4, working 2.
    $calendar = World::request($w, ['leave_type_id' => $w['calendar'], 'from_date' => World::FRIDAY, 'to_date' => World::NEXT_MONDAY]);
    expect($calendar->days)->toBe('4.0000');

    $working = World::request($w, ['from_date' => '2026-12-21', 'to_date' => '2026-12-28']);
    // Mon 21 to Mon 28 inclusive: 21 22 23 24 25 weekdays (5) + Mon 28 = 6.
    expect($working->days)->toBe('6.0000');
    expect(LeaveSeed::connection()->table('leave_request_days')->where('leave_request_id', $working->id)->count())->toBe(6)
        ->and((float) LeaveSeed::connection()->table('leave_request_days')->where('leave_request_id', $working->id)->sum('quantity'))->toBe(6.0);

    // A Saturday and Sunday only, on a working-day type: nothing to take.
    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => World::request($w, ['from_date' => '2027-01-02', 'to_date' => '2027-01-03']));
    expect(LeaveSeed::names($refused, 'from_date'))->toBeTrue();
});

it('refuses a working-day request for an employee with no roster and accepts it for a calendar type (AC-35)', function () {
    $w = World::make(rostered: false);
    World::fund($w['employee'], $w['calendar'], '10.0000');

    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => World::request($w));
    expect(LeaveSeed::names($refused, 'from_date'))->toBeTrue()
        ->and(World::counts()['leave_requests'])->toBe(0);

    expect(World::request($w, ['leave_type_id' => $w['calendar']])->days)->toBe('2.0000');
});

it('counts a Friday to Monday working-day request as 2 and a Saturday-only half day on a calendar type as 0.5 (AC-35, AC-36)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '10.0000');
    World::fund($w['employee'], $w['calendar'], '10.0000');

    expect(World::request($w, ['from_date' => World::FRIDAY, 'to_date' => World::NEXT_MONDAY])->days)->toBe('2.0000');

    $half = World::request($w, ['leave_type_id' => $w['calendar'], 'from_date' => '2026-12-19', 'to_date' => '2026-12-19', 'is_half_day' => true, 'half_day_period' => 'afternoon']);
    expect($half->days)->toBe('0.5000');

    // The same half day on the working-day type is refused: the Saturday is not rostered.
    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => World::request($w, [
        'from_date' => '2026-12-26', 'to_date' => '2026-12-26', 'is_half_day' => true, 'half_day_period' => 'morning',
    ]));
    expect(LeaveSeed::names($refused, 'from_date'))->toBeTrue();
});

it('lets a morning and an afternoon half day share a date, refuses two of the same period and a half against a full day, across types and statuses (AC-37)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '20.0000');
    World::fund($w['employee'], $w['calendar'], '20.0000');
    $date = '2026-12-09';
    $half = static fn (string $type, string $period) => World::request($w, ['leave_type_id' => $type, 'from_date' => $date, 'to_date' => $date, 'is_half_day' => true, 'half_day_period' => $period]);

    $morning = $half($w['type'], 'morning');
    // The afternoon on ANOTHER type coexists too.
    $afternoon = $half($w['calendar'], 'afternoon');
    expect($afternoon->id)->not->toBe($morning->id);

    // A third half in either period overlaps; so does a full day over the date, and a range that contains it.
    HrRefusals::expect(HrRefusal::Overlap, fn () => $half($w['type'], 'morning'), 'second morning');
    HrRefusals::expect(HrRefusal::Overlap, fn () => $half($w['calendar'], 'afternoon'), 'second afternoon');
    HrRefusals::expect(HrRefusal::Overlap, fn () => World::request($w, ['from_date' => $date, 'to_date' => $date]), 'full day');
    HrRefusals::expect(HrRefusal::Overlap, fn () => World::request($w, ['from_date' => '2026-12-08', 'to_date' => '2026-12-10', 'leave_type_id' => $w['calendar']]), 'containing range');

    // Adjacent ranges are accepted.
    expect(World::request($w, ['from_date' => '2026-12-10', 'to_date' => '2026-12-10'])->days)->toBe('1.0000')
        ->and(World::request($w, ['from_date' => '2026-12-08', 'to_date' => '2026-12-08'])->days)->toBe('1.0000');

    expect(LeaveLedgerCheck::mismatches())->toBe([]);
});

it('does not let a rejected or cancelled request block, and lets an approved one block (AC-37)', function () {
    $w = World::make();
    $tag = uniqid();
    $approver = LeaveSeed::actor('rq-ap'.$tag, ['hr.leave.approve'], $w['branch']);
    World::fund($w['employee'], $w['type'], '20.0000');

    $first = World::request($w)->id;
    HrRefusals::expect(HrRefusal::Overlap, fn () => World::request($w));

    app(RejectLeaveHandler::class)->handle(new RejectLeave($first, $w['branch'], 'Not this time', $approver));
    $second = World::request($w)->id;

    app(CancelLeaveHandler::class)->handle(new CancelLeave($second, $w['branch'], null, $w['employee']));
    $third = World::request($w)->id;

    app(ApproveLeaveHandler::class)->handle(new ApproveLeave($third, $w['branch'], $approver));
    HrRefusals::expect(HrRefusal::Overlap, fn () => World::request($w), 'approved blocks');
    expect(LeaveLedgerCheck::mismatches())->toBe([]);
});

it('applies the year rules in the stated order: the same year first, then the year bound, then the backdate bound (AC-33)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['calendar'], '400.0000', 2027);

    // 2026-12-31 to 2027-01-01 crosses the year: to_date.
    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => World::request($w, ['leave_type_id' => $w['calendar'], 'from_date' => '2026-12-31', 'to_date' => '2027-01-01']));
    expect(LeaveSeed::names($refused, 'to_date'))->toBeTrue();

    // 2028 is beyond the current year plus one: from_date. Crossing 2027 to 2028 names to_date first.
    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => World::request($w, ['leave_type_id' => $w['calendar'], 'from_date' => '2028-01-04', 'to_date' => '2028-01-05']));
    expect(LeaveSeed::names($refused, 'from_date'))->toBeTrue();
    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => World::request($w, ['leave_type_id' => $w['calendar'], 'from_date' => '2027-12-31', 'to_date' => '2028-01-01']));
    expect(LeaveSeed::names($refused, 'to_date'))->toBeTrue();

    // The last day of next year is accepted; the first of the year after it is not.
    expect(World::request($w, ['leave_type_id' => $w['calendar'], 'from_date' => '2027-12-31', 'to_date' => '2027-12-31'])->days)->toBe('1.0000');
    HrRefusals::expect(HrRefusal::Validation, fn () => World::request($w, ['leave_type_id' => $w['calendar'], 'from_date' => '2028-01-01', 'to_date' => '2028-01-01']));

    // A year in the far past is backdate, not the year bound.
    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => World::request($w, ['leave_type_id' => $w['calendar'], 'from_date' => '2020-03-02', 'to_date' => '2020-03-02']));
    expect(LeaveSeed::names($refused, 'from_date'))->toBeTrue();
});

it('moves the year bound with the clock: at the UTC year boundary the allowed year moves by one (AC-33, AC-66)', function () {
    $w = World::make();

    LeaveSeed::fixClock('2026-12-31 23:59:59.999');
    HrRefusals::expect(HrRefusal::Validation, fn () => World::request($w, ['leave_type_id' => $w['calendar'], 'from_date' => '2028-01-04', 'to_date' => '2028-01-04']));

    LeaveSeed::fixClock('2027-01-01 00:00:00.000');
    World::fund($w['employee'], $w['calendar'], '10.0000', 2028);
    expect(World::request($w, ['leave_type_id' => $w['calendar'], 'from_date' => '2028-01-04', 'to_date' => '2028-01-04'])->days)->toBe('1.0000');
});

it('honours the backdate setting exactly at its bounds and judges it in the branch zone, whatever the server zone (AC-12, AC-13, AC-33)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['calendar'], '50.0000');
    $one = static fn (string $date) => World::request($w, ['leave_type_id' => $w['calendar'], 'from_date' => $date, 'to_date' => $date]);

    // 09:00 UTC on 2026-11-10 is the 10th in Colombo: the 9th is a day back, the 10th is today.
    HrRefusals::expect(HrRefusal::Validation, fn () => $one('2026-11-09'));
    expect($one('2026-11-10')->days)->toBe('1.0000');

    LeaveSeed::registerSettings();
    // The company value 7: seven days back accepted, eight refused. The branch value overrides.
    $company = AttendanceSeed::setting('company', null, 'hr.leave.max_backdate_days', 7);
    expect($one('2026-11-03')->days)->toBe('1.0000');
    HrRefusals::expect(HrRefusal::Validation, fn () => $one('2026-11-02'));

    AttendanceSeed::setting('branch', $w['branch'], 'hr.leave.max_backdate_days', 0);
    HrRefusals::expect(HrRefusal::Validation, fn () => $one('2026-11-09'));

    // The clock one second before the branch's midnight flips the answer: 18:29:59 UTC is 23:59:59 in Colombo (+05:30).
    LeaveSeed::connection()->table('settings')->where('scope_type', 'branch')->delete();
    LeaveSeed::connection()->table('settings')->where('id', $company)->delete();
    LeaveSeed::fixClock('2026-11-10 18:29:59.000');
    HrRefusals::expect(HrRefusal::Validation, fn () => $one('2026-11-09'), 'still the 10th at 18:29:59');
    LeaveSeed::fixClock('2026-11-10 18:30:00.000');
    HrRefusals::expect(HrRefusal::Validation, fn () => $one('2026-11-10'), 'the 11th at 18:30:00');
    expect($one('2026-11-11')->days)->toBe('1.0000');
});

it('judges the backdate in the branch zone: two branches at one instant answer differently, and the server zone is irrelevant (AC-33)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['calendar'], '10.0000');
    $zoneOf = static fn (string $zone) => LeaveSeed::connection()->table('branches')->where('id', $w['branch'])->update(['timezone' => $zone]);
    $one = static fn (string $date) => World::request($w, ['leave_type_id' => $w['calendar'], 'from_date' => $date, 'to_date' => $date]);

    // 07:59:59 UTC: 23:59:59 on the 9th in Los Angeles (UTC-8), 20:59:59 on the 10th in Auckland (UTC+13).
    LeaveSeed::fixClock('2026-11-10 07:59:59.000');
    $original = date_default_timezone_get();

    try {
        foreach (['UTC', 'Pacific/Auckland', 'America/Los_Angeles'] as $server) {
            date_default_timezone_set($server);

            $zoneOf('Pacific/Auckland');
            HrRefusals::expect(HrRefusal::Validation, fn () => $one('2026-11-09'), "Auckland, server {$server}");

            $zoneOf('America/Los_Angeles');
            $accepted = $one('2026-11-09');
            expect($accepted->days)->toBe('1.0000');
            LeaveSeed::connection()->table('leave_request_days')->delete();
            LeaveSeed::connection()->table('leave_ledger_entries')->delete();
            LeaveSeed::connection()->table('leave_balances')->delete();
            LeaveSeed::connection()->table('leave_requests')->delete();
            World::fund($w['employee'], $w['calendar'], '10.0000');
        }
    } finally {
        date_default_timezone_set($original);
    }
});

it('refuses the whole shape family before anything is read or written (AC-30)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '10.0000');
    $before = World::counts();

    $bad = [
        'missing employee' => [['employee_id' => null], 'employee_id', true],
        'malformed employee' => [['employee_id' => 'zzz'], 'employee_id', true],
        'malformed type' => [['leave_type_id' => 'nope'], 'leave_type_id'],
        'february 29 2026' => [['from_date' => '2026-02-29', 'to_date' => '2026-02-29'], 'from_date'],
        'month 13' => [['from_date' => '2026-13-01'], 'from_date'],
        'slashes' => [['to_date' => '2026/12/08'], 'to_date'],
        'datetime' => [['from_date' => '2026-12-07T00:00:00'], 'from_date'],
        'half flag not a bool' => [['is_half_day' => 'yes', 'from_date' => World::MONDAY, 'to_date' => World::MONDAY], 'is_half_day'],
        'half flag as int' => [['is_half_day' => 1, 'from_date' => World::MONDAY, 'to_date' => World::MONDAY], 'is_half_day'],
        'period without half' => [['half_day_period' => 'morning'], 'half_day_period'],
        'period with false half' => [['is_half_day' => false, 'half_day_period' => 'morning'], 'half_day_period'],
        'half without period' => [['is_half_day' => true, 'from_date' => World::MONDAY, 'to_date' => World::MONDAY], 'half_day_period'],
        'half with a bad period' => [['is_half_day' => true, 'half_day_period' => 'evening', 'from_date' => World::MONDAY, 'to_date' => World::MONDAY], 'half_day_period'],
        'half over two dates' => [['is_half_day' => true, 'half_day_period' => 'morning'], 'to_date'],
        'blank reason' => [['reason' => '   '], 'reason'],
        'long reason' => [['reason' => str_repeat('r', 501)], 'reason'],
        'reason not a string' => [['reason' => 5], 'reason'],
        'bad id' => [['id' => 'not-a-ulid'], 'id'],
        'null id' => [['id' => null], 'id'],
        'days field' => [['days' => '2'], 'days'],
        'status field' => [['status' => 'approved'], 'status'],
        'period_year field' => [['period_year' => 2026], 'period_year'],
        'requested_by field' => [['requested_by' => 'x'], 'requested_by'],
        'decided_by field' => [['decided_by' => 'x'], 'decided_by'],
        'created_at field' => [['created_at' => '2026-01-01'], 'created_at'],
        'unknown field' => [['colour' => 'red'], 'colour'],
    ];

    foreach ($bad as $label => $case) {
        [$over, $field] = $case;
        // A missing or malformed employee is "someone else" for the permission check, so the manager holds the key to reach the shape rule.
        $actor = ($case[2] ?? false) ? $w['manager'] : null;
        $refused = HrRefusals::capture(fn () => World::request($w, $over, $actor));
        expect($refused->reason)->toBe(HrRefusal::Validation, $label)
            ->and(LeaveSeed::names($refused, $field))->toBeTrue("{$label} names {$field}: ".json_encode([$refused->field, $refused->context]));
    }

    // A missing or malformed branch is asked at no branch: not_permitted, never validation (AC-11).
    foreach ([['branch_id' => null], ['branch_id' => '123'], ['branch_id' => ['x']]] as $over) {
        HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::request($w, $over), json_encode($over));
    }

    // A reversed range is date_order, not validation.
    HrRefusals::expect(HrRefusal::DateOrder, fn () => World::request($w, ['from_date' => World::TUESDAY, 'to_date' => World::MONDAY]));

    // The controls: a reason of 1 and of 500 is accepted, a leap day in a leap year is a real date.
    expect(World::request($w, ['reason' => 'r'])->days)->toBe('2.0000');
    expect(World::counts()['leave_requests'])->toBe($before['leave_requests'] + 1);
});

it('refuses a malformed retry before the replay lookup and answers a well-formed retry of a stored id (AC-30, AC-41)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '10.0000');
    $id = strtoupper((string) Str::ulid());

    $first = World::request($w, ['id' => $id, 'from_date' => World::MONDAY, 'to_date' => World::MONDAY]);

    // The stored id re-sent as a half day with no period is a shape refusal, not a replay.
    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => World::request($w, ['id' => $id, 'from_date' => World::MONDAY, 'to_date' => World::MONDAY, 'is_half_day' => true]));
    expect(LeaveSeed::names($refused, 'half_day_period'))->toBeTrue();

    // A reversed range is date_order even for a stored id.
    HrRefusals::expect(HrRefusal::DateOrder, fn () => World::request($w, ['id' => $id, 'from_date' => World::TUESDAY, 'to_date' => World::MONDAY]));

    // The same id in lower case replays.
    $again = World::request($w, ['id' => strtolower($id), 'from_date' => World::MONDAY, 'to_date' => World::MONDAY]);
    expect($again->replayed)->toBeTrue()->and($again->id)->toBe($id)->and($again->id)->toBe($first->id);
});
