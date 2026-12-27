<?php

namespace Flexipos\Hr\Tests\Leave\Rules;

use Flexipos\Hr\Leave\Rules\ReplayPayload;
use Flexipos\Hr\Leave\Rules\RequestRules;

/*
|--------------------------------------------------------------------------
| ReplayPayload: what makes two sends of one request id the same request
| (T-044 plan step 5; AC-41, AC-42, D-47)
|--------------------------------------------------------------------------
|
| Pure. The payload is the employee, type, branch, both dates, the half-day
| flag and period and the trimmed reason: never the actor, never the time. Each
| field that is part of it, changed alone, is a conflict; each that is not, is
| not in the payload at all.
*/

const LEAVE_RP_EMPLOYEE = '01ARZ3NDEKTSV4RRFFQ69G5FAV';
const LEAVE_RP_TYPE = '01ARZ3NDEKTSV4RRFFQ69G5FAW';
const LEAVE_RP_BRANCH = '01ARZ3NDEKTSV4RRFFQ69G5FAX';
const LEAVE_RP_OTHER = '01ARZ3NDEKTSV4RRFFQ69G5FAZ';

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function leaveRpBody(array $overrides = []): array
{
    return array_merge([
        'employee_id' => LEAVE_RP_EMPLOYEE, 'leave_type_id' => LEAVE_RP_TYPE, 'branch_id' => LEAVE_RP_BRANCH,
        'from_date' => '2026-12-07', 'to_date' => '2026-12-09', 'reason' => 'Family event',
    ], $overrides);
}

/**
 * A stored row as the table holds it for the same request.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function leaveRpRow(array $overrides = []): array
{
    return array_merge([
        'employee_id' => LEAVE_RP_EMPLOYEE, 'leave_type_id' => LEAVE_RP_TYPE, 'branch_id' => LEAVE_RP_BRANCH,
        'from_date' => '2026-12-07', 'to_date' => '2026-12-09', 'is_half_day' => 0, 'half_day_period' => null,
        'reason' => 'Family event',
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $overrides  body overrides
 * @param  array<string, mixed>  $rowOverrides  stored-row overrides
 */
function leaveRpSame(array $overrides, array $rowOverrides = []): bool
{
    return ReplayPayload::of(RequestRules::parse(leaveRpBody($overrides)))->equals(ReplayPayload::fromRow(leaveRpRow($rowOverrides)));
}

it('is identical to the stored row it was made from, whoever sends it and whenever', function () {
    // The payload has no actor and no time, so a retry by another person a day later is the same payload.
    expect(leaveRpSame([]))->toBeTrue()
        ->and(leaveRpSame(['id' => '01ARZ3NDEKTSV4RRFFQ69G5FB0']))->toBeTrue();
});

it('treats an omitted is_half_day as false and an explicit false the same', function () {
    expect(leaveRpSame(['is_half_day' => false]))->toBeTrue()
        ->and(leaveRpSame([], ['is_half_day' => false]))->toBeTrue()
        ->and(leaveRpSame([], ['is_half_day' => '0']))->toBeTrue();
});

it('treats a reason differing only in surrounding spaces as identical, and a missing reason as an empty one', function () {
    expect(leaveRpSame(['reason' => '  Family event  ']))->toBeTrue()
        ->and(leaveRpSame(['reason' => null], ['reason' => null]))->toBeTrue()
        ->and(leaveRpSame(['reason' => null], ['reason' => '']))->toBeTrue();
});

it('is a conflict when any one field of the payload differs', function () {
    $differing = [
        'employee_id' => [['employee_id' => LEAVE_RP_OTHER], []],
        'leave_type_id' => [['leave_type_id' => LEAVE_RP_OTHER], []],
        'branch_id' => [['branch_id' => LEAVE_RP_OTHER], []],
        'from_date' => [['from_date' => '2026-12-08'], []],
        'to_date' => [['to_date' => '2026-12-10'], []],
        'is_half_day' => [['is_half_day' => true, 'half_day_period' => 'morning', 'from_date' => '2026-12-07', 'to_date' => '2026-12-07'], ['to_date' => '2026-12-07']],
        'half_day_period' => [
            ['is_half_day' => true, 'half_day_period' => 'afternoon', 'from_date' => '2026-12-07', 'to_date' => '2026-12-07'],
            ['is_half_day' => 1, 'half_day_period' => 'morning', 'to_date' => '2026-12-07'],
        ],
        'reason' => [['reason' => 'Another reason'], []],
        'reason removed' => [['reason' => null], []],
        'reason added' => [[], ['reason' => null]],
    ];

    foreach ($differing as $field => [$body, $row]) {
        expect([$field => leaveRpSame($body, $row)])->toBe([$field => false]);
    }

    // Control: the same payload built the same way is identical.
    expect(leaveRpSame(['is_half_day' => true, 'half_day_period' => 'morning', 'from_date' => '2026-12-07', 'to_date' => '2026-12-07'], [
        'is_half_day' => 1, 'half_day_period' => 'morning', 'to_date' => '2026-12-07',
    ]))->toBeTrue();
});

it('compares ids upper-cased and dates cut to the day, the forms the table and the rules both produce', function () {
    expect(leaveRpSame(['employee_id' => strtolower(LEAVE_RP_EMPLOYEE)]))->toBeTrue()
        ->and(leaveRpSame([], ['employee_id' => strtolower(LEAVE_RP_EMPLOYEE)]))->toBeTrue()
        ->and(leaveRpSame([], ['from_date' => '2026-12-07 00:00:00', 'to_date' => '2026-12-09 00:00:00']))->toBeTrue();
});
