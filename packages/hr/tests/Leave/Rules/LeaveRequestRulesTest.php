<?php

namespace Flexipos\Hr\Tests\Leave\Rules;

use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Leave\Rules\RequestInput;
use Flexipos\Hr\Leave\Rules\RequestRules;
use Flexipos\Hr\Leave\Support\HalfDayPeriod;

/*
|--------------------------------------------------------------------------
| RequestRules: the shape of a leave request and its type and date rules
| (T-044 plan step 5; AC-30, AC-32, AC-33, AC-36)
|--------------------------------------------------------------------------
|
| Pure. Every refusal is paired with the single change that removes the cause.
| A refusal names the failing field and never echoes the value.
*/

const LEAVE_RR_EMPLOYEE = '01ARZ3NDEKTSV4RRFFQ69G5FAV';
const LEAVE_RR_TYPE = '01ARZ3NDEKTSV4RRFFQ69G5FAW';
const LEAVE_RR_BRANCH = '01ARZ3NDEKTSV4RRFFQ69G5FAX';
const LEAVE_RR_ID = '01ARZ3NDEKTSV4RRFFQ69G5FAY';

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function leaveRrBody(array $overrides = []): array
{
    return array_merge([
        'employee_id' => LEAVE_RR_EMPLOYEE, 'leave_type_id' => LEAVE_RR_TYPE, 'branch_id' => LEAVE_RR_BRANCH,
        'from_date' => '2026-12-07', 'to_date' => '2026-12-09',
    ], $overrides);
}

/**
 * The refusal a body gets, as `reason:field`, or `ok`.
 *
 * @param  array<array-key, mixed>  $body
 */
function leaveRrParse(array $body): string
{
    try {
        RequestRules::parse($body);

        return 'ok';
    } catch (HrRefused $refused) {
        return $refused->reason->value.':'.($refused->field ?? '');
    }
}

/**
 * The refusal the type and date rules give, as `reason:field`, or the period year.
 *
 * @param  array<string, mixed>  $overrides  body overrides
 */
function leaveRrJudge(array $overrides, bool $halfDays, ?int $maxConsecutive, string $today, int $backdate, ?int $utcYear = null): string
{
    try {
        // The current UTC year is the year of the branch's date unless a case says otherwise.
        return (string) RequestRules::judge(RequestRules::parse(leaveRrBody($overrides)), $halfDays, $maxConsecutive, $today, $backdate, $utcYear ?? (int) substr($today, 0, 4));
    } catch (HrRefused $refused) {
        return $refused->reason->value.':'.($refused->field ?? '');
    }
}

it('AC-30: accepts the minimal body, upper-casing the ids, and reads an omitted half-day flag as false', function () {
    $request = RequestRules::parse(leaveRrBody(['employee_id' => strtolower(LEAVE_RR_EMPLOYEE)]));

    expect($request->employeeId)->toBe(LEAVE_RR_EMPLOYEE)
        ->and($request->leaveTypeId)->toBe(LEAVE_RR_TYPE)
        ->and($request->branchId)->toBe(LEAVE_RR_BRANCH)
        ->and([$request->fromDate, $request->toDate])->toBe(['2026-12-07', '2026-12-09'])
        ->and($request->isHalfDay)->toBeFalse()
        ->and($request->halfDayPeriod)->toBeNull()
        ->and($request->reason)->toBeNull()
        ->and($request->id)->toBeNull()
        ->and($request->span())->toBe(3);

    $full = RequestRules::parse(leaveRrBody(['id' => strtolower(LEAVE_RR_ID), 'reason' => '  Family event  ']));

    expect($full->id)->toBe(LEAVE_RR_ID)->and($full->reason)->toBe('Family event');
});

it('AC-30: refuses each missing required field naming it', function () {
    foreach (['employee_id', 'leave_type_id', 'branch_id', 'from_date', 'to_date'] as $field) {
        $body = leaveRrBody();
        unset($body[$field]);

        expect([$field => leaveRrParse($body)])->toBe([$field => 'validation:'.$field]);
    }
});

it('AC-30: refuses a malformed id and a malformed or non-existent date, and accepts a leap day', function () {
    foreach (['employee_id', 'leave_type_id', 'branch_id'] as $field) {
        foreach (['not-an-id', '', 7, null, strtolower(LEAVE_RR_ID).'0'] as $bad) {
            expect([$field => leaveRrParse(leaveRrBody([$field => $bad]))])->toBe([$field => 'validation:'.$field]);
        }
    }

    foreach (['from_date', 'to_date'] as $field) {
        foreach (['2026-02-29', '2026-13-01', '26-12-07', '2026-12-7', '2026-12-07T00:00:00', 20261207, null, ''] as $bad) {
            expect([$field => leaveRrParse(leaveRrBody([$field => $bad]))])->toBe([$field => 'validation:'.$field]);
        }
    }

    expect(leaveRrParse(leaveRrBody(['from_date' => '2028-02-29', 'to_date' => '2028-02-29'])))->toBe('ok');
});

it('AC-30: refuses every system-owned field, and any unknown field, naming it', function () {
    foreach (['days', 'status', 'period_year', 'requested_by', 'decided_by', 'created_at', 'colour'] as $field) {
        try {
            RequestRules::parse(leaveRrBody([$field => 'x']));
            $fields = [];
        } catch (HrRefused $refused) {
            $fields = $refused->context['fields'] ?? [];
        }

        expect([$field => $fields])->toBe([$field => [$field]]);
    }
});

it('AC-30: accepts reason of 1 and 500 characters, refuses 501 and blank, and reads null as absent', function () {
    expect(leaveRrParse(leaveRrBody(['reason' => 'x'])))->toBe('ok')
        ->and(leaveRrParse(leaveRrBody(['reason' => str_repeat('r', 500)])))->toBe('ok')
        ->and(leaveRrParse(leaveRrBody(['reason' => str_repeat('r', 501)])))->toBe('validation:reason')
        ->and(leaveRrParse(leaveRrBody(['reason' => '   '])))->toBe('validation:reason')
        ->and(leaveRrParse(leaveRrBody(['reason' => ''])))->toBe('validation:reason')
        ->and(leaveRrParse(leaveRrBody(['reason' => 5])))->toBe('validation:reason')
        ->and(leaveRrParse(leaveRrBody(['reason' => null])))->toBe('ok')
        ->and(RequestRules::parse(leaveRrBody(['reason' => null]))->reason)->toBeNull();
});

it('AC-30: refuses an id that is not a well-formed ULID, and a null id', function () {
    expect(leaveRrParse(leaveRrBody(['id' => LEAVE_RR_ID])))->toBe('ok')
        ->and(leaveRrParse(leaveRrBody(['id' => 'abc'])))->toBe('validation:id')
        ->and(leaveRrParse(leaveRrBody(['id' => null])))->toBe('validation:id')
        ->and(leaveRrParse(leaveRrBody(['id' => 12])))->toBe('validation:id');
});

it('AC-30, AC-36: refuses the half-day shape errors, each naming its field', function () {
    $half = ['is_half_day' => true, 'from_date' => '2026-12-07', 'to_date' => '2026-12-07'];

    expect(leaveRrParse(leaveRrBody($half + ['half_day_period' => 'morning'])))->toBe('ok')
        ->and(leaveRrParse(leaveRrBody($half + ['half_day_period' => 'afternoon'])))->toBe('ok')
        // A half day with no period, a bad period, a period without a half day.
        ->and(leaveRrParse(leaveRrBody($half)))->toBe('validation:half_day_period')
        ->and(leaveRrParse(leaveRrBody($half + ['half_day_period' => 'evening'])))->toBe('validation:half_day_period')
        ->and(leaveRrParse(leaveRrBody($half + ['half_day_period' => 'Morning'])))->toBe('validation:half_day_period')
        ->and(leaveRrParse(leaveRrBody(['half_day_period' => 'morning'])))->toBe('validation:half_day_period')
        ->and(leaveRrParse(leaveRrBody(['is_half_day' => false, 'half_day_period' => 'morning'])))->toBe('validation:half_day_period')
        // A half day over two dates names the second date.
        ->and(leaveRrParse(leaveRrBody(['is_half_day' => true, 'half_day_period' => 'morning'])))->toBe('validation:to_date')
        // is_half_day is a boolean or nothing.
        ->and(leaveRrParse(leaveRrBody(['is_half_day' => 'true'])))->toBe('validation:is_half_day')
        ->and(leaveRrParse(leaveRrBody(['is_half_day' => 1])))->toBe('validation:is_half_day')
        ->and(leaveRrParse(leaveRrBody(['is_half_day' => null])))->toBe('validation:is_half_day')
        ->and(leaveRrParse(leaveRrBody(['is_half_day' => false])))->toBe('ok');

    $parsed = RequestRules::parse(leaveRrBody($half + ['half_day_period' => 'afternoon']));

    expect($parsed->isHalfDay)->toBeTrue()->and($parsed->halfDayPeriod)->toBe(HalfDayPeriod::Afternoon)->and($parsed->span())->toBe(1);
});

it('AC-30: refuses from_date after to_date as date_order, after the other shape rules, and accepts equal dates', function () {
    expect(leaveRrParse(leaveRrBody(['from_date' => '2026-12-09', 'to_date' => '2026-12-07'])))->toBe('date_order:from_date')
        ->and(leaveRrParse(leaveRrBody(['from_date' => '2026-12-07', 'to_date' => '2026-12-07'])))->toBe('ok')
        // A malformed reason is judged before the date order.
        ->and(leaveRrParse(leaveRrBody(['from_date' => '2026-12-09', 'to_date' => '2026-12-07', 'reason' => '  '])))->toBe('validation:reason')
        // A half day across two dates names to_date, before date_order is considered.
        ->and(leaveRrParse(leaveRrBody(['is_half_day' => true, 'half_day_period' => 'morning', 'from_date' => '2026-12-09', 'to_date' => '2026-12-07'])))->toBe('validation:to_date');
});

it('AC-30: never echoes a submitted value in a refusal', function () {
    foreach ([['reason' => str_repeat('private-medical-detail ', 40)], ['from_date' => '2026-02-29x'], ['employee_id' => 'secret-token']] as $override) {
        try {
            RequestRules::parse(leaveRrBody($override));
            $message = '';
        } catch (HrRefused $refused) {
            $message = $refused->getMessage();
        }

        expect($message)->not->toBe('');

        foreach ($override as $value) {
            expect($message)->not->toContain((string) $value);
        }
    }
});

it('S-1: a request in the current UTC year or the next is accepted and one further out is refused naming from_date, the same bound as a grant', function () {
    $in = static fn (string $date): array => ['from_date' => $date, 'to_date' => $date];

    expect(leaveRrJudge($in('2026-12-07'), true, null, '2026-12-01', 0, 2026))->toBe('2026')
        ->and(leaveRrJudge($in('2027-12-31'), true, null, '2026-12-01', 0, 2026))->toBe('2027')
        ->and(leaveRrJudge($in('2028-01-01'), true, null, '2026-12-01', 0, 2026))->toBe('validation:from_date')
        ->and(leaveRrJudge($in('2999-06-01'), true, null, '2026-12-01', 0, 2026))->toBe('validation:from_date')
        // The bound moves with the year it is given.
        ->and(leaveRrJudge($in('2028-01-01'), true, null, '2027-12-01', 0, 2027))->toBe('2028')
        // A range across two years is still refused for its two years first, naming to_date.
        ->and(leaveRrJudge(['from_date' => '2027-12-31', 'to_date' => '2028-01-01'], true, null, '2026-12-01', 0, 2026))->toBe('validation:to_date');
});

it('AC-32: a span equal to max_consecutive_days is accepted and one more is refused naming to_date', function () {
    // 2026-12-07 .. 2026-12-09 is three days.
    expect(leaveRrJudge([], true, 3, '2026-12-01', 0))->toBe('2026')
        ->and(leaveRrJudge([], true, 2, '2026-12-01', 0))->toBe('validation:to_date')
        ->and(leaveRrJudge([], true, null, '2026-12-01', 0))->toBe('2026');
});

it('AC-32: a span of 366 days is accepted and 367 refused naming to_date, whatever the type says', function () {
    // 2028 is a leap year: 2028-01-01 .. 2028-12-31 is 366 days.
    expect(leaveRrJudge(['from_date' => '2028-01-01', 'to_date' => '2028-12-31'], true, null, '2027-12-01', 366))->toBe('2028')
        ->and(leaveRrJudge(['from_date' => '2027-12-31', 'to_date' => '2028-12-31'], true, null, '2027-12-01', 0))->toBe('validation:to_date');
});

it('AC-32: a half day on a type without half days is refused naming is_half_day, and is fine on one with', function () {
    $half = ['is_half_day' => true, 'half_day_period' => 'morning', 'from_date' => '2026-12-07', 'to_date' => '2026-12-07'];

    expect(leaveRrJudge($half, false, null, '2026-12-01', 0))->toBe('validation:is_half_day')
        ->and(leaveRrJudge($half, true, null, '2026-12-01', 0))->toBe('2026');
});

it('AC-33: two dates in different calendar years are refused naming to_date, and the period year is the first date\'s', function () {
    expect(leaveRrJudge(['from_date' => '2026-12-31', 'to_date' => '2027-01-01'], true, null, '2026-12-01', 0))->toBe('validation:to_date')
        ->and(leaveRrJudge(['from_date' => '2026-12-30', 'to_date' => '2026-12-31'], true, null, '2026-12-01', 0))->toBe('2026')
        ->and(leaveRrJudge(['from_date' => '2027-01-01', 'to_date' => '2027-01-02'], true, null, '2026-12-01', 0))->toBe('2027');
});

it('AC-33: with the backdate allowance 0 today is accepted and yesterday refused naming from_date', function () {
    expect(leaveRrJudge(['from_date' => '2026-12-07', 'to_date' => '2026-12-07'], true, null, '2026-12-07', 0))->toBe('2026')
        ->and(leaveRrJudge(['from_date' => '2026-12-06', 'to_date' => '2026-12-07'], true, null, '2026-12-07', 0))->toBe('validation:from_date');
});

it('AC-33: with the backdate allowance 7 seven days back is accepted and eight refused', function () {
    expect(leaveRrJudge(['from_date' => '2026-11-30', 'to_date' => '2026-12-07'], true, null, '2026-12-07', 7))->toBe('2026')
        ->and(leaveRrJudge(['from_date' => '2026-11-29', 'to_date' => '2026-12-07'], true, null, '2026-12-07', 7))->toBe('validation:from_date')
        // The backdate allowance reaches across a year boundary the way the calendar does.
        ->and(leaveRrJudge(['from_date' => '2026-01-01', 'to_date' => '2026-01-05'], true, null, '2026-01-04', 7))->toBe('2026');
});

it('judges the rules in the plan\'s order: half day, type length, protective bound, one year, backdate', function () {
    $half = ['is_half_day' => true, 'half_day_period' => 'morning', 'from_date' => '2026-12-01', 'to_date' => '2026-12-01'];

    // A half day on a no-half-day type that is also too far back: the type rule names is_half_day first.
    expect(leaveRrJudge($half, false, null, '2026-12-20', 0))->toBe('validation:is_half_day')
        // Over the type's length and across a year: the length names to_date first (same field, earlier rule).
        ->and(leaveRrJudge(['from_date' => '2026-12-20', 'to_date' => '2027-01-05'], true, 3, '2026-12-01', 0))->toBe('validation:to_date')
        // Across a year and too far back: to_date comes before from_date.
        ->and(leaveRrJudge(['from_date' => '2026-12-20', 'to_date' => '2027-01-05'], true, null, '2027-01-04', 0))->toBe('validation:to_date')
        // Too far back alone names from_date.
        ->and(leaveRrJudge(['from_date' => '2026-12-01', 'to_date' => '2026-12-05'], true, null, '2026-12-20', 0))->toBe('validation:from_date');
});

it('carries its span from the two dates, both counted', function () {
    $one = new RequestInput(null, LEAVE_RR_EMPLOYEE, LEAVE_RR_TYPE, LEAVE_RR_BRANCH, '2026-12-07', '2026-12-07', false, null, null);
    $week = new RequestInput(null, LEAVE_RR_EMPLOYEE, LEAVE_RR_TYPE, LEAVE_RR_BRANCH, '2026-12-07', '2026-12-13', false, null, null);

    expect($one->span())->toBe(1)->and($week->span())->toBe(7);
});
