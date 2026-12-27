<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features\RejectOvertime;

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
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 18 - RejectOvertime (AC-64, AC-73, D-44)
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
 * @return array{day: string, record: string}
 */
function attRejectable(array $w, bool $locked = false): array
{
    $day = AttendanceSeed::day($w['employee'], '2026-03-02', ['status' => 'present', 'worked_minutes' => 570, 'overtime_minutes' => 90, 'is_locked' => $locked, 'locked_ref' => $locked ? 'PAY-1' : null, 'locked_at' => $locked ? AttendanceSeed::NOW : null]);

    return ['day' => $day, 'record' => AttendanceSeed::overtime($w['employee'], '2026-03-02', $day, $w['branch'])];
}

it('rejects a pending record with a note, leaves minutes and multiplier alone, and keeps the note out of the audit row (AC-64, AC-73)', function () {
    $w = World::make();
    $ot = attRejectable($w);

    World::rejectOvertime($ot['record'], $w['branch'], '  Not authorised in advance.  ', $w['manager']);

    expect(AttendanceSeed::row('overtime_records', $ot['record']))->toMatchArray([
        'status' => 'rejected', 'rejected_by' => $w['manager'], 'rejected_at' => World::NOW, 'decision_note' => 'Not authorised in advance.', 'updated_at' => World::NOW,
        'approved_by' => null, 'approved_at' => null, 'minutes' => 90,
    ]);

    $audit = HrSeed::onlyAuditRow();

    expect($audit['action'])->toBe('overtime_rejected')
        ->and($audit['subject_id'])->toBe($ot['record'])
        ->and($audit['actor_id'])->toBe($w['manager'])
        ->and($audit['after'])->toMatchArray(['status' => 'rejected', 'rejected_by' => $w['manager'], 'minutes' => 90])
        ->and(json_encode($audit))->not->toContain('authorised');
});

it('refuses a note outside 3 to 500 characters after trimming, and accepts both ends (AC-64)', function (mixed $note, bool $accepted) {
    $w = World::make();
    $ot = attRejectable($w);

    if ($accepted) {
        World::rejectOvertime($ot['record'], $w['branch'], $note, $w['manager']);

        expect(AttendanceSeed::row('overtime_records', $ot['record'])['status'])->toBe('rejected');

        return;
    }

    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => World::rejectOvertime($ot['record'], $w['branch'], $note, $w['manager']));

    expect($refused->field)->toBe('decision_note')
        ->and(AttendanceSeed::row('overtime_records', $ot['record'])['status'])->toBe('pending');
})->with([
    'two characters' => ['no', false],
    'three characters' => ['nah', true],
    '500 characters' => [str_repeat('x', 500), true],
    '501 characters' => [str_repeat('x', 501), false],
    'null' => [null, false],
]);

it('refuses the employee concerned, a record that is not pending, and a locked day (AC-64)', function () {
    $w = World::make();
    AttendanceSeed::grant($w['employee'], [AttendancePermissions::ATTENDANCE_APPROVE_OVERTIME], $w['branch']);
    $ot = attRejectable($w);
    $before = AttendanceSeed::snapshot('overtime_records');

    HrRefusals::expect(HrRefusal::SelfApproval, fn () => World::rejectOvertime($ot['record'], $w['branch'], 'Not mine.', $w['employee']));

    expect(AttendanceSeed::snapshot('overtime_records'))->toBe($before);

    World::rejectOvertime($ot['record'], $w['branch'], 'Not needed.', $w['manager']);

    HrRefusals::expect(HrRefusal::NotPending, fn () => World::rejectOvertime($ot['record'], $w['branch'], 'Again please.', $w['manager']));
});

it('refuses a locked day and writes nothing (AC-64)', function () {
    $w = World::make();
    $ot = attRejectable($w, true);
    $before = AttendanceSeed::snapshot('overtime_records');

    HrRefusals::expect(HrRefusal::DayLocked, fn () => World::rejectOvertime($ot['record'], $w['branch'], 'Not needed.', $w['manager']));

    expect(AttendanceSeed::snapshot('overtime_records'))->toBe($before)
        ->and(HrSeed::audit())->toBe([]);
});

it('is not permitted for a holder at another branch, a branch that is not the record\'s, and no branch (AC-64, D-44)', function () {
    $w = World::make();
    $ot = attRejectable($w);
    $wide = AttendanceSeed::actor('wide-overtime', [AttendancePermissions::ATTENDANCE_APPROVE_OVERTIME]);
    $before = AttendanceSeed::snapshot('overtime_records');

    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::rejectOvertime($ot['record'], $w['branch'], 'Not needed.', $w['rival']));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::rejectOvertime($ot['record'], $w['other'], 'Not needed.', $w['rival']));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::rejectOvertime($ot['record'], $w['other'], 'Not needed.', $wide));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::rejectOvertime($ot['record'], null, 'Not needed.', $wide));

    expect(AttendanceSeed::snapshot('overtime_records'))->toBe($before);
});

it('asks the permission first and reads a malformed id as validation (AC-11)', function () {
    $w = World::make();
    $ghost = '01HZZZZZZZZZZZZZZZZZZZZZZZ';

    HrRefusals::expect(HrRefusal::NotPermitted, fn () => World::rejectOvertime($ghost, $w['branch'], 'Not needed.', $w['viewer']));
    HrRefusals::expect(HrRefusal::NotFound, fn () => World::rejectOvertime($ghost, $w['branch'], 'Not needed.', $w['manager']));
    HrRefusals::expect(HrRefusal::Validation, fn () => World::rejectOvertime('nope', $w['branch'], 'Not needed.', $w['manager']));
});

it('locks the employees ascending, then the record for update, then the day under a shared lock (Ruling 4)', function () {
    $w = World::make();
    $ot = attRejectable($w);

    $inside = AttendanceLockProbe::inTransaction(AttendanceLockProbe::during(fn () => World::rejectOvertime($ot['record'], $w['branch'], 'Not needed.', $w['manager'])));

    expect($inside[0])->toContain('"employees"')->and($inside[0])->toContain(LockMarkingGrammar::FOR_UPDATE)
        ->and($inside[1])->toContain('"employees"')->and($inside[1])->toContain(LockMarkingGrammar::FOR_UPDATE)
        ->and(AttendanceLockProbe::firstOn($inside, 'overtime_records'))->toBe(2)
        ->and($inside[2])->toContain(LockMarkingGrammar::FOR_UPDATE)
        ->and(AttendanceLockProbe::firstOn($inside, 'attendance_days'))->toBe(3)
        ->and($inside[3])->toContain(LockMarkingGrammar::SHARED);
});

it('persists neither the status nor its audit row when a failure arrives after both were written (AC-73)', function () {
    $w = World::make();
    $ot = attRejectable($w);

    expect(fn () => HrFailingAudit::during(fn () => World::rejectOvertime($ot['record'], $w['branch'], 'Not needed.', $w['manager'])))->toThrow(\RuntimeException::class);

    expect(AttendanceSeed::row('overtime_records', $ot['record'])['status'])->toBe('pending')
        ->and(HrSeed::audit())->toBe([]);

    World::rejectOvertime($ot['record'], $w['branch'], 'Not needed.', $w['manager']);

    expect(AttendanceSeed::row('overtime_records', $ot['record'])['status'])->toBe('rejected')
        ->and(HrSeed::audit())->toHaveCount(1);
});
