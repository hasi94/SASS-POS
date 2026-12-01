<?php

namespace Flexipos\Hr\Tests\Leave\Rules;

use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Leave\Rules\ThirdPerson;

/*
|--------------------------------------------------------------------------
| ThirdPerson: nobody decides their own leave (T-044 plan step 5; AC-22,
| AC-24, AC-47, AC-52, D-12)
|--------------------------------------------------------------------------
|
| Pure. The actor being the employee, or the requester, is refused
| `self_approval`; a third person is accepted. A grant and an adjustment name no
| requester, so only the employee is judged.
*/

const LEAVE_TP_EMPLOYEE = '01ARZ3NDEKTSV4RRFFQ69G5FAV';
const LEAVE_TP_REQUESTER = '01ARZ3NDEKTSV4RRFFQ69G5FAW';
const LEAVE_TP_OTHER = '01ARZ3NDEKTSV4RRFFQ69G5FAX';

it('refuses the employee deciding their own request, and the requester deciding the request they filed', function () {
    expect(ThirdPerson::refuses(LEAVE_TP_EMPLOYEE, LEAVE_TP_EMPLOYEE, LEAVE_TP_REQUESTER))->toBeTrue()
        ->and(ThirdPerson::refuses(LEAVE_TP_REQUESTER, LEAVE_TP_EMPLOYEE, LEAVE_TP_REQUESTER))->toBeTrue()
        // The employee who filed their own request is both.
        ->and(ThirdPerson::refuses(LEAVE_TP_EMPLOYEE, LEAVE_TP_EMPLOYEE, LEAVE_TP_EMPLOYEE))->toBeTrue();
});

it('accepts a third person, which is the control that removes the cause', function () {
    expect(ThirdPerson::refuses(LEAVE_TP_OTHER, LEAVE_TP_EMPLOYEE, LEAVE_TP_REQUESTER))->toBeFalse();

    ThirdPerson::assert(LEAVE_TP_OTHER, LEAVE_TP_EMPLOYEE, LEAVE_TP_REQUESTER);

    expect(true)->toBeTrue();
});

it('judges only the employee when there is no requester, as a grant or an adjustment does', function () {
    expect(ThirdPerson::refuses(LEAVE_TP_EMPLOYEE, LEAVE_TP_EMPLOYEE))->toBeTrue()
        ->and(ThirdPerson::refuses(LEAVE_TP_REQUESTER, LEAVE_TP_EMPLOYEE))->toBeFalse();
});

it('compares ids in the upper-case form every id is stored in', function () {
    expect(ThirdPerson::refuses(strtolower(LEAVE_TP_EMPLOYEE), LEAVE_TP_EMPLOYEE))->toBeTrue()
        ->and(ThirdPerson::refuses(LEAVE_TP_REQUESTER, LEAVE_TP_EMPLOYEE, strtolower(LEAVE_TP_REQUESTER)))->toBeTrue();
});

it('refuses with self_approval, naming no field and quoting no id', function () {
    try {
        ThirdPerson::assert(LEAVE_TP_REQUESTER, LEAVE_TP_EMPLOYEE, LEAVE_TP_REQUESTER);
        $refusal = null;
    } catch (HrRefused $refused) {
        $refusal = $refused;
    }

    expect($refusal)->not->toBeNull()
        ->and($refusal->reason)->toBe(HrRefusal::SelfApproval)
        ->and($refusal->field)->toBeNull()
        ->and($refusal->getMessage())->not->toContain(LEAVE_TP_REQUESTER)
        ->and($refusal->getMessage())->not->toContain(LEAVE_TP_EMPLOYEE);
});
