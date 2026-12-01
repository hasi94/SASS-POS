<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Days;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Days\AttendanceForLeave;
use Flexipos\Hr\Attendance\Days\DayRecalculator;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceDayWorld as World;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Illuminate\Database\Events\QueryExecuted;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-045 fix round W-6 - the approved leave of a range is read once, not once a date
|--------------------------------------------------------------------------
|
| The refresh door and the rebuild work out many dates under one employee lock,
| so they read the employee's approved leave once for the whole range and hand
| each date its own facts. Only the entries that recalculate one date at a time
| (the clock event and the correction, here the recalculation called with no
| facts) keep one read per date. The count is of the SELECT statements that name
| the leave days table, taken from the query log, so a regression to a read per
| date shows as thirty, not as a slow test.
*/

uses(TestCase::class);

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * Count the SELECT statements naming the leave days table that run while the callback does.
 *
 * @param  callable(): mixed  $work
 */
function alrcReads(callable $work): int
{
    $tally = new \stdClass;
    $tally->count = 0;

    // The listener stays registered for the rest of the test, but the count is read as soon as the work returns.
    app('events')->listen(QueryExecuted::class, static function (QueryExecuted $query) use ($tally): void {
        if (preg_match('/\A\s*select\b.*\bfrom\s+"leave_request_days"/is', $query->sql) === 1) {
            $tally->count++;
        }
    });

    $work();

    return $tally->count;
}

/**
 * An employee with one approved request that counts every date of December 2026 from the 1st to the 30th.
 *
 * @return array{branch: string, employee: string, rebuilder: string, dates: list<string>, request: string}
 */
function alrcWorld(): array
{
    $w = World::make('2026-12-31 03:00:00.000');
    $shift = AttendanceSeed::shift('ALRC'.strtoupper(substr(uniqid(), -7)), ['break_minutes' => 0]);
    AttendanceSeed::assignment($w['employee'], $shift, ['weekdays' => [1, 2, 3, 4, 5]]);

    $type = LeaveSeed::type('ALRC'.strtoupper(substr(uniqid(), -7)));
    $dates = [];

    for ($day = 1; $day <= 30; $day++) {
        $dates[] = sprintf('2026-12-%02d', $day);
    }

    $request = LeaveSeed::request($w['employee'], $type, $w['branch'], ['status' => 'approved', 'from_date' => '2026-12-01', 'to_date' => '2026-12-30', 'days' => '30.0000']);

    foreach ($dates as $date) {
        LeaveSeed::requestDay($request, $w['employee'], $date);
    }

    return ['branch' => $w['branch'], 'employee' => $w['employee'], 'rebuilder' => $w['rebuilder'], 'dates' => $dates, 'request' => $request];
}

it('reads the approved leave once for a thirty-date refresh, and writes all thirty rows (W-6)', function () {
    $w = alrcWorld();
    $door = app(AttendanceForLeave::class);
    $result = null;

    $reads = alrcReads(function () use ($w, $door, &$result): void {
        $result = AttendanceSeed::connection()->transaction(fn () => $door->refreshDays($w['employee'], $w['dates'], AttendanceSeed::ms('2026-12-31T03:00:00Z'), $w['rebuilder']));
    });

    // Liveness: every date was refreshed and carries the leave, so the single read fed thirty rows.
    expect($reads)->toBe(1)
        ->and($result->written)->toBe(30)
        ->and(World::days($w['employee']))->toHaveCount(30)
        ->and(AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $w['employee'])->where('leave_request_id', $w['request'])->count())->toBe(30);
});

it('reads the approved leave once per employee for a thirty-date rebuild (W-6)', function () {
    $w = alrcWorld();
    $result = null;

    $reads = alrcReads(function () use ($w, &$result): void {
        $result = World::rebuild('2026-12-01', '2026-12-30', $w['rebuilder'], ['employee_id' => $w['employee']]);
    });

    expect($reads)->toBe(1)
        ->and($result->daysWritten)->toBe(30)
        ->and(AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $w['employee'])->where('leave_request_id', $w['request'])->count())->toBe(30);
});

it('keeps one read per date where a date is recalculated alone, the clock event and the correction path (W-6 control)', function () {
    $w = alrcWorld();
    $recalculator = app(DayRecalculator::class);

    $reads = alrcReads(function () use ($w, $recalculator): void {
        AttendanceSeed::connection()->transaction(function () use ($w, $recalculator): void {
            $context = $recalculator->context();

            foreach (['2026-12-01', '2026-12-02', '2026-12-03'] as $date) {
                $recalculator->recalculate($context, $w['employee'], $date, AttendanceSeed::ms('2026-12-31T03:00:00Z'), null);
            }
        });
    });

    // The counter sees reads (it is not blind) and the per-date entry reads each date's own.
    expect($reads)->toBe(3);
});
