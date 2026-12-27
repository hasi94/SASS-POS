<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features\ApproveOvertime;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceDayWorld as World;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceLockProbe;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Attendance\Support\LockMarkingGrammar;
use Flexipos\Hr\Tests\Support\HrFailingAudit;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 18 - ApproveOvertime (AC-64, AC-73, D-20, D-44)
|--------------------------------------------------------------------------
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
 * A day and its pending overtime record for the world's employee, at the world's branch.
 *
 * @param  array<string, string>  $w
 * @param  array<string, mixed>  $overrides
 * @return array{day: string, record: string}
 */
function attOvertimeOf(array $w, array $overrides = [], bool $locked = false): array
{
    $day = AttendanceSeed::day($w['employee'], '2026-03-02', ['status' => 'present', 'worked_minutes' => 570, 'overtime_minutes' => 90, 'is_locked' => $locked, 'locked_ref' => $locked ? 'PAY-1' : null, 'locked_at' => $locked ? AttendanceSeed::NOW : null]);

    return ['day' => $day, 'record' => AttendanceSeed::overtime($w['employee'], '2026-03-02', $day, $w['branch'], $overrides)];
}

it('approves a pending record, changes neither its minutes nor its multiplier, and writes one audit row (AC-64)', function () {
    $w = World::make();
    $ot = attOvertimeOf($w, ['rate_multiplier' => '1.7500']);

    World::approveOvertime($ot['record'], $w['branch'], $w['manager']);

    expect(AttendanceSeed::row('overtime_records', $ot['record']))->toMatchArray([
        'status' => 'approved', 'approved_by' => $w['manager'], 'approved_at' => World::NOW, 'updated_at' => World::NOW,
        'minutes' => 90, 'rejected_by' => null, 'rejected_at' => null, 'decision_note' => null,
    ])
        ->and((float) AttendanceSeed::row('overtime_records', $ot['record'])['rate_multiplier'])->toBe(1.75);

    $audit = HrSeed::onlyAuditRow();

    expect($audit['action'])->toBe('overtime_approved')
        ->and($audit['subject_type'])->toBe('overtime_record')
        ->and($audit['subject_id'])->toBe($ot['record'])
        ->and($audit['actor_id'])->toBe($w['manager'])
        ->and($audit['before'])->toMatchArray(['status' => 'pending', 'minutes' => 90, 'approved_by' => null])
        ->and($audit['after'])->toMatchArray(['status' => 'approved', 'minutes' => 90, 'rate_multiplier' => '1.7500', 'approved_by' => $w['manager']]);
});

it('refuses the employee concerned as decider, and a record that is not pending (AC-64)', function () {
    $w = World::make();
    AttendanceSeed::grant($w['employee'], [AttendancePermissions::ATTENDANCE_APPROVE_OVERTIME], $w['branch']);
    $ot = attOvertimeOf($w);
    $before = AttendanceSeed::snapshot('overtime_records');

    HrRefusals::expect(HrRefusal::SelfApproval, fn () => World::approveOvertime($ot['record'], $w['branch'], $w['employee']));

    expect(AttendanceSeed::snapshot('overtime_records'))->toBe($before)
        ->and(HrSeed::audit())->toBe([]);

    World::approveOvertime($ot['record'], $w['branch'], $w['manager']);

    HrRefusals::expect(HrRefusal::NotPending, fn () => World::approveOvertime($ot['record'], $w['branch'], $w['manager']));
});

it('refuses a record that was rejected, cancelled or approved as not_pending (AC-64)', function (string $status) {
    $w = World::make();
    $ot = attOvertimeOf($w, ['status' => $status]);
    $before = AttendanceSeed::snapshot('overtime_records');

    HrRefusals::expect(HrRefusal::NotPending, fn () => World::approveOvertime($ot['record'], $w['branch'], $w['manager']));

    expect(AttendanceSeed::snapshot('overtime_records'))->toBe($before);
})->with(['approved', 'rejected', 'cancelled']);

it('refuses a record whose day is locked, and writes nothing (AC-64)', function () {
    $w = World::make();
    $ot = attOvertimeOf($w, [], true);
    $before = AttendanceSeed::snapshot('overtime_records');

    HrRefusals::expect(HrRefusal::DayLocked, fn () => World::approveOvertime($ot['record'], $w['branch'], $w['manager']));

    expect(AttendanceSeed::snapshot('overtime_records'))->toBe($before)
        ->and(HrSeed::audit())->toBe([]);
});

it('is not permitted for a holder at another branch, a branch that is not the record\'s, and no branch (AC-64, D-44)', function () {
    $w = World::make();
    $ot = attOvertimeOf($w);
    $wide = AttendanceSeed::actor('wide-overtime', [AttendancePermissions::ATTENDANCE_APPROVE_OVERTIME]);
    $before = AttendanceSeed::snapshot('overtime_records');

    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::approveOvertime($ot['record'], $w['branch'], $w['rival']), 'the rival states the record\'s branch');
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::approveOvertime($ot['record'], $w['other'], $w['rival']), 'the rival states their own branch');
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::approveOvertime($ot['record'], $w['other'], $wide), 'a company-wide holder states another branch');
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::approveOvertime($ot['record'], null, $wide), 'no branch');
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::approveOvertime($ot['record'], 'not-a-branch', $wide), 'a malformed branch');

    expect(AttendanceSeed::snapshot('overtime_records'))->toBe($before);

    World::approveOvertime($ot['record'], $w['branch'], $wide);

    expect(AttendanceSeed::row('overtime_records', $ot['record'])['status'])->toBe('approved');
});

it('asks the permission first, so an unknown id is learned only by a holder (AC-11)', function () {
    $w = World::make();
    $ghost = strtoupper((string) Str::ulid());

    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::approveOvertime($ghost, $w['branch'], $w['viewer']));
    HrRefusals::expect(HrRefusal::NotFound, fn () => World::approveOvertime($ghost, $w['branch'], $w['manager']));
    HrRefusals::expect(HrRefusal::Validation, fn () => World::approveOvertime('nope', $w['branch'], $w['manager']));
});

it('locks the employees ascending, then the record for update, then the day under a shared lock (Ruling 4)', function () {
    $w = World::make();
    $ot = attOvertimeOf($w);

    $inside = AttendanceLockProbe::inTransaction(AttendanceLockProbe::during(fn () => World::approveOvertime($ot['record'], $w['branch'], $w['manager'])));

    $ids = [$w['employee'], $w['manager']];
    sort($ids, SORT_STRING);

    expect($inside[0])->toContain('"employees"')->and($inside[0])->toContain(LockMarkingGrammar::FOR_UPDATE)->and($inside[0])->toContain($ids[0])
        ->and($inside[1])->toContain('"employees"')->and($inside[1])->toContain(LockMarkingGrammar::FOR_UPDATE)->and($inside[1])->toContain($ids[1])
        ->and(AttendanceLockProbe::firstOn($inside, 'overtime_records'))->toBe(2)
        ->and($inside[2])->toContain(LockMarkingGrammar::FOR_UPDATE)
        ->and(AttendanceLockProbe::firstOn($inside, 'attendance_days'))->toBe(3)
        ->and($inside[3])->toContain(LockMarkingGrammar::SHARED);
});

it('persists neither the status nor its audit row when a failure arrives after both were written (AC-73)', function () {
    $w = World::make();
    $ot = attOvertimeOf($w);

    expect(fn () => HrFailingAudit::during(fn () => World::approveOvertime($ot['record'], $w['branch'], $w['manager'])))->toThrow(\RuntimeException::class);

    expect(AttendanceSeed::row('overtime_records', $ot['record'])['status'])->toBe('pending')
        ->and(HrSeed::audit())->toBe([]);

    World::approveOvertime($ot['record'], $w['branch'], $w['manager']);

    expect(AttendanceSeed::row('overtime_records', $ot['record'])['status'])->toBe('approved')
        ->and(HrSeed::audit())->toHaveCount(1);
});
