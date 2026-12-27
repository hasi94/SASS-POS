<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features\RejectCorrection;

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
| T-041 plan step 16 - RejectCorrection (AC-51, AC-73, D-44)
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

it('rejects with a note, changes nothing else, and writes one audit row without the note (AC-51, AC-73)', function () {
    $w = World::make();
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-03-02T03:30:00Z', World::DATE);
    $id = World::pending($w, [['op' => 'add', 'type' => 'clock_out', 'at' => '2026-03-02T11:30:00Z']]);
    $punches = AttendanceSeed::snapshot('attendance_records');

    World::reject($id, $w['branch'], '  The shift roster says otherwise.  ', $w['approver']);

    expect(AttendanceSeed::row('attendance_corrections', $id))->toMatchArray([
        'status' => 'rejected', 'decided_by' => $w['approver'], 'decided_at' => World::NOW, 'decision_note' => 'The shift roster says otherwise.', 'updated_at' => World::NOW,
    ])
        ->and(AttendanceSeed::snapshot('attendance_records'))->toBe($punches)
        ->and(AttendanceSeed::count('attendance_record_voids'))->toBe(0)
        ->and(AttendanceSeed::count('attendance_days'))->toBe(0);

    $audit = HrSeed::onlyAuditRow();

    expect($audit['action'])->toBe('attendance_correction_rejected')
        ->and($audit['subject_id'])->toBe($id)
        ->and($audit['before']['status'])->toBe('pending')
        ->and($audit['after'])->toMatchArray(['status' => 'rejected', 'decided_by' => $w['approver']])
        ->and(json_encode($audit))->not->toContain('roster');
});

it('refuses a note outside 3 to 500 characters after trimming, and accepts both ends (AC-51)', function (mixed $note, bool $accepted) {
    $w = World::make();
    $id = World::pending($w, [['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02T03:30:00Z']]);

    if ($accepted) {
        World::reject($id, $w['branch'], $note, $w['approver']);

        expect(AttendanceSeed::row('attendance_corrections', $id)['status'])->toBe('rejected');

        return;
    }

    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => World::reject($id, $w['branch'], $note, $w['approver']));

    expect($refused->field)->toBe('decision_note')
        ->and(AttendanceSeed::row('attendance_corrections', $id)['status'])->toBe('pending');
})->with([
    'two characters' => ['no', false],
    'two characters padded' => ['  no  ', false],
    'three characters' => ['nah', true],
    '500 characters' => [str_repeat('x', 500), true],
    '501 characters' => [str_repeat('x', 501), false],
    'null' => [null, false],
    'an array' => [['no thanks'], false],
]);

it('refuses the requester and the employee concerned, and a correction that is not pending (AC-51, AC-49)', function () {
    $w = World::make();
    AttendanceSeed::grant($w['requester'], [AttendancePermissions::ATTENDANCE_APPROVE_CORRECTIONS], $w['branch']);
    $id = World::pending($w, [['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02T03:30:00Z']]);
    $before = World::counts();

    HrRefusals::expect(HrRefusal::SelfApproval, fn () => World::reject($id, $w['branch'], 'Not this one.', $w['requester']), 'requester');
    HrRefusals::expect(HrRefusal::SelfApproval, fn () => World::reject($id, $w['branch'], 'Not this one.', $w['employee']), 'subject');

    expect(World::counts())->toBe($before);

    World::reject($id, $w['branch'], 'Not this one.', $w['approver']);

    $after = World::counts();

    HrRefusals::expect(HrRefusal::NotPending, fn () => World::reject($id, $w['branch'], 'Again please.', $w['approver']));

    expect(World::counts())->toBe($after);
});

it('lets a rejected correction be asked for again as a new one (AC-51)', function () {
    $w = World::make();
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-03-02T03:30:00Z', World::DATE);
    $first = World::request(World::fields($w), $w['requester']);

    World::reject($first->id, $w['branch'], 'Wrong time.', $w['approver']);
    $second = World::request(World::fields($w), $w['requester']);

    expect($second->id)->not->toBe($first->id)
        ->and(AttendanceSeed::row('attendance_corrections', $second->id)['status'])->toBe('pending');
});

it('is not permitted for a holder at another branch, a branch that is not the correction\'s, and no branch (AC-51, D-44)', function () {
    $w = World::make();
    $id = World::pending($w, [['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02T03:30:00Z']]);
    $wide = AttendanceSeed::actor('wide-approver', [AttendancePermissions::ATTENDANCE_APPROVE_CORRECTIONS]);
    $before = World::counts();

    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::reject($id, $w['branch'], 'No, sorry.', $w['rival']));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::reject($id, $w['other'], 'No, sorry.', $w['rival']));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::reject($id, $w['other'], 'No, sorry.', $wide));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::reject($id, null, 'No, sorry.', $wide));

    expect(World::counts())->toBe($before);
});

it('asks the permission first, so a missing id is learned only by a holder, and reads a malformed id as validation (AC-11)', function () {
    $w = World::make();
    $ghost = '01HZZZZZZZZZZZZZZZZZZZZZZZ';

    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::reject($ghost, $w['branch'], 'Gone entirely.', $w['requester']));
    HrRefusals::expect(HrRefusal::NotFound, fn () => World::reject($ghost, $w['branch'], 'Gone entirely.', $w['approver']));
    HrRefusals::expect(HrRefusal::Validation, fn () => World::reject('nope', $w['branch'], 'Gone entirely.', $w['approver']));
});

it('locks the subject and the actor exclusively in ascending order, then the correction (Ruling 4)', function () {
    $w = World::make();
    $id = World::pending($w, [['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02T03:30:00Z']]);

    $inside = AttendanceLockProbe::inTransaction(AttendanceLockProbe::during(fn () => World::reject($id, $w['branch'], 'Not this one.', $w['approver'])));

    $ids = [$w['employee'], $w['approver']];
    sort($ids, SORT_STRING);

    expect($inside[0])->toContain('"employees"')->and($inside[0])->toContain(LockMarkingGrammar::FOR_UPDATE)->and($inside[0])->toContain($ids[0])
        ->and($inside[1])->toContain('"employees"')->and($inside[1])->toContain(LockMarkingGrammar::FOR_UPDATE)->and($inside[1])->toContain($ids[1])
        ->and(AttendanceLockProbe::firstOn($inside, 'attendance_corrections'))->toBe(2)
        ->and($inside[2])->toContain(LockMarkingGrammar::FOR_UPDATE);
});

it('persists neither the status nor its audit row when a failure arrives after both were written (AC-73)', function () {
    $w = World::make();
    $id = World::pending($w, [['op' => 'add', 'type' => 'clock_in', 'at' => '2026-03-02T03:30:00Z']]);

    expect(fn () => HrFailingAudit::during(fn () => World::reject($id, $w['branch'], 'Not this one.', $w['approver'])))->toThrow(\RuntimeException::class);

    expect(AttendanceSeed::row('attendance_corrections', $id)['status'])->toBe('pending')
        ->and(HrSeed::audit())->toBe([]);

    World::reject($id, $w['branch'], 'Not this one.', $w['approver']);

    expect(AttendanceSeed::row('attendance_corrections', $id)['status'])->toBe('rejected')
        ->and(HrSeed::audit())->toHaveCount(1);
});
