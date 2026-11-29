<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features\ApproveOvertime;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceCorrectionWorld;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceDayWorld as World;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Support\HrSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 18 - the overtime record's life across days and corrections
| (AC-63 snapshot, AC-65 reactions, D-21, D-48)
|--------------------------------------------------------------------------
|
| Employees work Monday 2026-03-02 with no shift, so the default threshold of
| 480 minutes applies: nine hours is 60 minutes of overtime, ten is 120. The
| clock stands at 2026-03-10 03:00Z.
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
 * Work 09:00 to 18:00 on the Monday, rebuild it, and hand back the pending overtime record (60 minutes).
 *
 * @param  array<string, string>  $w
 * @return array{employee: string, record: string, out: string}
 */
function attNineHourDay(array $w, string $code): array
{
    $employee = AttendanceSeed::employee($code);
    $punches = World::session($employee, $w['branch'], '2026-03-02', '09:00', '18:00');

    World::rebuild('2026-03-02', '2026-03-02', $w['rebuilder'], ['employee_id' => $employee]);

    return ['employee' => $employee, 'record' => (string) World::overtime($employee, '2026-03-02')['id'], 'out' => $punches['out']];
}

/**
 * Ask for a correction of the Monday as the employee and approve it as the manager.
 *
 * @param  array<string, string>  $w
 * @param  array<array-key, mixed>  $changes
 */
function attCorrect(array $w, string $employee, array $changes): void
{
    AttendanceSeed::grant($employee, [AttendancePermissions::ATTENDANCE_REQUEST_CORRECTIONS], $w['branch']);

    $made = AttendanceCorrectionWorld::request([
        'employee_id' => $employee, 'branch_id' => $w['branch'], 'business_date' => '2026-03-02', 'reason' => 'Left earlier than punched.', 'changes' => $changes,
    ], $employee);

    AttendanceCorrectionWorld::approve($made->id, $w['branch'], $w['manager']);
}

it('creates a pending record at the setting\'s multiplier, keeps it when the setting changes, and gives a later record the new value (AC-63)', function () {
    $w = World::make();
    $first = AttendanceSeed::employee('first');
    $second = AttendanceSeed::employee('second');

    World::session($first, $w['branch'], '2026-03-02', '09:00', '19:00');
    World::session($second, $w['branch'], '2026-03-03', '09:00', '19:00');

    World::rebuild('2026-03-02', '2026-03-02', $w['rebuilder'], ['employee_id' => $first]);

    expect(World::overtime($first, '2026-03-02'))->toMatchArray([
        'status' => 'pending', 'minutes' => 120, 'branch_id' => $w['branch'], 'type' => 'normal', 'rate_multiplier' => '1.5000', 'approved_by' => null,
        'attendance_day_id' => World::days($first)['2026-03-02']['id'],
    ]);

    // The setting moves from 1.5 to 2; the existing record is untouched by a rebuild.
    AttendanceSeed::setting('company', null, 'hr.overtime.rate_multiplier_normal', 2);
    AttendanceSeed::fixClock('2026-03-10 03:05:00.000');

    $record = World::overtime($first, '2026-03-02');

    World::rebuild('2026-03-02', '2026-03-03', $w['rebuilder']);

    expect(World::overtime($first, '2026-03-02'))->toBe($record)
        ->and((float) World::overtime($first, '2026-03-02')['rate_multiplier'])->toBe(1.5)
        ->and((float) World::overtime($second, '2026-03-03')['rate_multiplier'])->toBe(2.0);
});

it('creates no record for a day with no overtime (AC-63)', function () {
    $w = World::make();
    $employee = AttendanceSeed::employee('tidy');

    World::session($employee, $w['branch'], '2026-03-02', '09:00', '17:00');
    World::rebuild('2026-03-02', '2026-03-02', $w['rebuilder'], ['employee_id' => $employee]);

    expect(World::overtime($employee, '2026-03-02'))->toBeNull();
});

it('reopens an approved record when a correction removes 30 of its 60 minutes, as pending at 30 with a fresh snapshot and one audit row (AC-65)', function () {
    $w = World::make();
    $day = attNineHourDay($w, 'reopened');

    World::approveOvertime($day['record'], $w['branch'], $w['manager']);
    AttendanceSeed::setting('company', null, 'hr.overtime.rate_multiplier_normal', 2);

    // The true clock-out was at 17:30: 510 minutes worked, 30 over.
    attCorrect($w, $day['employee'], [['op' => 'void', 'record_id' => $day['out']], ['op' => 'add', 'type' => 'clock_out', 'at' => World::utc('2026-03-02', '17:30')]]);

    expect(World::overtime($day['employee'], '2026-03-02'))->toMatchArray([
        'id' => $day['record'], 'status' => 'pending', 'minutes' => 30, 'approved_by' => null, 'approved_at' => null, 'rejected_by' => null, 'decision_note' => null,
    ])
        ->and((float) World::overtime($day['employee'], '2026-03-02')['rate_multiplier'])->toBe(2.0);

    $reopened = array_values(array_filter(HrSeed::audit(), static fn (array $row): bool => $row['action'] === 'overtime_reopened'));

    expect($reopened)->toHaveCount(1)
        ->and($reopened[0]['actor_id'])->toBe($w['manager'])
        ->and($reopened[0]['subject_id'])->toBe($day['record'])
        ->and(json_decode((string) $reopened[0]['before'], true))->toMatchArray(['status' => 'approved', 'minutes' => 60])
        ->and(json_decode((string) $reopened[0]['after'], true))->toMatchArray(['status' => 'pending', 'minutes' => 30]);
});

it('leaves an approved record approved when a correction does not change the overtime (AC-65)', function () {
    $w = World::make();
    $day = attNineHourDay($w, 'untouched');

    World::approveOvertime($day['record'], $w['branch'], $w['manager']);

    $approved = World::overtime($day['employee'], '2026-03-02');
    $audits = count(HrSeed::audit());

    // A break that starts and ends at one instant takes no time off the day.
    attCorrect($w, $day['employee'], [
        ['op' => 'add', 'type' => 'break_start', 'at' => World::utc('2026-03-02', '12:00')],
        ['op' => 'add', 'type' => 'break_end', 'at' => World::utc('2026-03-02', '12:00')],
    ]);

    expect(World::overtime($day['employee'], '2026-03-02'))->toBe($approved)
        // The correction wrote its request and its approval, and the reaction wrote nothing.
        ->and(count(HrSeed::audit()))->toBe($audits + 2);
});

it('cancels an approved record, with one audit row, when a correction takes the day under the threshold (AC-65)', function () {
    $w = World::make();
    $day = attNineHourDay($w, 'cancelled');

    World::approveOvertime($day['record'], $w['branch'], $w['manager']);

    attCorrect($w, $day['employee'], [['op' => 'void', 'record_id' => $day['out']], ['op' => 'add', 'type' => 'clock_out', 'at' => World::utc('2026-03-02', '16:00')]]);

    expect(World::overtime($day['employee'], '2026-03-02'))->toMatchArray(['status' => 'cancelled', 'minutes' => 0, 'approved_by' => null, 'approved_at' => null]);

    $cancelled = array_values(array_filter(HrSeed::audit(), static fn (array $row): bool => $row['action'] === 'overtime_cancelled'));

    expect($cancelled)->toHaveCount(1)
        ->and($cancelled[0]['actor_id'])->toBe($w['manager']);
});

it('cancels a pending record with no audit row when the overtime goes away (AC-65)', function () {
    $w = World::make();
    $day = attNineHourDay($w, 'pending-gone');

    attCorrect($w, $day['employee'], [['op' => 'void', 'record_id' => $day['out']], ['op' => 'add', 'type' => 'clock_out', 'at' => World::utc('2026-03-02', '16:00')]]);

    expect(World::overtime($day['employee'], '2026-03-02'))->toMatchArray(['status' => 'cancelled', 'minutes' => 0])
        ->and(array_values(array_filter(HrSeed::audit(), static fn (array $row): bool => str_starts_with($row['action'], 'overtime_'))))->toBe([]);
});

it('never changes the record of a locked day, whatever the punches become (AC-65)', function () {
    $w = World::make();
    $day = attNineHourDay($w, 'locked');

    World::approveOvertime($day['record'], $w['branch'], $w['manager']);
    AttendanceSeed::connection()->table('attendance_days')->where('employee_id', $day['employee'])->update(['is_locked' => true, 'locked_ref' => 'PAY-1', 'locked_at' => AttendanceSeed::NOW]);

    $record = World::overtime($day['employee'], '2026-03-02');
    AttendanceSeed::connection()->table('attendance_records')->where('id', $day['out'])->delete();

    World::rebuild('2026-03-02', '2026-03-02', $w['rebuilder'], ['employee_id' => $day['employee']]);

    expect(World::overtime($day['employee'], '2026-03-02'))->toBe($record);
});
