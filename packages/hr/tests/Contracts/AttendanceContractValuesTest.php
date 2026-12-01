<?php

namespace Flexipos\Hr\Tests\Contracts;

use Flexipos\Contracts\Access\EmployeeStanding;
use Flexipos\Contracts\Hr\AttendanceDay;
use Flexipos\Contracts\Hr\AttendanceLockResult;
use Flexipos\Contracts\Hr\AttendanceReadiness;
use Flexipos\Contracts\Hr\AttendanceTotals;
use Flexipos\Contracts\Hr\PayrollAttendanceRefusal;
use Flexipos\Contracts\Hr\PayrollAttendanceRefused;
use Flexipos\Contracts\Organization\SettingDeclaration;
use InvalidArgumentException;

/*
|--------------------------------------------------------------------------
| The value classes of the published attendance contracts (T-041 plan step 2)
|--------------------------------------------------------------------------
|
| Pure. Each accepts a good value and refuses a malformed one, so a consumer
| holding one can rely on its shape without re-checking it.
*/

/**
 * @param  array<string, mixed>  $overrides  by constructor parameter name
 */
function attContractDay(array $overrides = []): AttendanceDay
{
    return new AttendanceDay(...array_merge([
        'employeeId' => '01JABCDEFGHJKMNPQRSTVWXYZ0', 'businessDate' => '2026-03-02', 'status' => 'present',
        'shiftId' => null, 'firstIn' => '2026-03-02T03:30:00.000Z', 'lastOut' => '2026-03-02T11:30:00.000Z',
        'workedMinutes' => 480, 'breakMinutes' => 0, 'lateMinutes' => 0, 'earlyLeaveMinutes' => 0,
        'overtimeMinutes' => 0, 'approvedOvertimeMinutes' => 0, 'overtimeRateMultiplier' => null,
        'needsReview' => false, 'isLocked' => false, 'final' => true,
    ], $overrides));
}

it('builds an attendance day and refuses each malformed field', function () {
    expect(attContractDay()->workedMinutes)->toBe(480)
        ->and(attContractDay(['overtimeRateMultiplier' => '1.5000'])->overtimeRateMultiplier)->toBe('1.5000')
        ->and(attContractDay(['shiftId' => '01JABCDEFGHJKMNPQRSTVWXYZ1'])->shiftId)->toBe('01JABCDEFGHJKMNPQRSTVWXYZ1');

    foreach ([
        ['employeeId' => ''],
        ['businessDate' => '2026-3-2'],
        ['businessDate' => '2026-03-02T00:00:00Z'],
        // A status the schema lists and nothing builds: refused because it is not one of the five (T-045 AC-39).
        ['status' => 'holiday'],
        ['shiftId' => ''],
        ['firstIn' => '2026-03-02T03:30:00Z'],
        ['lastOut' => '2026-03-02 11:30:00.000'],
        ['workedMinutes' => -1],
        ['approvedOvertimeMinutes' => -1],
        ['overtimeRateMultiplier' => '1,5'],
    ] as $bad) {
        expect(fn () => attContractDay($bad))->toThrow(InvalidArgumentException::class);
    }
});

it('refuses an on-leave day that names no leave request, and takes it once it does (T-045 AC-39: a day with status on_leave has a link)', function () {
    expect(fn () => attContractDay(['status' => 'on_leave']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => attContractDay(['status' => 'on_leave', 'leavePaidQuantity' => '1.0000']))->toThrow(InvalidArgumentException::class)
        ->and(attContractDay(['status' => 'on_leave', 'leaveRequestId' => '01JABCDEFGHJKMNPQRSTVWXYZ2', 'leavePaidQuantity' => '1.0000'])->status)->toBe('on_leave');
});

it('names the five day statuses once', function () {
    expect(AttendanceDay::STATUSES)->toBe(['present', 'late', 'half_day', 'absent', 'on_leave']);

    foreach (AttendanceDay::STATUSES as $status) {
        // An on_leave day carries a request and its quantity (T-045 AC-39); the others carry none.
        $leave = $status === 'on_leave' ? ['leaveRequestId' => '01JABCDEFGHJKMNPQRSTVWXYZ2', 'leavePaidQuantity' => '1.0000'] : [];

        expect(attContractDay(['status' => $status] + $leave)->status)->toBe($status);
    }
});

it('builds totals with the five status keys and refuses a missing, extra or negative one', function () {
    $good = new AttendanceTotals(['present' => 2, 'late' => 0, 'half_day' => 1, 'absent' => 0, 'on_leave' => 0], 1200, 60, 10, 0, ['1.5000' => 30], 1);

    expect($good->daysByStatus['half_day'])->toBe(1)
        ->and($good->approvedOvertimeMinutesByMultiplier)->toBe(['1.5000' => 30])
        ->and(AttendanceTotals::none()->daysByStatus)->toBe(['present' => 0, 'late' => 0, 'half_day' => 0, 'absent' => 0, 'on_leave' => 0]);

    expect(fn () => new AttendanceTotals(['present' => 0, 'late' => 0, 'half_day' => 0, 'absent' => 0], 0, 0, 0, 0, [], 0))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => new AttendanceTotals(['present' => 0, 'late' => 0, 'half_day' => 0, 'absent' => 0, 'on_leave' => 0, 'holiday' => 0], 0, 0, 0, 0, [], 0))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => new AttendanceTotals(['present' => -1, 'late' => 0, 'half_day' => 0, 'absent' => 0, 'on_leave' => 0], 0, 0, 0, 0, [], 0))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => new AttendanceTotals(['present' => 0, 'late' => 0, 'half_day' => 0, 'absent' => 0, 'on_leave' => 0], 0, 0, 0, 0, ['x' => 5], 0))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => new AttendanceTotals(['present' => 0, 'late' => 0, 'half_day' => 0, 'absent' => 0, 'on_leave' => 0], 0, 0, 0, 0, [], -1))
        ->toThrow(InvalidArgumentException::class);
});

it('builds a readiness that cannot say ready while a count blocks', function () {
    expect(AttendanceReadiness::allClear()->ready)->toBeTrue()
        ->and((new AttendanceReadiness(1, 0, 0, 0, 0, false))->needsReview)->toBe(1)
        // Zero counts and not ready is allowed: the range may simply not be over yet (D-51).
        ->and((new AttendanceReadiness(0, 0, 0, 0, 0, false))->ready)->toBeFalse();

    expect(fn () => new AttendanceReadiness(0, 0, 0, 1, 0, true))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new AttendanceReadiness(-1, 0, 0, 0, 0, false))->toThrow(InvalidArgumentException::class);
});

it('builds a lock result and refuses a negative count', function () {
    expect((new AttendanceLockResult(3, 1))->locked)->toBe(3);

    expect(fn () => new AttendanceLockResult(-1, 0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new AttendanceLockResult(0, -1))->toThrow(InvalidArgumentException::class);
});

it('names the five payroll refusals and carries the readiness only for not_ready', function () {
    expect(array_map(static fn (PayrollAttendanceRefusal $case): string => $case->value, PayrollAttendanceRefusal::cases()))
        ->toBe(['validation', 'range_invalid', 'not_ready', 'day_locked', 'not_found']);

    $plain = PayrollAttendanceRefused::because(PayrollAttendanceRefusal::DayLocked, 'A day is locked.');

    expect($plain->reason)->toBe(PayrollAttendanceRefusal::DayLocked)
        ->and($plain->readiness)->toBeNull();

    $readiness = new AttendanceReadiness(0, 0, 0, 2, 0, false);
    $notReady = PayrollAttendanceRefused::notReady($readiness);

    expect($notReady->reason)->toBe(PayrollAttendanceRefusal::NotReady)
        ->and($notReady->readiness)->toBe($readiness)
        ->and($notReady->getMessage())->not->toBe('');
});

it('names the three employee standings', function () {
    expect(array_map(static fn (EmployeeStanding $case): string => $case->value, EmployeeStanding::cases()))
        ->toBe(['unknown', 'not_acting', 'acting']);
});

it('builds a setting declaration and refuses an empty key or a type outside the five', function () {
    $good = new SettingDeclaration('hr.attendance.max_session_hours', 'hr', 'integer', 16, ['min' => 1, 'max' => 48], false);

    expect($good->key)->toBe('hr.attendance.max_session_hours')
        ->and($good->default)->toBe(16)
        ->and($good->syncToPos)->toBeFalse()
        ->and(SettingDeclaration::TYPES)->toBe(['string', 'integer', 'number', 'boolean', 'json']);

    foreach (SettingDeclaration::TYPES as $type) {
        expect((new SettingDeclaration('a.b', 'hr', $type, null, [], true))->type)->toBe($type);
    }

    foreach ([
        ['', 'hr', 'integer'],
        [' a.b', 'hr', 'integer'],
        [str_repeat('k', 121), 'hr', 'integer'],
        ['a.b', '', 'integer'],
        ['a.b', 'hr', 'decimal'],
        ['a.b', 'hr', ''],
        ['a.b', 'hr', 'Integer'],
    ] as [$key, $module, $type]) {
        expect(fn () => new SettingDeclaration($key, $module, $type, 1, [], false))->toThrow(InvalidArgumentException::class);
    }

    // The longest key the registry column holds is accepted.
    expect((new SettingDeclaration(str_repeat('k', 120), 'hr', 'string', 'x', [], false))->key)->toHaveLength(120);
});

it('keeps every new attendance contract free of imports outside contracts and PHP core', function () {
    $contracts = __DIR__.'/../../../contracts/src';
    $files = array_merge(
        glob($contracts.'/Hr/*Attendance*.php'),
        [
            $contracts.'/Access/EmployeeStanding.php',
            $contracts.'/Access/EmployeeStandings.php',
            $contracts.'/Organization/BranchTimezones.php',
            $contracts.'/Organization/EffectiveSettings.php',
            $contracts.'/Organization/SettingDeclaration.php',
            $contracts.'/Organization/DeclaresSettings.php',
            $contracts.'/Organization/SettingsRegistrySync.php',
        ]
    );

    // Eight files in Hr (the five values and the interface, the refusal and its reason, the default) and seven elsewhere.
    $inHr = glob($contracts.'/Hr/*Attendance*.php');

    expect($inHr)->toHaveCount(8);

    foreach ($files as $file) {
        preg_match_all('/^use\s+([^;]+);/m', (string) file_get_contents($file), $uses);

        foreach ($uses[1] as $imported) {
            expect(in_array($imported, ['InvalidArgumentException', 'LogicException', 'RuntimeException'], true))
                ->toBeTrue(basename($file).' imports '.$imported);
        }
    }
});
