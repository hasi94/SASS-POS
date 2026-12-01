<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features\UpdateShift;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Features\UpdateShift\UpdateShift;
use Flexipos\Hr\Attendance\Features\UpdateShift\UpdateShiftHandler;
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
| T-041 plan step 11 - UpdateShift (AC-17, AC-73)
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

/**
 * @param  array<array-key, mixed>  $fields
 */
function attUpdateShift(string $id, array $fields, ?string $actor = null): void
{
    app(UpdateShiftHandler::class)->handle(
        new UpdateShift($id, $fields, $actor ?? AttendanceSeed::actor('updater'.uniqid(), [AttendancePermissions::SHIFTS_MANAGE])),
    );
}

it('changes the named fields, re-derives crosses_midnight, moves updated_at and writes one audit row with before and after (AC-17)', function () {
    $id = AttendanceSeed::shift('UPD1');
    $actor = AttendanceSeed::actor('updater', [AttendancePermissions::SHIFTS_MANAGE]);

    attUpdateShift($id, ['name' => '  Night  ', 'start_time' => '22:00', 'end_time' => '06:00', 'break_minutes' => 30, 'half_day_hours' => '3.5'], $actor);

    expect(AttendanceSeed::row('shifts', $id))->toMatchArray([
        'name' => 'Night',
        'start_time' => '22:00:00',
        'end_time' => '06:00:00',
        'crosses_midnight' => 1,
        'break_minutes' => 30,
        'updated_at' => '2026-11-10 12:00:00.000',
        'code' => 'UPD1',
    ]);

    $audit = HrSeed::onlyAuditRow();

    expect($audit['action'])->toBe('shift_updated')
        ->and($audit['subject_type'])->toBe('shift')
        ->and($audit['subject_id'])->toBe($id)
        ->and($audit['actor_id'])->toBe($actor)
        ->and($audit['before']['name'])->toBe('Shift UPD1')
        ->and($audit['after']['name'])->toBe('Night')
        ->and($audit['before']['crosses_midnight'])->toBeFalse()
        ->and($audit['after']['crosses_midnight'])->toBeTrue()
        ->and($audit['changed_fields'])->toContain('name', 'start_time', 'end_time', 'crosses_midnight', 'break_minutes', 'half_day_hours');
});

it('writes no audit row and leaves updated_at alone when nothing changes (AC-17)', function () {
    $id = AttendanceSeed::shift('NOOP1', ['updated_at' => '2026-01-01 00:00:00.000']);

    // Every field set to what it already holds, in forms the stand-in stores differently.
    attUpdateShift($id, ['name' => 'Shift NOOP1', 'start_time' => '09:00', 'break_minutes' => 60, 'half_day_hours' => 4, 'full_day_hours' => '8.00', 'overtime_after_minutes' => 480, 'branch_id' => null]);

    expect(AttendanceSeed::row('shifts', $id)['updated_at'])->toBe('2026-01-01 00:00:00.000')
        ->and(HrSeed::audit())->toBe([]);

    // The control: one changed field is written and audited.
    attUpdateShift($id, ['grace_minutes' => 11]);

    expect(AttendanceSeed::row('shifts', $id)['updated_at'])->toBe('2026-11-10 12:00:00.000')
        ->and(HrSeed::audit())->toHaveCount(1);
});

it('refuses a field that has its own operation or is derived, naming it, and writes nothing (AC-17)', function (string $field) {
    $id = AttendanceSeed::shift('NU1');

    $refused = HrRefusals::expect(HrRefusal::NotUpdatableHere, fn () => attUpdateShift($id, ['name' => 'Y', $field => 'x']));

    expect($refused->context['fields'])->toBe([$field])
        ->and(AttendanceSeed::row('shifts', $id)['name'])->toBe('Shift NU1')
        ->and(HrSeed::audit())->toBe([]);
})->with(['code', 'is_active', 'id', 'deleted_at', 'crosses_midnight']);

it('refuses an unknown field as validation, naming it (AC-17)', function () {
    $id = AttendanceSeed::shift('UNK1');

    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => attUpdateShift($id, ['colour' => 'red']));

    expect($refused->context['fields'])->toBe(['colour']);
});

it('judges the merged result, so a change fine alone that breaks an untouched field is refused (AC-17)', function (array $change, string $field) {
    // 09:00 to 17:00 with a 60-minute break, half 4, full 8.
    $id = AttendanceSeed::shift('MRG1');

    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => attUpdateShift($id, $change));

    expect($refused->field)->toBe($field)
        ->and(AttendanceSeed::row('shifts', $id)['end_time'])->toBe('17:00:00')
        ->and(HrSeed::audit())->toBe([]);
})->with([
    'an end that leaves the break as long as the shift' => [['end_time' => '10:00'], 'break_minutes'],
    'a start equal to the end' => [['start_time' => '17:00'], 'end_time'],
    'half raised to the full threshold' => [['half_day_hours' => 8], 'half_day_hours'],
    'full lowered to the half threshold' => [['full_day_hours' => 4], 'half_day_hours'],
    'a break over 480' => [['break_minutes' => 481], 'break_minutes'],
]);

it('accepts a merged result that is valid only because two fields change together (AC-17)', function () {
    $id = AttendanceSeed::shift('MRG2');

    attUpdateShift($id, ['end_time' => '10:00', 'break_minutes' => 30]);

    expect(AttendanceSeed::row('shifts', $id))->toMatchArray(['end_time' => '10:00:00', 'break_minutes' => 30]);
});

it('checks a changed branch, and leaves an unchanged inactive one alone (AC-17)', function () {
    $inactive = AttendanceSeed::branch('Asia/Colombo', false);
    $id = AttendanceSeed::shift('BR1', ['branch_id' => $inactive]);

    // The held branch is inactive, but the request does not touch it.
    attUpdateShift($id, ['name' => 'Renamed']);

    expect(AttendanceSeed::row('shifts', $id)['name'])->toBe('Renamed');

    HrRefusals::expect(HrRefusal::ReferenceNotFound, fn () => attUpdateShift($id, ['branch_id' => strtoupper((string) Str::ulid())]));
    HrRefusals::expect(HrRefusal::ReferenceInactive, fn () => attUpdateShift(AttendanceSeed::shift('BR2'), ['branch_id' => $inactive]));

    $active = AttendanceSeed::branch();
    attUpdateShift($id, ['branch_id' => $active]);
    attUpdateShift($id, ['branch_id' => null]);

    expect(AttendanceSeed::row('shifts', $id)['branch_id'])->toBeNull();
});

it('refuses an unknown or soft-deleted shift as not_found (AC-17)', function () {
    $gone = AttendanceSeed::shift('GONE1', ['deleted_at' => AttendanceSeed::NOW]);

    HrRefusals::expect(HrRefusal::NotFound, fn () => attUpdateShift(strtoupper((string) Str::ulid()), ['name' => 'Y']));
    HrRefusals::expect(HrRefusal::NotFound, fn () => attUpdateShift($gone, ['name' => 'Y']));
    HrRefusals::expect(HrRefusal::Validation, fn () => attUpdateShift('nope', ['name' => 'Y']));
});

it('rewrites no day, no assignment and no punch (AC-13, AC-17)', function () {
    $employee = AttendanceSeed::employee('e1');
    $id = AttendanceSeed::shift('NOREWRITE');
    AttendanceSeed::assignment($employee, $id);
    AttendanceSeed::day($employee, '2026-11-09', ['shift_id' => $id, 'worked_minutes' => 480, 'status' => 'present']);

    $days = AttendanceSeed::snapshot('attendance_days');
    $assignments = AttendanceSeed::snapshot('shift_assignments');

    attUpdateShift($id, ['full_day_hours' => 9, 'grace_minutes' => 20]);

    expect(AttendanceSeed::snapshot('attendance_days'))->toBe($days)
        ->and(AttendanceSeed::snapshot('shift_assignments'))->toBe($assignments);
});

it('persists neither the change nor its audit row when a failure arrives after both were written (AC-73)', function () {
    $id = AttendanceSeed::shift('ATOM1');
    $actor = AttendanceSeed::actor('updater', [AttendancePermissions::SHIFTS_MANAGE]);

    expect(fn () => HrFailingAudit::during(fn () => attUpdateShift($id, ['name' => 'Changed'], $actor)))->toThrow(\RuntimeException::class);

    expect(AttendanceSeed::row('shifts', $id)['name'])->toBe('Shift ATOM1')
        ->and(HrSeed::audit())->toBe([]);

    attUpdateShift($id, ['name' => 'Changed'], $actor);

    expect(AttendanceSeed::row('shifts', $id)['name'])->toBe('Changed')
        ->and(HrSeed::audit())->toHaveCount(1);
});
