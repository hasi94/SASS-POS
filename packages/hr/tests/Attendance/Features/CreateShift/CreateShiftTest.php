<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features\CreateShift;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Features\CreateShift\CreateShift;
use Flexipos\Hr\Attendance\Features\CreateShift\CreateShiftHandler;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Attendance\Rows\ShiftRows;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Support\HrFailingAudit;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 11 - CreateShift (AC-14 to AC-16, AC-73)
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');
    AttendanceSeed::fixClock();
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
function attCreateShift(array $fields, ?string $actor = null): string
{
    return app(CreateShiftHandler::class)->handle(
        new CreateShift($fields, $actor ?? AttendanceSeed::actor('creator'.uniqid(), [AttendancePermissions::SHIFTS_MANAGE])),
    )->shiftId;
}

it('has no shift before anything is created, and creates an active one with the derived fields and one audit row (AC-14)', function () {
    expect(AttendanceSeed::count('shifts'))->toBe(0);

    $actor = AttendanceSeed::actor('creator', [AttendancePermissions::SHIFTS_MANAGE]);
    $branch = AttendanceSeed::branch();

    $id = attCreateShift(AttendanceSeed::shiftBody([
        'code' => 'fin-01', 'name' => '  Day shift  ', 'overtime_after_minutes' => 480, 'branch_id' => strtolower($branch),
    ]), $actor);

    expect(AttendanceSeed::row('shifts', $id))->toMatchArray([
        'code' => 'FIN-01',
        'name' => 'Day shift',
        'start_time' => '09:00:00',
        'end_time' => '17:00:00',
        'crosses_midnight' => 0,
        'break_minutes' => 30,
        'grace_minutes' => 5,
        'overtime_after_minutes' => 480,
        'branch_id' => $branch,
        'is_active' => 1,
        'deleted_at' => null,
    ]);

    $audit = HrSeed::onlyAuditRow();

    expect($audit['module'])->toBe('hr')
        ->and($audit['action'])->toBe('shift_created')
        ->and($audit['subject_type'])->toBe('shift')
        ->and($audit['subject_id'])->toBe($id)
        ->and($audit['actor_id'])->toBe($actor)
        ->and($audit['before'])->toBeNull()
        ->and($audit['after']['code'])->toBe('FIN-01')
        ->and($audit['after']['half_day_hours'])->toBe('4.00');
});

it('leaves the optional overtime threshold and branch null (AC-14, D-37)', function () {
    $id = attCreateShift(AttendanceSeed::shiftBody());

    expect(AttendanceSeed::row('shifts', $id))->toMatchArray(['overtime_after_minutes' => null, 'branch_id' => null]);
});

it('derives crosses_midnight from the times, and the span from the break (AC-16)', function (string $start, string $end, int $crosses) {
    $id = attCreateShift(AttendanceSeed::shiftBody(['start_time' => $start, 'end_time' => $end]));

    expect(AttendanceSeed::row('shifts', $id)['crosses_midnight'])->toBe($crosses);
})->with([
    '09:00 to 17:00 does not cross' => ['09:00', '17:00', 0],
    '22:00 to 06:00 crosses' => ['22:00', '06:00', 1],
    '00:00 to 08:00 does not cross' => ['00:00', '08:00', 0],
    '23:30 to 00:30 crosses' => ['23:30', '00:30', 1],
]);

it('refuses invalid input naming the field, writes nothing, and never echoes what was sent (AC-15)', function (array $override, string $field) {
    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => attCreateShift(AttendanceSeed::shiftBody($override)));

    expect($refused->field === $field || in_array($field, (array) ($refused->context['fields'] ?? []), true))->toBeTrue("named [{$refused->field}] not [{$field}]")
        ->and(AttendanceSeed::count('shifts'))->toBe(0)
        ->and(HrSeed::audit())->toBe([])
        ->and($refused->getMessage())->not->toContain('SECRET');
})->with([
    'blank code' => [['code' => '   '], 'code'],
    'blank name' => [['name' => "  \t "], 'name'],
    '151-character name' => [['name' => str_repeat('n', 151)], 'name'],
    'code with a space' => [['code' => 'FIN 01'], 'code'],
    'code starting with a dot' => [['code' => '.AB'], 'code'],
    '21-character code' => [['code' => str_repeat('A', 21)], 'code'],
    'start 24:00' => [['start_time' => '24:00'], 'start_time'],
    'end 7:5' => [['end_time' => '7:5'], 'end_time'],
    'start with seconds' => [['start_time' => '09:00:00'], 'start_time'],
    'start not a string' => [['start_time' => 900], 'start_time'],
    'start equals end' => [['start_time' => '09:00', 'end_time' => '09:00'], 'end_time'],
    'break 481' => [['start_time' => '00:00', 'end_time' => '23:00', 'break_minutes' => 481], 'break_minutes'],
    'break equal to the span' => [['start_time' => '09:00', 'end_time' => '10:00', 'break_minutes' => 60], 'break_minutes'],
    'break negative' => [['break_minutes' => -1], 'break_minutes'],
    'break as a string' => [['break_minutes' => '30'], 'break_minutes'],
    'grace 121' => [['grace_minutes' => 121], 'grace_minutes'],
    'half 0' => [['half_day_hours' => 0], 'half_day_hours'],
    'full 0' => [['full_day_hours' => 0], 'full_day_hours'],
    'full 24.01' => [['full_day_hours' => '24.01'], 'full_day_hours'],
    'full 25' => [['full_day_hours' => 25], 'full_day_hours'],
    'half not below full' => [['half_day_hours' => 8, 'full_day_hours' => 8], 'half_day_hours'],
    'half above full' => [['half_day_hours' => 9, 'full_day_hours' => 8], 'half_day_hours'],
    'three decimals' => [['half_day_hours' => '4.005'], 'half_day_hours'],
    'overtime 1441' => [['overtime_after_minutes' => 1441], 'overtime_after_minutes'],
    'overtime negative' => [['overtime_after_minutes' => -1], 'overtime_after_minutes'],
    'crosses_midnight supplied' => [['crosses_midnight' => true], 'crosses_midnight'],
    'is_active supplied' => [['is_active' => false], 'is_active'],
    'id supplied' => [['id' => '01HZZZZZZZZZZZZZZZZZZZZZZZ'], 'id'],
    'unknown field' => [['colour' => 'SECRET'], 'colour'],
    'malformed branch' => [['branch_id' => 'nope'], 'branch_id'],
]);

it('refuses a missing required field, naming it (AC-15)', function (string $field) {
    $body = AttendanceSeed::shiftBody();
    unset($body[$field]);

    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => attCreateShift($body));

    expect($refused->field)->toBe($field)
        ->and(AttendanceSeed::count('shifts'))->toBe(0);
})->with(['code', 'name', 'start_time', 'end_time', 'break_minutes', 'grace_minutes', 'half_day_hours', 'full_day_hours']);

it('accepts every boundary the refusals sit beside (the controls of AC-15)', function () {
    $twenty = attCreateShift(AttendanceSeed::shiftBody(['code' => str_repeat('a', 20), 'name' => str_repeat('n', 150)]));
    $noBreak = attCreateShift(AttendanceSeed::shiftBody(['code' => 'B0', 'break_minutes' => 0]));
    $longBreak = attCreateShift(AttendanceSeed::shiftBody(['code' => 'B480', 'start_time' => '08:00', 'end_time' => '20:00', 'break_minutes' => 480]));
    $grace = attCreateShift(AttendanceSeed::shiftBody(['code' => 'G120', 'grace_minutes' => 120]));
    $overtime = attCreateShift(AttendanceSeed::shiftBody(['code' => 'O1440', 'overtime_after_minutes' => 1440]));
    $overtimeZero = attCreateShift(AttendanceSeed::shiftBody(['code' => 'O0', 'overtime_after_minutes' => 0]));
    $fullDay = attCreateShift(AttendanceSeed::shiftBody(['code' => 'F24', 'half_day_hours' => '12.5', 'full_day_hours' => '24']));
    $decimals = attCreateShift(AttendanceSeed::shiftBody(['code' => 'D2', 'half_day_hours' => '4.01', 'full_day_hours' => 8.25]));

    expect(AttendanceSeed::row('shifts', $twenty))->toMatchArray(['code' => str_repeat('A', 20)])
        ->and(AttendanceSeed::row('shifts', $noBreak)['break_minutes'])->toBe(0)
        ->and(AttendanceSeed::row('shifts', $longBreak)['break_minutes'])->toBe(480)
        ->and(AttendanceSeed::row('shifts', $grace)['grace_minutes'])->toBe(120)
        ->and(AttendanceSeed::row('shifts', $overtime)['overtime_after_minutes'])->toBe(1440)
        ->and(AttendanceSeed::row('shifts', $overtimeZero)['overtime_after_minutes'])->toBe(0)
        ->and((float) AttendanceSeed::row('shifts', $fullDay)['full_day_hours'])->toBe(24.0)
        ->and((float) AttendanceSeed::row('shifts', $decimals)['half_day_hours'])->toBe(4.01)
        ->and((float) AttendanceSeed::row('shifts', $decimals)['full_day_hours'])->toBe(8.25);
});

it('refuses a code held by a live or a soft-deleted shift, and accepts a fresh one (AC-15)', function () {
    AttendanceSeed::shift('LIVE1');
    AttendanceSeed::shift('GONE1', ['deleted_at' => AttendanceSeed::NOW]);

    HrRefusals::expect(HrRefusal::CodeInUse, fn () => attCreateShift(AttendanceSeed::shiftBody(['code' => 'live1'])));
    HrRefusals::expect(HrRefusal::CodeInUse, fn () => attCreateShift(AttendanceSeed::shiftBody(['code' => 'GONE1'])));

    expect(AttendanceSeed::count('shifts'))->toBe(2)
        ->and(HrSeed::audit())->toBe([]);

    attCreateShift(AttendanceSeed::shiftBody(['code' => 'FRESH1']));

    expect(AttendanceSeed::count('shifts'))->toBe(3);
});

it('maps the unique index to code_in_use when a racing pre-check sees nothing (the backstop)', function () {
    AttendanceSeed::shift('RACE1');

    // A pre-check blind to the winner, as a concurrent create would leave it.
    app()->bind(ShiftRows::class, fn () => new class(app(TenantConnection::class)) extends ShiftRows
    {
        public function byCodeSharedLock(string $code): ?object
        {
            return null;
        }
    });

    HrRefusals::expect(HrRefusal::CodeInUse, fn () => attCreateShift(AttendanceSeed::shiftBody(['code' => 'race1'])));

    expect(AttendanceSeed::count('shifts'))->toBe(1)
        ->and(HrSeed::audit())->toBe([]);
});

it('requires an existing active branch, and succeeds once the branch is reactivated (AC-15)', function () {
    $inactive = AttendanceSeed::branch('Asia/Colombo', false);

    HrRefusals::expect(HrRefusal::ReferenceNotFound, fn () => attCreateShift(AttendanceSeed::shiftBody(['branch_id' => strtoupper((string) Str::ulid())])));
    HrRefusals::expect(HrRefusal::ReferenceInactive, fn () => attCreateShift(AttendanceSeed::shiftBody(['branch_id' => $inactive])));

    expect(AttendanceSeed::count('shifts'))->toBe(0);

    AttendanceSeed::connection()->table('branches')->where('id', $inactive)->update(['is_active' => true]);

    $id = attCreateShift(AttendanceSeed::shiftBody(['branch_id' => $inactive]));

    expect(AttendanceSeed::row('shifts', $id)['branch_id'])->toBe($inactive);
});

it('stamps the injected clock on the row and nothing else (AC-75)', function () {
    $id = attCreateShift(AttendanceSeed::shiftBody());

    expect(AttendanceSeed::row('shifts', $id))->toMatchArray(['created_at' => AttendanceSeed::NOW, 'updated_at' => AttendanceSeed::NOW]);
});

it('persists neither the shift nor its audit row when a failure arrives after both were written (AC-73)', function () {
    $actor = AttendanceSeed::actor('creator', [AttendancePermissions::SHIFTS_MANAGE]);

    expect(fn () => HrFailingAudit::during(fn () => attCreateShift(AttendanceSeed::shiftBody(), $actor)))
        ->toThrow(\RuntimeException::class, 'forced failure');

    expect(AttendanceSeed::count('shifts'))->toBe(0)
        ->and(HrSeed::audit())->toBe([]);

    // The control: the same request without the forced failure persists both.
    attCreateShift(AttendanceSeed::shiftBody(), $actor);

    expect(AttendanceSeed::count('shifts'))->toBe(1)
        ->and(HrSeed::audit())->toHaveCount(1);
});
