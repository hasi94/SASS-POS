<?php

namespace Flexipos\Hr\Tests\Contracts;

use Flexipos\Contracts\Hr\LeaveReadiness;
use Flexipos\Contracts\Hr\LeaveTotals;
use Flexipos\Contracts\Hr\NoPayrollLeave;
use Flexipos\Contracts\Hr\PayrollLeave;

/*
|--------------------------------------------------------------------------
| The default payroll leave (T-044 plan step 2, AC-62, D-27)
|--------------------------------------------------------------------------
|
| `packages/contracts` has no tests directory, so the contract's default is
| tested by its first user, the way `NoPayrollAttendanceTest` does. One case
| per question of AC-59 to AC-61. Pure: no database, no container.
*/

const LEAVE_NO_PAYROLL_ID = '01JABCDEFGHJKMNPQRSTVWXYZ0';

it('is a payroll leave', function () {
    expect(new NoPayrollLeave)->toBeInstanceOf(PayrollLeave::class);
});

it('has no days to return', function () {
    expect((new NoPayrollLeave)->days(LEAVE_NO_PAYROLL_ID, '2026-03-01', '2026-03-31'))->toBe([]);
});

it('totals nothing, in the four-decimal scale', function () {
    $totals = (new NoPayrollLeave)->totals(LEAVE_NO_PAYROLL_ID, '2026-03-01', '2026-03-31');

    expect($totals)->toBeInstanceOf(LeaveTotals::class)
        ->and($totals->paidQuantity)->toBe('0.0000')
        ->and($totals->unpaidQuantity)->toBe('0.0000')
        ->and($totals->leaveDates)->toBe(0);
});

it('says every range is ready, with no pending request', function () {
    $readiness = (new NoPayrollLeave)->readiness([LEAVE_NO_PAYROLL_ID], '2026-03-01', '2026-03-31');

    expect($readiness)->toBeInstanceOf(LeaveReadiness::class)
        ->and($readiness->ready)->toBeTrue()
        ->and($readiness->pendingRequests)->toBe(0);
});

it('answers exactly the three questions of the contract and no others, and has no lock or unlock', function () {
    $methods = array_map(
        static fn (\ReflectionMethod $method): string => $method->getName(),
        (new \ReflectionClass(PayrollLeave::class))->getMethods()
    );
    sort($methods);

    expect($methods)->toBe(['days', 'readiness', 'totals']);

    // Control: the default implements none beyond the contract, so it cannot grow a fourth question quietly.
    $own = array_map(
        static fn (\ReflectionMethod $method): string => $method->getName(),
        (new \ReflectionClass(NoPayrollLeave::class))->getMethods()
    );
    sort($own);

    expect($own)->toBe($methods);
});
