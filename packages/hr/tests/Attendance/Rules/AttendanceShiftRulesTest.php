<?php

namespace Flexipos\Hr\Tests\Attendance\Rules;

use Flexipos\Hr\Attendance\Rules\ShiftInput;
use Flexipos\Hr\Attendance\Rules\ShiftRules;
use Flexipos\Hr\Exceptions\HrRefused;

/*
|--------------------------------------------------------------------------
| ShiftRules: the shape and the arithmetic of a shift (T-041 plan step 9;
| AC-15, AC-16, AC-17)
|--------------------------------------------------------------------------
|
| Pure. Every refusal is paired with the single change that removes the cause,
| so the cause is the field and nothing else. A refusal names the failing field
| and never echoes the value. An update is judged on the **merged** result.
*/

const ATT_SR_BRANCH = '01ARZ3NDEKTSV4RRFFQ69G5FAV';

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function attSrBody(array $overrides = []): array
{
    return array_merge([
        'code' => 'FIN-01', 'name' => 'Front of house', 'start_time' => '09:00', 'end_time' => '17:00',
        'break_minutes' => 60, 'grace_minutes' => 10, 'half_day_hours' => 4, 'full_day_hours' => 8,
    ], $overrides);
}

/**
 * The refusal a body gets on create, as `reason:field`, or `ok`.
 *
 * @param  array<string, mixed>  $body
 */
function attSrCreate(array $body): string
{
    try {
        ShiftRules::forCreate($body);

        return 'ok';
    } catch (HrRefused $refused) {
        return $refused->reason->value.':'.($refused->field ?? '');
    }
}

function attSrCurrent(): ShiftInput
{
    return ShiftRules::forCreate(attSrBody());
}

it('AC-14: accepts the minimal valid body and derives everything else', function () {
    $shift = ShiftRules::forCreate(attSrBody());

    expect($shift->code)->toBe('FIN-01')
        ->and($shift->name)->toBe('Front of house')
        ->and([$shift->startTime, $shift->endTime, $shift->crossesMidnight])->toBe(['09:00', '17:00', false])
        ->and([$shift->breakMinutes, $shift->graceMinutes])->toBe([60, 10])
        ->and([$shift->halfDayHours, $shift->fullDayHours])->toBe(['4.00', '8.00'])
        ->and($shift->overtimeAfterMinutes)->toBeNull()
        ->and($shift->branchId)->toBeNull();

    $full = ShiftRules::forCreate(attSrBody(['overtime_after_minutes' => 480, 'branch_id' => strtolower(ATT_SR_BRANCH)]));

    expect($full->overtimeAfterMinutes)->toBe(480)->and($full->branchId)->toBe(ATT_SR_BRANCH);
});

it('AC-15: upper-cases a code, and refuses whitespace, a leading dot and a 21st character', function () {
    expect(ShiftRules::forCreate(attSrBody(['code' => 'fin-01']))->code)->toBe('FIN-01');

    foreach (['FIN 01', '.AB', '-AB', '', ' ', 'FIN-01 ', ' FIN-01', "FIN-01\n", 'FIN_01', 'ÉCOLE', str_repeat('A', 21), 12345, null, ['A']] as $code) {
        expect(['code' => $code, 'result' => attSrCreate(attSrBody(['code' => $code]))])->toBe(['code' => $code, 'result' => 'validation:code']);
    }

    // Boundary: twenty characters is accepted, twenty-one refused (the control the refusal above needs).
    expect(ShiftRules::forCreate(attSrBody(['code' => str_repeat('A', 20)]))->code)->toBe(str_repeat('A', 20))
        ->and(attSrCreate(attSrBody(['code' => str_repeat('A', 21)])))->toBe('validation:code');
});

it('AC-15: trims a name, and refuses a blank one or one over 150 characters', function () {
    expect(ShiftRules::forCreate(attSrBody(['name' => '  Morning  ']))->name)->toBe('Morning')
        ->and(ShiftRules::forCreate(attSrBody(['name' => str_repeat('n', 150)]))->name)->toBe(str_repeat('n', 150))
        ->and(attSrCreate(attSrBody(['name' => str_repeat('n', 151)])))->toBe('validation:name');

    foreach (['', '   ', "\t", null, 5, ['x']] as $name) {
        expect(attSrCreate(attSrBody(['name' => $name])))->toBe('validation:name');
    }
});

it('AC-15: takes a time as HH:MM on a 24-hour clock only', function () {
    foreach (['00:00', '09:00', '23:59', '12:30'] as $good) {
        expect(attSrCreate(attSrBody(['start_time' => $good, 'end_time' => '23:58'])))->toBe('ok');
    }

    foreach (['24:00', '7:5', '7:05', '09:00:00', '09:60', '9am', '09-00', ' 09:00', '09:00 ', "09:00\n", '', null, 900, '0900'] as $bad) {
        expect(['start' => $bad, 'result' => attSrCreate(attSrBody(['start_time' => $bad]))])->toBe(['start' => $bad, 'result' => 'validation:start_time'])
            ->and(['end' => $bad, 'result' => attSrCreate(attSrBody(['end_time' => $bad]))])->toBe(['end' => $bad, 'result' => 'validation:end_time']);
    }
});

it('AC-15: refuses a shift whose start equals its end (a 24-hour shift is not supported)', function () {
    expect(attSrCreate(attSrBody(['start_time' => '09:00', 'end_time' => '09:00'])))->toBe('validation:end_time')
        // Control: one minute apart is a (very short) shift, once the break fits.
        ->and(attSrCreate(attSrBody(['start_time' => '09:00', 'end_time' => '09:01', 'break_minutes' => 0, 'half_day_hours' => 1, 'full_day_hours' => 2])))->toBe('ok');
});

it('AC-16: derives crosses_midnight and the span from the two times', function () {
    expect(ShiftRules::crossesMidnight('09:00', '17:00'))->toBeFalse()
        ->and(ShiftRules::spanMinutes('09:00', '17:00'))->toBe(480)
        ->and(ShiftRules::crossesMidnight('22:00', '06:00'))->toBeTrue()
        ->and(ShiftRules::spanMinutes('22:00', '06:00'))->toBe(480)
        ->and(ShiftRules::crossesMidnight('00:00', '08:00'))->toBeFalse()
        ->and(ShiftRules::spanMinutes('00:00', '08:00'))->toBe(480)
        ->and(ShiftRules::crossesMidnight('23:59', '00:01'))->toBeTrue()
        ->and(ShiftRules::spanMinutes('23:59', '00:01'))->toBe(2)
        ->and(ShiftRules::spanMinutes('00:01', '00:00'))->toBe(1439);

    $night = ShiftRules::forCreate(attSrBody(['start_time' => '22:00', 'end_time' => '06:00', 'break_minutes' => 30]));

    expect($night->crossesMidnight)->toBeTrue()
        ->and(ShiftRules::scheduledMinutes($night))->toBe(450)
        ->and(ShiftRules::scheduledMinutes(attSrCurrent()))->toBe(420);
});

it('AC-15: bounds the break by 480 and by the shift span', function () {
    // A long shift (00:00 to 20:00, 1,200 minutes) takes the largest break; one more is over the cap.
    $long = ['start_time' => '00:00', 'end_time' => '20:00', 'full_day_hours' => 20, 'half_day_hours' => 10];

    expect(attSrCreate(attSrBody($long + ['break_minutes' => 0])))->toBe('ok')
        ->and(attSrCreate(attSrBody($long + ['break_minutes' => 480])))->toBe('ok')
        ->and(attSrCreate(attSrBody($long + ['break_minutes' => 481])))->toBe('validation:break_minutes');

    // Not less than the span: 09:00 to 17:00 spans 480, so a break of 479 is accepted and 480 refused.
    expect(attSrCreate(attSrBody(['break_minutes' => 479])))->toBe('ok')
        ->and(attSrCreate(attSrBody(['break_minutes' => 480])))->toBe('validation:break_minutes');

    foreach ([-1, '60', 60.0, 60.5, null, true, [60]] as $bad) {
        expect(attSrCreate(attSrBody(['break_minutes' => $bad])))->toBe('validation:break_minutes');
    }
});

it('AC-15: bounds the grace by 120 minutes', function () {
    expect(attSrCreate(attSrBody(['grace_minutes' => 0])))->toBe('ok')
        ->and(attSrCreate(attSrBody(['grace_minutes' => 120])))->toBe('ok')
        ->and(attSrCreate(attSrBody(['grace_minutes' => 121])))->toBe('validation:grace_minutes')
        ->and(attSrCreate(attSrBody(['grace_minutes' => -1])))->toBe('validation:grace_minutes')
        ->and(attSrCreate(attSrBody(['grace_minutes' => '10'])))->toBe('validation:grace_minutes');
});

it('AC-15: takes hour thresholds to two decimals, positive, half below full, full at most 24', function () {
    $ok = [
        [4, 8], [4.5, 8], ['4.5', '8'], ['4.25', '8.75'], [0.01, 0.02], [1, 24], ['23.99', '24'], ['04', '08'], [3.0, 7.0],
    ];

    foreach ($ok as [$half, $full]) {
        expect([json_encode([$half, $full]) => attSrCreate(attSrBody(['half_day_hours' => $half, 'full_day_hours' => $full]))])
            ->toBe([json_encode([$half, $full]) => 'ok']);
    }

    $bad = [
        'three decimals' => [['half_day_hours' => '4.005'], 'half_day_hours'],
        'three decimals float' => [['full_day_hours' => 8.123], 'full_day_hours'],
        'zero half' => [['half_day_hours' => 0], 'half_day_hours'],
        'negative half' => [['half_day_hours' => -1], 'half_day_hours'],
        'zero full' => [['full_day_hours' => 0], 'full_day_hours'],
        'full over 24' => [['full_day_hours' => 24.01], 'full_day_hours'],
        'full 25' => [['full_day_hours' => 25], 'full_day_hours'],
        'half equal to full' => [['half_day_hours' => 8, 'full_day_hours' => 8], 'half_day_hours'],
        'half above full' => [['half_day_hours' => 9, 'full_day_hours' => 8], 'half_day_hours'],
        'not a number' => [['half_day_hours' => 'four'], 'half_day_hours'],
        'exponent' => [['half_day_hours' => '1e1'], 'half_day_hours'],
        'empty' => [['full_day_hours' => ''], 'full_day_hours'],
        'null' => [['full_day_hours' => null], 'full_day_hours'],
        'bool' => [['full_day_hours' => true], 'full_day_hours'],
        'comma' => [['half_day_hours' => '4,5'], 'half_day_hours'],
        'array' => [['half_day_hours' => [4]], 'half_day_hours'],
    ];

    foreach ($bad as $name => [$override, $field]) {
        expect([$name => attSrCreate(attSrBody($override))])->toBe([$name => 'validation:'.$field]);
    }

    // The accepted value is stored with two decimals.
    expect(ShiftRules::forCreate(attSrBody(['half_day_hours' => 4.5, 'full_day_hours' => '8']))->halfDayHours)->toBe('4.50')
        ->and(ShiftRules::forCreate(attSrBody(['half_day_hours' => 4.5, 'full_day_hours' => '8']))->fullDayHours)->toBe('8.00');
});

it('AC-15: takes an overtime threshold of 0 to 1440 or null', function () {
    expect(attSrCreate(attSrBody(['overtime_after_minutes' => 0])))->toBe('ok')
        ->and(attSrCreate(attSrBody(['overtime_after_minutes' => 1440])))->toBe('ok')
        ->and(attSrCreate(attSrBody(['overtime_after_minutes' => null])))->toBe('ok')
        ->and(attSrCreate(attSrBody(['overtime_after_minutes' => 1441])))->toBe('validation:overtime_after_minutes')
        ->and(attSrCreate(attSrBody(['overtime_after_minutes' => -1])))->toBe('validation:overtime_after_minutes')
        ->and(attSrCreate(attSrBody(['overtime_after_minutes' => '480'])))->toBe('validation:overtime_after_minutes')
        // An absent field is the same as null: this shift accrues no overtime (D-37).
        ->and(ShiftRules::forCreate(attSrBody())->overtimeAfterMinutes)->toBeNull();
});

it('AC-15: needs a branch that is a well-formed id, or none', function () {
    expect(attSrCreate(attSrBody(['branch_id' => ATT_SR_BRANCH])))->toBe('ok')
        ->and(attSrCreate(attSrBody(['branch_id' => null])))->toBe('ok');

    foreach (['', 'branch', substr(ATT_SR_BRANCH, 1), 12, ['x']] as $bad) {
        expect(attSrCreate(attSrBody(['branch_id' => $bad])))->toBe('validation:branch_id');
    }
});

it('AC-15: refuses a supplied crosses_midnight, is_active, id or any unknown field, naming it, and a missing required one', function () {
    foreach (['crosses_midnight' => false, 'is_active' => true, 'id' => ATT_SR_BRANCH, 'deleted_at' => null, 'colour' => 'red'] as $field => $value) {
        try {
            ShiftRules::forCreate(attSrBody([$field => $value]));
            $outcome = 'accepted';
        } catch (HrRefused $refused) {
            $outcome = $refused->reason->value.' '.json_encode($refused->context['fields'] ?? null);
        }

        expect([$field => $outcome])->toBe([$field => 'validation '.json_encode([$field])]);
    }

    foreach (['code', 'name', 'start_time', 'end_time', 'break_minutes', 'grace_minutes', 'half_day_hours', 'full_day_hours'] as $required) {
        $body = attSrBody();
        unset($body[$required]);

        expect([$required => attSrCreate($body)])->toBe([$required => 'validation:'.$required]);
    }
});

it('names a field and never echoes the value it was refused for', function () {
    foreach ([
        ['code', 'LEAKED CODE'], ['name', str_repeat('LEAKEDNAME', 20)], ['start_time', '99:99'], ['half_day_hours', '9.999'],
        ['branch_id', 'LEAKEDBRANCH'],
    ] as [$field, $value]) {
        try {
            ShiftRules::forCreate(attSrBody([$field => $value]));
            $message = '(accepted)';
        } catch (HrRefused $refused) {
            $message = $refused->getMessage();
        }

        expect($message)->not->toContain($value)->and($message)->toContain($field);
    }
});

it('AC-17: judges an update on the merged result, and re-derives crosses_midnight', function () {
    $current = attSrCurrent();

    $moved = ShiftRules::forUpdate(['start_time' => '22:00', 'end_time' => '06:00'], $current);

    expect($moved->crossesMidnight)->toBeTrue()
        ->and([$moved->startTime, $moved->endTime])->toBe(['22:00', '06:00'])
        // Untouched fields keep their value, and the code is carried unchanged.
        ->and([$moved->code, $moved->name, $moved->breakMinutes])->toBe(['FIN-01', 'Front of house', 60]);

    // A change that is fine alone but breaks the merged result: the new end leaves the break longer than the span.
    try {
        ShiftRules::forUpdate(['end_time' => '09:30'], $current);
        $outcome = 'accepted';
    } catch (HrRefused $refused) {
        $outcome = $refused->reason->value.':'.$refused->field;
    }

    expect($outcome)->toBe('validation:break_minutes');

    // Control: the same end time with a shorter break in the same request is accepted.
    expect(ShiftRules::forUpdate(['end_time' => '09:30', 'break_minutes' => 10], $current)->endTime)->toBe('09:30');

    // Half above full only by the merge: raising the half past the existing full.
    expect(fn () => ShiftRules::forUpdate(['half_day_hours' => 9], $current))->toThrow(HrRefused::class);
});

it('AC-17: refuses the fields that are not updatable here, and unknown ones as validation', function () {
    $current = attSrCurrent();

    foreach (['code', 'is_active', 'id', 'deleted_at', 'crosses_midnight'] as $field) {
        try {
            ShiftRules::forUpdate([$field => 'x', 'name' => 'Other'], $current);
            $reason = 'accepted';
        } catch (HrRefused $refused) {
            $reason = $refused->reason->value;
        }

        expect([$field => $reason])->toBe([$field => 'not_updatable_here']);
    }

    try {
        ShiftRules::forUpdate(['colour' => 'red'], $current);
        $reason = 'accepted';
    } catch (HrRefused $refused) {
        $reason = $refused->reason->value;
    }

    expect($reason)->toBe('validation');
});

it('AC-17: reports what an update changed, and nothing for one that changes nothing', function () {
    $current = attSrCurrent();

    expect($current->changedFrom($current))->toBe([])
        ->and(ShiftRules::forUpdate(['name' => 'Front of house', 'grace_minutes' => 10, 'half_day_hours' => '4'], $current)->changedFrom($current))->toBe([])
        ->and(ShiftRules::forUpdate(['grace_minutes' => 15, 'name' => 'Other'], $current)->changedFrom($current))->toBe(['name', 'grace_minutes'])
        ->and(ShiftRules::forUpdate(['start_time' => '22:00', 'end_time' => '06:00'], $current)->changedFrom($current))
        ->toBe(['start_time', 'end_time', 'crosses_midnight'])
        ->and(ShiftRules::forUpdate(['overtime_after_minutes' => 480], $current)->changedFrom($current))->toBe(['overtime_after_minutes'])
        ->and(ShiftRules::forUpdate(['branch_id' => ATT_SR_BRANCH], $current)->changedFrom($current))->toBe(['branch_id']);

    // An update may clear an optional field.
    $withOvertime = ShiftRules::forUpdate(['overtime_after_minutes' => 480, 'branch_id' => ATT_SR_BRANCH], $current);

    expect(ShiftRules::forUpdate(['overtime_after_minutes' => null, 'branch_id' => null], $withOvertime)->changedFrom($withOvertime))
        ->toBe(['overtime_after_minutes', 'branch_id']);
});

it('gives the terms the day figures need, and the fields a row stores', function () {
    $shift = ShiftRules::forCreate(attSrBody(['start_time' => '22:00', 'end_time' => '06:00', 'overtime_after_minutes' => 480]));
    $terms = $shift->terms();

    expect([$terms->startTime, $terms->endTime, $terms->crossesMidnight, $terms->breakMinutes, $terms->graceMinutes])->toBe(['22:00', '06:00', true, 60, 10])
        ->and([$terms->halfDayHours, $terms->fullDayHours, $terms->overtimeAfterMinutes])->toBe(['4.00', '8.00', 480])
        ->and($shift->storageTime('start_time'))->toBe('22:00:00')
        ->and(array_keys($shift->fields()))->toBe([
            'code', 'name', 'start_time', 'end_time', 'crosses_midnight', 'break_minutes', 'grace_minutes',
            'half_day_hours', 'full_day_hours', 'overtime_after_minutes', 'branch_id',
        ]);
});
