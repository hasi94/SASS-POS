<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features\GetClockStatus;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Features\GetClockStatus\GetClockStatus;
use Flexipos\Hr\Attendance\Features\GetClockStatus\GetClockStatusHandler;
use Flexipos\Hr\Attendance\Features\GetClockStatus\GetClockStatusResult;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Attendance\Settings\AttendanceSettings;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceClockWorld as World;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 15 - GetClockStatus (AC-41, D-30)
|--------------------------------------------------------------------------
|
| The state, the open session's start, branch and business date, and whether it
| is stale now. One's own state needs `clock` at the branch asked, another's
| needs `view`.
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

function attStatus(string $employee, mixed $branch, ?string $actor): GetClockStatusResult
{
    return app(GetClockStatusHandler::class)->handle(new GetClockStatus($employee, $branch, $actor));
}

it('answers out for an employee with no punch, and for one who has clocked out (AC-41)', function () {
    $w = World::make();

    $none = attStatus($w['worker'], $w['branch'], $w['worker']);

    expect([$none->state, $none->since, $none->branchId, $none->stale, $none->businessDate])->toBe(['out', null, null, false, null]);

    World::self($w, 'clock_in');
    World::at('2026-03-02T05:30:00Z');
    World::self($w, 'clock_out');

    expect(attStatus($w['worker'], $w['branch'], $w['worker'])->state)->toBe('out');
});

it('answers in and on_break with the session\'s start, branch and business date (AC-41)', function () {
    $w = World::make();
    World::self($w, 'clock_in');

    $in = attStatus($w['worker'], $w['branch'], $w['worker']);

    expect([$in->state, $in->since, $in->branchId, $in->stale, $in->businessDate])->toBe(['in', '2026-03-02T03:30:00.000Z', $w['branch'], false, '2026-03-02']);

    World::at('2026-03-02T04:00:00Z');
    World::self($w, 'break_start');

    $onBreak = attStatus($w['worker'], $w['branch'], $w['worker']);

    expect([$onBreak->state, $onBreak->since, $onBreak->businessDate])->toBe(['on_break', '2026-03-02T03:30:00.000Z', '2026-03-02']);

    World::at('2026-03-02T04:30:00Z');
    World::self($w, 'break_end');

    expect(attStatus($w['worker'], $w['branch'], $w['worker'])->state)->toBe('in');
});

it('reports a session stale only strictly past the limit now, and moves with the setting (AC-41, AC-36)', function () {
    $w = World::make();
    World::self($w, 'clock_in');

    World::at('2026-03-02T19:30:00Z');
    expect(attStatus($w['worker'], $w['branch'], $w['worker'])->stale)->toBeFalse();

    World::at('2026-03-02T19:30:00.001Z');
    expect(attStatus($w['worker'], $w['branch'], $w['worker'])->stale)->toBeTrue();

    AttendanceSeed::setting('company', null, AttendanceSettings::MAX_SESSION_HOURS, 20);

    expect(attStatus($w['worker'], $w['branch'], $w['worker'])->stale)->toBeFalse();
});

it('reads through voids: a voided clock-out reopens the session, a voided clock-in closes it (AC-41)', function () {
    $w = World::make();
    $in = AttendanceSeed::punch($w['worker'], $w['branch'], 'clock_in', '2026-03-02T01:00:00Z', '2026-03-02');
    $out = AttendanceSeed::punch($w['worker'], $w['branch'], 'clock_out', '2026-03-02T02:00:00Z', '2026-03-02');

    expect(attStatus($w['worker'], $w['branch'], $w['worker'])->state)->toBe('out');

    $correction = AttendanceSeed::correction($w['worker'], $w['branch'], $w['manager'], '2026-03-02');
    AttendanceSeed::void($out, $correction, $w['manager']);

    expect(attStatus($w['worker'], $w['branch'], $w['worker'])->state)->toBe('in');

    AttendanceSeed::void($in, $correction, $w['manager']);

    expect(attStatus($w['worker'], $w['branch'], $w['worker'])->state)->toBe('out');
});

it('needs clock at the branch asked for one\'s own state, and refuses another branch and no branch (AC-41, AC-11)', function () {
    $w = World::make();

    expect(attStatus($w['worker'], $w['branch'], $w['worker'])->state)->toBe('out');

    foreach ([$w['other'], null, 'nope', 12] as $branch) {
        World::refused(HrRefusal::NotPermitted, fn () => attStatus($w['worker'], $branch, $w['worker']));
    }
});

it('needs view, and no branch, for another employee\'s state, and view alone does not open one\'s own (AC-41)', function () {
    $w = World::make();
    $viewer = AttendanceSeed::actor('viewer', [AttendancePermissions::ATTENDANCE_VIEW]);

    expect(attStatus($w['worker'], null, $viewer)->state)->toBe('out');

    // The worker holds clock, not view: another's state is not theirs to read.
    $colleague = AttendanceSeed::employee('colleague');

    World::refused(HrRefusal::NotPermitted, fn () => attStatus($colleague, $w['branch'], $w['worker']));
    // And the viewer asking about themselves needs clock at a branch, which they lack.
    World::refused(HrRefusal::NotPermitted, fn () => attStatus($viewer, $w['branch'], $viewer));
});

it('refuses an unknown or soft-deleted employee as not_found and a malformed id as validation (AC-41)', function () {
    $w = World::make();
    $viewer = AttendanceSeed::actor('viewer', [AttendancePermissions::ATTENDANCE_VIEW]);
    $ghost = AttendanceSeed::employee('ghost', ['deleted_at' => AttendanceSeed::NOW]);

    World::refused(HrRefusal::NotFound, fn () => attStatus(strtoupper((string) Str::ulid()), null, $viewer));
    World::refused(HrRefusal::NotFound, fn () => attStatus($ghost, null, $viewer));
    World::refused(HrRefusal::Validation, fn () => attStatus('nope', null, $viewer));
});

it('shows an employee only their own session, never another\'s (AC-2)', function () {
    $w = World::make();
    World::send(World::web($w['worker'], $w['branch'], 'clock_in'), $w['manager']);
    $colleague = AttendanceSeed::employee('colleague');
    $viewer = AttendanceSeed::actor('viewer', [AttendancePermissions::ATTENDANCE_VIEW]);

    expect(attStatus($colleague, null, $viewer)->state)->toBe('out')
        ->and(attStatus($w['worker'], null, $viewer)->state)->toBe('in');
});
