<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features\DeleteShift;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Features\CreateShift\CreateShift;
use Flexipos\Hr\Attendance\Features\CreateShift\CreateShiftHandler;
use Flexipos\Hr\Attendance\Features\DeleteShift\DeleteShift;
use Flexipos\Hr\Attendance\Features\DeleteShift\DeleteShiftHandler;
use Flexipos\Hr\Attendance\Features\GetShift\GetShift;
use Flexipos\Hr\Attendance\Features\GetShift\GetShiftHandler;
use Flexipos\Hr\Attendance\Features\ListShifts\ListShifts;
use Flexipos\Hr\Attendance\Features\ListShifts\ListShiftsHandler;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Support\HrFailingAudit;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 11 - DeleteShift (AC-19, AC-73)
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');
    AttendanceSeed::fixClock('2026-11-10 12:00:00.000');
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

function attDeleteShift(string $id, ?string $actor = null): void
{
    app(DeleteShiftHandler::class)->handle(new DeleteShift($id, $actor ?? AttendanceSeed::actor('del'.uniqid(), [AttendancePermissions::SHIFTS_MANAGE])));
}

it('soft-deletes an unreferenced shift: it reads as not_found, vanishes from lists, keeps its code and writes one audit row (AC-19)', function () {
    $id = AttendanceSeed::shift('DEL1');
    $actor = AttendanceSeed::actor('deleter', [AttendancePermissions::SHIFTS_MANAGE]);
    $reader = AttendanceSeed::actor('reader', [AttendancePermissions::SHIFTS_VIEW]);

    attDeleteShift($id, $actor);

    expect(AttendanceSeed::row('shifts', $id)['deleted_at'])->toBe('2026-11-10 12:00:00.000');

    $audit = HrSeed::onlyAuditRow();

    expect($audit['action'])->toBe('shift_deleted')
        ->and($audit['subject_id'])->toBe($id)
        ->and($audit['before']['deleted_at'])->toBeNull()
        ->and($audit['after']['deleted_at'])->toBe('2026-11-10 12:00:00.000');

    HrRefusals::expect(HrRefusal::NotFound, fn () => app(GetShiftHandler::class)->handle(new GetShift($id, $reader)));

    expect(app(ListShiftsHandler::class)->handle(new ListShifts([], null, null, $reader))->items)->toBe([]);

    // The code stays reserved.
    HrRefusals::expect(HrRefusal::CodeInUse, fn () => app(CreateShiftHandler::class)->handle(new CreateShift(AttendanceSeed::shiftBody(['code' => 'del1']), $actor)));

    // And a second delete finds nothing.
    HrRefusals::expect(HrRefusal::NotFound, fn () => attDeleteShift($id, $actor));
});

it('refuses while a live assignment references the shift, naming the kind and count, and succeeds once it is gone (AC-19)', function () {
    $employee = AttendanceSeed::employee('e1');
    $id = AttendanceSeed::shift('DEL2');
    $assignment = AttendanceSeed::assignment($employee, $id);

    $refused = HrRefusals::expect(HrRefusal::InUse, fn () => attDeleteShift($id));

    expect($refused->context['referrers'])->toBe(['shift_assignments' => 1])
        ->and(AttendanceSeed::row('shifts', $id)['deleted_at'])->toBeNull()
        ->and(HrSeed::audit())->toBe([]);

    AttendanceSeed::connection()->table('shift_assignments')->where('id', $assignment)->delete();

    attDeleteShift($id);

    expect(AttendanceSeed::row('shifts', $id)['deleted_at'])->not->toBeNull();
});

it('refuses while an ended assignment references the shift (AC-19)', function () {
    $employee = AttendanceSeed::employee('e1');
    $id = AttendanceSeed::shift('DEL3');
    AttendanceSeed::assignment($employee, $id, ['effective_from' => '2025-01-01', 'effective_to' => '2025-06-30']);

    $refused = HrRefusals::expect(HrRefusal::InUse, fn () => attDeleteShift($id));

    expect($refused->context['referrers'])->toBe(['shift_assignments' => 1]);
});

it('refuses while an attendance day references the shift, and succeeds once the day is gone (AC-19)', function () {
    $employee = AttendanceSeed::employee('e1');
    $id = AttendanceSeed::shift('DEL4');
    $day = AttendanceSeed::day($employee, '2026-11-09', ['shift_id' => $id]);

    $refused = HrRefusals::expect(HrRefusal::InUse, fn () => attDeleteShift($id));

    expect($refused->context['referrers'])->toBe(['attendance_days' => 1]);

    AttendanceSeed::connection()->table('attendance_days')->where('id', $day)->delete();

    attDeleteShift($id);

    expect(AttendanceSeed::row('shifts', $id)['deleted_at'])->not->toBeNull();
});

it('names both kinds when an assignment and a day both reference it, and still refuses a deactivated shift (AC-19)', function () {
    $employee = AttendanceSeed::employee('e1');
    $id = AttendanceSeed::shift('DEL5', ['is_active' => false]);
    AttendanceSeed::assignment($employee, $id);
    AttendanceSeed::day($employee, '2026-11-09', ['shift_id' => $id]);

    $refused = HrRefusals::expect(HrRefusal::InUse, fn () => attDeleteShift($id));

    expect($refused->context['referrers'])->toBe(['shift_assignments' => 1, 'attendance_days' => 1]);
});

it('refuses an unknown or soft-deleted shift as not_found, and a malformed id as validation', function () {
    $gone = AttendanceSeed::shift('GONE1', ['deleted_at' => AttendanceSeed::NOW]);

    HrRefusals::expect(HrRefusal::NotFound, fn () => attDeleteShift(strtoupper((string) Str::ulid())));
    HrRefusals::expect(HrRefusal::NotFound, fn () => attDeleteShift($gone));
    HrRefusals::expect(HrRefusal::Validation, fn () => attDeleteShift('nope'));
});

it('persists neither the delete nor its audit row when a failure arrives after both were written (AC-73)', function () {
    $id = AttendanceSeed::shift('ATOM1');
    $actor = AttendanceSeed::actor('actor', [AttendancePermissions::SHIFTS_MANAGE]);

    expect(fn () => HrFailingAudit::during(fn () => attDeleteShift($id, $actor)))->toThrow(\RuntimeException::class);

    expect(AttendanceSeed::row('shifts', $id)['deleted_at'])->toBeNull()
        ->and(HrSeed::audit())->toBe([]);

    attDeleteShift($id, $actor);

    expect(AttendanceSeed::row('shifts', $id)['deleted_at'])->not->toBeNull()
        ->and(HrSeed::audit())->toHaveCount(1);
});
