<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Salaries;

use Flexipos\Payroll\Exceptions\PayrollRefused;
use Flexipos\Payroll\Salaries\OverrideMode;
use Flexipos\Payroll\Salaries\SalaryOverrideInput;
use Flexipos\Payroll\Support\Money;
use Flexipos\Payroll\Support\Percent;

/*
|--------------------------------------------------------------------------
| T-050 step I3 - SalaryOverrideInput (T-048 AC-38 pure half, AC-40 pure
| half, AC-71; T-050 R-2 / D-53; plan Ruling 7 step 2). Pure: no database.
|--------------------------------------------------------------------------
*/

const SOI_ACTOR = '01HZZZZZZZZZZZZZZZZZZZZZZ3';

/**
 * A body that passes every pure check, with overrides.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function soiBody(array $overrides = []): array
{
    return array_merge([
        'override_id' => '01HZZZZZZZZZZZZZZZZZZZZZZ1',
        'employee_id' => '01HZZZZZZZZZZZZZZZZZZZZZZ2',
        'component_id' => '01HZZZZZZZZZZZZZZZZZZZZZZ4',
        'effective_from' => '2027-01-01',
        'amount' => '12000',
        'reason' => null,
    ], $overrides);
}

/**
 * What parsing a body refuses with, as `[reason, field]`, or null.
 *
 * @param  array<string, mixed>  $body
 * @return array{string, ?string}|null
 */
function soiRefusal(array $body, string $actor = SOI_ACTOR): ?array
{
    try {
        SalaryOverrideInput::parse($body, $actor);
    } catch (PayrollRefused $e) {
        return [$e->reason->value, $e->field];
    }

    return null;
}

/**
 * A body with the value keys replaced by exactly these.
 *
 * @param  array<string, mixed>  $values
 * @return array<string, mixed>
 */
function soiWith(array $values): array
{
    $body = soiBody();
    unset($body['amount']);

    return array_merge($body, $values);
}

it('parses an amount, a percent and a clear into exact drafts (AC-37)', function () {
    $amount = SalaryOverrideInput::parse(soiBody(['amount' => '12000.5', 'reason' => ' waiver ']), SOI_ACTOR);
    $percent = SalaryOverrideInput::parse(soiWith(['percent' => '7.5']), SOI_ACTOR);
    $clear = SalaryOverrideInput::parse(soiWith(['clear' => true]), SOI_ACTOR);

    expect($amount->mode)->toBe(OverrideMode::Amount)
        ->and($amount->value === null ? null : Money::format($amount->value))->toBe('12000.5000')
        ->and($amount->reason)->toBe('waiver')
        ->and($amount->overrideId)->toBe('01HZZZZZZZZZZZZZZZZZZZZZZ1')
        ->and($amount->employeeId)->toBe('01HZZZZZZZZZZZZZZZZZZZZZZ2')
        ->and($amount->componentId)->toBe('01HZZZZZZZZZZZZZZZZZZZZZZ4')
        ->and($amount->effectiveFrom)->toBe('2027-01-01')
        ->and($percent->mode)->toBe(OverrideMode::Percent)
        ->and($percent->value === null ? null : Percent::format($percent->value))->toBe('7.5000')
        ->and($clear->mode)->toBe(OverrideMode::Clear)
        ->and($clear->value)->toBeNull();
});

it('names every forbidden key together in one unknown_field (AC-37)', function () {
    try {
        SalaryOverrideInput::parse(soiBody(['component_code' => 'x', 'effective_to' => 'x', 'value' => 'x', 'revision' => 1]), SOI_ACTOR);
        $caught = null;
    } catch (PayrollRefused $e) {
        $caught = $e;
    }

    expect($caught?->reason->value)->toBe('unknown_field')
        ->and($caught?->field)->toBe('component_code');

    foreach (['component_code', 'effective_to', 'value', 'revision'] as $key) {
        expect($caught?->getMessage())->toContain($key);
    }
});

it('accepts a zero amount and a zero percent: a waiver, never a clear (AC-38)', function (string $key, string $value, OverrideMode $mode) {
    $draft = SalaryOverrideInput::parse(soiWith([$key => $value]), SOI_ACTOR);

    expect($draft->mode)->toBe($mode)
        ->and($draft->value?->isZero())->toBeTrue();
})->with([
    'amount 0' => ['amount', '0', OverrideMode::Amount],
    'amount 0.0000' => ['amount', '0.0000', OverrideMode::Amount],
    'percent 0' => ['percent', '0', OverrideMode::Percent],
    'percent 0.0' => ['percent', '0.0', OverrideMode::Percent],
]);

it('accepts a percent of exactly 100 and refuses 100.0001 as out of range and 1000 as invalid (AC-38)', function () {
    expect(soiRefusal(soiWith(['percent' => '100'])))->toBeNull()
        ->and(soiRefusal(soiWith(['percent' => '100.0001'])))->toBe(['percent_out_of_range', 'percent'])
        ->and(soiRefusal(soiWith(['percent' => '1000'])))->toBe(['invalid_percent', 'percent']);
});

it('refuses every malformed amount spelling as invalid_amount (AC-38)', function (mixed $value) {
    expect(soiRefusal(soiWith(['amount' => $value])))->toBe(['invalid_amount', 'amount']);
})->with([
    'integer' => [100],
    'float' => [1.5],
    'negative' => ['-1'],
    'exponent' => ['1e3'],
    'five decimals' => ['1.00001'],
    'null' => [null],
]);

it('refuses a clear that is not the boolean true as value_mismatch naming clear (AC-38)', function (mixed $value) {
    expect(soiRefusal(soiWith(['clear' => $value])))->toBe(['value_mismatch', 'clear']);
})->with(['string true' => ['true'], 'one' => [1], 'false' => [false], 'null' => [null]]);

it('refuses none of the three as value_mismatch naming amount (AC-38, R-2)', function () {
    expect(soiRefusal(soiWith([])))->toBe(['value_mismatch', 'amount']);
});

it('names the later field when two or three are present (AC-38, R-2 / D-53)', function (array $values, string $field) {
    expect(soiRefusal(soiWith($values)))->toBe(['value_mismatch', $field]);
})->with([
    'amount and percent' => [['amount' => '1', 'percent' => '1'], 'percent'],
    'amount and clear' => [['amount' => '1', 'clear' => true], 'clear'],
    'percent and clear' => [['percent' => '1', 'clear' => true], 'clear'],
    'all three' => [['amount' => '1', 'percent' => '1', 'clear' => true], 'clear'],
]);

it('R-2 (AC-38): judges the value shapes before the mismatch rules, so a malformed amount beside a percent is invalid_amount', function () {
    expect(soiRefusal(soiWith(['amount' => 'abc', 'percent' => '5'])))->toBe(['invalid_amount', 'amount'])
        ->and(soiRefusal(soiWith(['amount' => '5', 'percent' => 'abc'])))->toBe(['invalid_percent', 'percent'])
        ->and(soiRefusal(soiWith(['amount' => '5', 'clear' => 'yes'])))->toBe(['value_mismatch', 'clear'])
        ->and(soiRefusal(soiWith(['percent' => '5', 'amount' => null])))->toBe(['invalid_amount', 'amount']);
});

it('refuses a self change whichever side is in lower case, naming employee_id (AC-28)', function () {
    $id = '01HZZZZZZZZZZZZZZZZZZZZZZ2';

    expect(soiRefusal(soiBody(), $id))->toBe(['self_change_not_allowed', 'employee_id'])
        ->and(soiRefusal(soiBody(['employee_id' => strtolower($id)]), $id))->toBe(['self_change_not_allowed', 'employee_id'])
        ->and(soiRefusal(soiBody(), strtolower($id)))->toBe(['self_change_not_allowed', 'employee_id']);
});

it('refuses a 201-character reason and a control character as validation (AC-37)', function () {
    expect(soiRefusal(soiBody(['reason' => str_repeat('a', 200)])))->toBeNull()
        ->and(soiRefusal(soiBody(['reason' => str_repeat('a', 201)])))->toBe(['validation', 'reason'])
        ->and(soiRefusal(soiBody(['reason' => "bad\x07"])))->toBe(['validation', 'reason']);
});

it('reports the first violated check of each adjacent pair (AC-40 pure part)', function (array $overrides, array $expected) {
    $worst = [
        'override_id' => 'bad', 'employee_id' => 'bad', 'component_id' => 'bad', 'effective_from' => 'bad',
        'amount' => 'bad', 'reason' => str_repeat('a', 201),
    ];

    expect(soiRefusal(array_merge($worst, $overrides), '01HZZZZZZZZZZZZZZZZZZZZZZ2'))->toBe($expected);
})->with([
    'unknown key before override_id' => [['bogus' => 1], ['unknown_field', 'bogus']],
    'override_id before employee_id' => [[], ['validation', 'override_id']],
    'employee_id before component_id' => [['override_id' => '01HZZZZZZZZZZZZZZZZZZZZZZ1'], ['validation', 'employee_id']],
    'component_id before effective_from' => [['override_id' => '01HZZZZZZZZZZZZZZZZZZZZZZ1', 'employee_id' => '01HZZZZZZZZZZZZZZZZZZZZZZ2'], ['validation', 'component_id']],
    'effective_from before the value' => [['override_id' => '01HZZZZZZZZZZZZZZZZZZZZZZ1', 'employee_id' => '01HZZZZZZZZZZZZZZZZZZZZZZ2', 'component_id' => '01HZZZZZZZZZZZZZZZZZZZZZZ4'], ['invalid_date', 'effective_from']],
    'value before reason' => [['override_id' => '01HZZZZZZZZZZZZZZZZZZZZZZ1', 'employee_id' => '01HZZZZZZZZZZZZZZZZZZZZZZ2', 'component_id' => '01HZZZZZZZZZZZZZZZZZZZZZZ4', 'effective_from' => '2027-01-01'], ['invalid_amount', 'amount']],
    'reason before self change' => [['override_id' => '01HZZZZZZZZZZZZZZZZZZZZZZ1', 'employee_id' => '01HZZZZZZZZZZZZZZZZZZZZZZ2', 'component_id' => '01HZZZZZZZZZZZZZZZZZZZZZZ4', 'effective_from' => '2027-01-01', 'amount' => '1'], ['validation', 'reason']],
]);
