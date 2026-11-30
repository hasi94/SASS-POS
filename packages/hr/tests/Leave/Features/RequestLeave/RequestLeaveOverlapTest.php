<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features\RequestLeave;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Tests\Leave\Support\LeaveRequestWorld as World;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 plan step 12 - RequestLeave: overlap across leave types and requests
| (AC-37)
|--------------------------------------------------------------------------
|
| An employee's pending and approved requests are one time line: a new request
| may not intersect any of them, whatever the type. Rejected and cancelled ones
| never block. The range decides, not the counted dates.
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
 * @param  array<string, string>  $w
 * @param  array<string, mixed>  $over
 */
function leaveOvSeed(array $w, array $over = []): string
{
    return LeaveSeed::request($w['employee'], $over['leave_type_id'] ?? $w['calendar'], $w['branch'], $over);
}

it('refuses a request that intersects a pending or approved one of another type, and one that abuts it succeeds (AC-37)', function (string $status) {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '10.0000');
    leaveOvSeed($w, ['status' => $status, 'from_date' => World::MONDAY, 'to_date' => World::TUESDAY]);

    $refused = HrRefusals::expect(HrRefusal::Overlap, fn () => World::request($w, ['from_date' => World::TUESDAY, 'to_date' => '2026-12-09']));

    expect($refused->field)->toBe('from_date')
        ->and(World::counts()['leave_requests'])->toBe(1);

    // Adjacent: one ends the day before the other starts.
    expect(World::request($w, ['from_date' => '2026-12-09', 'to_date' => '2026-12-09'])->replayed)->toBeFalse();
})->with(['pending', 'approved']);

it('is not blocked by a rejected or a cancelled request (AC-37)', function (string $status) {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '10.0000');
    leaveOvSeed($w, ['status' => $status]);

    expect(World::request($w)->days)->toBe('2.0000');
})->with(['rejected', 'cancelled']);

it('lets a request succeed once the one it overlapped is cancelled (AC-37)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '10.0000');
    $existing = leaveOvSeed($w);

    HrRefusals::expect(HrRefusal::Overlap, fn () => World::request($w));

    LeaveSeed::connection()->table('leave_requests')->where('id', $existing)->update(['status' => 'cancelled']);

    expect(World::request($w)->replayed)->toBeFalse();
});

it('is not blocked by another employee\'s request (AC-37)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '10.0000');
    LeaveSeed::request(LeaveSeed::employee('rq-other'.uniqid()), $w['calendar'], $w['branch']);

    expect(World::request($w)->replayed)->toBeFalse();
});

it('judges the whole range: a weekend duplicate is refused though the weekend counts nothing (AC-37, M5)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '10.0000');
    World::fund($w['employee'], $w['calendar'], '10.0000');

    // Friday to Monday under the working-day type counts Friday and Monday only.
    World::request($w, ['from_date' => World::FRIDAY, 'to_date' => World::NEXT_MONDAY]);

    // A calendar-day request for the weekend inside it counts the Saturday and the Sunday, which the first never counted.
    HrRefusals::expect(HrRefusal::Overlap, fn () => World::request($w, ['leave_type_id' => $w['calendar'], 'from_date' => World::SATURDAY, 'to_date' => '2026-12-13']));

    // Beside it, not inside it, is fine.
    expect(World::request($w, ['leave_type_id' => $w['calendar'], 'from_date' => '2026-12-15', 'to_date' => '2026-12-15'])->replayed)->toBeFalse();
});

it('allows a morning and an afternoon half day on one date and refuses the same period twice (AC-37)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '10.0000');
    $half = fn (string $period) => World::request($w, ['is_half_day' => true, 'half_day_period' => $period, 'from_date' => World::MONDAY, 'to_date' => World::MONDAY]);

    $half('morning');
    $half('afternoon');

    expect(World::counts()['leave_requests'])->toBe(2);

    HrRefusals::expect(HrRefusal::Overlap, fn () => $half('morning'));
    HrRefusals::expect(HrRefusal::Overlap, fn () => $half('afternoon'));
});

it('refuses a half day against a full day on that date, and a full day against two half days (AC-37)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '10.0000');

    World::request($w, ['from_date' => World::MONDAY, 'to_date' => World::MONDAY]);

    HrRefusals::expect(HrRefusal::Overlap, fn () => World::request($w, ['is_half_day' => true, 'half_day_period' => 'morning', 'from_date' => World::MONDAY, 'to_date' => World::MONDAY]));

    $half = fn (string $period) => World::request($w, ['is_half_day' => true, 'half_day_period' => $period, 'from_date' => World::TUESDAY, 'to_date' => World::TUESDAY]);
    $half('morning');
    $half('afternoon');

    HrRefusals::expect(HrRefusal::Overlap, fn () => World::request($w, ['from_date' => World::TUESDAY, 'to_date' => World::TUESDAY]));
});

it('counts the requests of every type and every request together: three requests, one overlap with the last (AC-37)', function () {
    $w = World::make();
    World::fund($w['employee'], $w['type'], '10.0000');
    World::fund($w['employee'], $w['calendar'], '10.0000');

    World::request($w, ['from_date' => World::MONDAY, 'to_date' => World::MONDAY]);
    World::request($w, ['leave_type_id' => $w['calendar'], 'from_date' => '2026-12-10', 'to_date' => '2026-12-10']);
    World::request($w, ['from_date' => '2026-12-14', 'to_date' => '2026-12-15']);

    HrRefusals::expect(HrRefusal::Overlap, fn () => World::request($w, ['leave_type_id' => $w['calendar'], 'from_date' => '2026-12-08', 'to_date' => '2026-12-14']));
});
