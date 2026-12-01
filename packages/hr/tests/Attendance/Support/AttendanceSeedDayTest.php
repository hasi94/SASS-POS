<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Support;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Illuminate\Database\UniqueConstraintViolationException;
use PHPUnit\Framework\AssertionFailedError;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-045 fix round W-4 - the day fixtures say what they do
|--------------------------------------------------------------------------
|
| `AttendanceSeed::day` only inserts, so a second seed on one (employee, date)
| fails at the unique key and a fixture that names a date twice is found. A
| fixture that edits or locks a row a leave decision wrote uses `dayUpdate`,
| which asserts the row is there and changes only the columns it is given.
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

it('inserts a day and fails loudly on a second seed of the same employee and date', function () {
    $employee = AttendanceSeed::employee('asd-worker'.uniqid());

    AttendanceSeed::day($employee, '2026-12-08', ['status' => 'present']);

    expect(fn () => AttendanceSeed::day($employee, '2026-12-08', ['is_locked' => true]))->toThrow(UniqueConstraintViolationException::class)
        ->and(AttendanceSeed::count('attendance_days'))->toBe(1);
});

it('changes only the named columns of an existing day, and returns its id', function () {
    $employee = AttendanceSeed::employee('asd-worker'.uniqid());
    $id = AttendanceSeed::day($employee, '2026-12-08', ['status' => 'present', 'worked_minutes' => 480]);
    $before = AttendanceSeed::row('attendance_days', $id);

    expect(AttendanceSeed::dayUpdate($employee, '2026-12-08', ['is_locked' => true, 'locked_ref' => 'PAY-1']))->toBe($id);

    $after = AttendanceSeed::row('attendance_days', $id);

    expect(array_keys(array_diff_assoc((array) $after, (array) $before)))->toBe(['is_locked', 'locked_ref'])
        ->and(AttendanceSeed::count('attendance_days'))->toBe(1);
});

it('refuses a date with no day row, no columns, and a change of the row\'s key, and inserts nothing', function () {
    $employee = AttendanceSeed::employee('asd-worker'.uniqid());
    AttendanceSeed::day($employee, '2026-12-08');

    expect(fn () => AttendanceSeed::dayUpdate($employee, '2026-12-09', ['is_locked' => true]))->toThrow(AssertionFailedError::class)
        ->and(fn () => AttendanceSeed::dayUpdate($employee, '2026-12-08', []))->toThrow(AssertionFailedError::class)
        ->and(fn () => AttendanceSeed::dayUpdate($employee, '2026-12-08', ['business_date' => '2026-12-10']))->toThrow(AssertionFailedError::class)
        ->and(AttendanceSeed::count('attendance_days'))->toBe(1);
});
