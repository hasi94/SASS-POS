<?php

namespace Flexipos\Hr\Tests\Contracts;

use Flexipos\Contracts\Hr\AttendanceDay;
use Flexipos\Contracts\Hr\AttendanceLockResult;
use Flexipos\Contracts\Hr\AttendanceReadiness;
use Flexipos\Contracts\Hr\AttendanceTotals;
use Flexipos\Contracts\Hr\NoPayrollAttendance;
use Flexipos\Contracts\Hr\PayrollAttendance;

/*
|--------------------------------------------------------------------------
| The default payroll attendance (T-041 plan step 2, AC-71, D-24)
|--------------------------------------------------------------------------
|
| `packages/contracts` has no tests directory, so the contract's default is
| tested by its first user, the way `NoOrgChartTest` does. One case per
| question of AC-67. Pure: no database, no container.
*/

const ATT_NO_PAYROLL_ID = '01JABCDEFGHJKMNPQRSTVWXYZ0';

it('is a payroll attendance', function () {
    expect(new NoPayrollAttendance)->toBeInstanceOf(PayrollAttendance::class);
});

it('has no days to return', function () {
    expect((new NoPayrollAttendance)->days(ATT_NO_PAYROLL_ID, '2026-03-01', '2026-03-31'))->toBe([]);
});

it('totals nothing, and still names all five statuses and both leave sums', function () {
    $totals = (new NoPayrollAttendance)->totals(ATT_NO_PAYROLL_ID, '2026-03-01', '2026-03-31');

    expect($totals)->toBeInstanceOf(AttendanceTotals::class)
        ->and($totals->daysByStatus)->toBe(['present' => 0, 'late' => 0, 'half_day' => 0, 'absent' => 0, 'on_leave' => 0])
        ->and([$totals->workedMinutes, $totals->breakMinutes, $totals->lateMinutes, $totals->earlyLeaveMinutes, $totals->unsettledDays])
        ->toBe([0, 0, 0, 0, 0])
        ->and([$totals->leavePaidQuantity, $totals->leaveUnpaidQuantity])->toBe(['0.0000', '0.0000'])
        ->and($totals->approvedOvertimeMinutesByMultiplier)->toBe([]);
});

it('says every range is ready, with every count zero', function () {
    $readiness = (new NoPayrollAttendance)->readiness([ATT_NO_PAYROLL_ID], '2026-03-01', '2026-03-31');

    expect($readiness)->toBeInstanceOf(AttendanceReadiness::class)
        ->and($readiness->ready)->toBeTrue()
        ->and([$readiness->needsReview, $readiness->notFinal, $readiness->pendingCorrections, $readiness->pendingOvertime, $readiness->missingDays])
        ->toBe([0, 0, 0, 0, 0]);
});

it('locks nothing', function () {
    $result = (new NoPayrollAttendance)->lock([ATT_NO_PAYROLL_ID], '2026-03-01', '2026-03-31', 'RUN-1', ATT_NO_PAYROLL_ID);

    expect($result)->toBeInstanceOf(AttendanceLockResult::class)
        ->and([$result->locked, $result->unchanged])->toBe([0, 0]);
});

it('unlocks nothing', function () {
    expect((new NoPayrollAttendance)->unlock('RUN-1', ATT_NO_PAYROLL_ID))->toBe(0);
});

it('answers exactly the five questions of the contract and no others', function () {
    $methods = array_map(
        static fn (\ReflectionMethod $method): string => $method->getName(),
        (new \ReflectionClass(PayrollAttendance::class))->getMethods()
    );
    sort($methods);

    expect($methods)->toBe(['days', 'lock', 'readiness', 'totals', 'unlock']);

    // Control: the default implements none beyond the contract, so it cannot grow a sixth question quietly.
    $own = array_map(
        static fn (\ReflectionMethod $method): string => $method->getName(),
        (new \ReflectionClass(NoPayrollAttendance::class))->getMethods()
    );
    sort($own);

    expect($own)->toBe($methods);

    // A day built by hand is not what this default ever returns.
    expect(AttendanceDay::STATUSES)->toBe(['present', 'late', 'half_day', 'absent', 'on_leave']);
});
