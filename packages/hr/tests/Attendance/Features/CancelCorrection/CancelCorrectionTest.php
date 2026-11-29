<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features\CancelCorrection;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceCorrectionWorld as World;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceLockProbe;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Attendance\Support\LockMarkingGrammar;
use Flexipos\Hr\Tests\Support\HrFailingAudit;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 16 - CancelCorrection (AC-51, D-44)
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

it('lets the requester cancel their own pending correction, with one audit row (AC-51)', function () {
    $w = World::make();
    $id = World::pending($w, [['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02T03:30:00Z']]);

    World::cancel($id, $w['branch'], $w['requester']);

    expect(AttendanceSeed::row('attendance_corrections', $id))->toMatchArray(['status' => 'cancelled', 'decided_by' => null, 'updated_at' => World::NOW])
        ->and(AttendanceSeed::count('attendance_records'))->toBe(0);

    $audit = HrSeed::onlyAuditRow();

    expect($audit['action'])->toBe('attendance_correction_cancelled')
        ->and($audit['actor_id'])->toBe($w['requester'])
        ->and($audit['before']['status'])->toBe('pending')
        ->and($audit['after']['status'])->toBe('cancelled');
});

it('refuses everyone else, the approver and the employee concerned included, as not_permitted (AC-51)', function () {
    $w = World::make();
    AttendanceSeed::grant($w['approver'], [AttendancePermissions::ATTENDANCE_REQUEST_CORRECTIONS], $w['branch']);
    $id = World::pending($w, [['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02T03:30:00Z']]);
    $before = World::counts();

    $byApprover = HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::cancel($id, $w['branch'], $w['approver']), 'a third person holding the key');
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::cancel($id, $w['branch'], $w['employee']), 'the employee concerned, who did not request it');

    expect($byApprover->context)->toBe(['permission' => 'hr.attendance.request_corrections'])
        ->and(World::counts())->toBe($before)
        ->and(AttendanceSeed::row('attendance_corrections', $id)['status'])->toBe('pending');
});

it('refuses a correction that is not pending (AC-51)', function (string $status) {
    $w = World::make();
    $id = World::pending($w, [['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02T03:30:00Z']], ['status' => $status]);
    $before = World::counts();

    HrRefusals::expect(HrRefusal::NotPending, fn () => World::cancel($id, $w['branch'], $w['requester']));

    expect(World::counts())->toBe($before);
})->with(['approved', 'rejected', 'cancelled']);

it('is not permitted for a holder at another branch, a branch that is not the correction\'s, and no branch (D-44)', function () {
    $w = World::make();
    $id = World::pending($w, [['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02T03:30:00Z']], ['requested_by' => $w['rival']]);
    $wide = AttendanceSeed::actor('wide-requester', [AttendancePermissions::ATTENDANCE_REQUEST_CORRECTIONS]);
    $before = World::counts();

    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::cancel($id, $w['branch'], $w['rival']), 'the requester holds the key at the other branch only');
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::cancel($id, $w['other'], $w['rival']), 'the requester states their own branch, not the correction\'s');
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::cancel($id, null, $wide));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::cancel($id, $w['other'], $wide));

    expect(World::counts())->toBe($before);
});

it('asks the permission first and reads a malformed id as validation (AC-11)', function () {
    $w = World::make();
    $ghost = '01HZZZZZZZZZZZZZZZZZZZZZZZ';

    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::cancel($ghost, $w['branch'], $w['approver']));
    HrRefusals::expect(HrRefusal::NotFound, fn () => World::cancel($ghost, $w['branch'], $w['requester']));
    HrRefusals::expect(HrRefusal::Validation, fn () => World::cancel('nope', $w['branch'], $w['requester']));
});

it('locks the subject and the actor exclusively in ascending order, then the correction (Ruling 4)', function () {
    $w = World::make();
    $id = World::pending($w, [['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02T03:30:00Z']]);

    $inside = AttendanceLockProbe::inTransaction(AttendanceLockProbe::during(fn () => World::cancel($id, $w['branch'], $w['requester'])));

    $ids = [$w['employee'], $w['requester']];
    sort($ids, SORT_STRING);

    expect($inside[0])->toContain('"employees"')->and($inside[0])->toContain(LockMarkingGrammar::FOR_UPDATE)->and($inside[0])->toContain($ids[0])
        ->and($inside[1])->toContain('"employees"')->and($inside[1])->toContain(LockMarkingGrammar::FOR_UPDATE)->and($inside[1])->toContain($ids[1])
        ->and(AttendanceLockProbe::firstOn($inside, 'attendance_corrections'))->toBe(2);
});

it('persists neither the status nor its audit row when a failure arrives after both were written (AC-73)', function () {
    $w = World::make();
    $id = World::pending($w, [['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02T03:30:00Z']]);

    expect(fn () => HrFailingAudit::during(fn () => World::cancel($id, $w['branch'], $w['requester'])))->toThrow(\RuntimeException::class);

    expect(AttendanceSeed::row('attendance_corrections', $id)['status'])->toBe('pending')
        ->and(HrSeed::audit())->toBe([]);

    World::cancel($id, $w['branch'], $w['requester']);

    expect(AttendanceSeed::row('attendance_corrections', $id)['status'])->toBe('cancelled')
        ->and(HrSeed::audit())->toHaveCount(1);
});
