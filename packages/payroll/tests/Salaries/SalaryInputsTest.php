<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Salaries;

use Flexipos\Payroll\Calculation\CalculationInput;
use Flexipos\Payroll\Calculation\CalculationLine;
use Flexipos\Payroll\Calculation\SalaryCalculator;
use Flexipos\Payroll\Salaries\SalaryInputs;

/*
|--------------------------------------------------------------------------
| T-050 step I4 - SalaryInputs (T-048 AC-45, AC-48 stored half, AC-54
| resolution; plan Ruling 9). Pure: no database, no container.
|--------------------------------------------------------------------------
|
| Rows are handed over as the drivers hand them back, including the stand-in's
| integers and floats, and leave as four-decimal strings. Nothing multiplies a
| percentage here: that arithmetic lives in the calculation package folder only.
*/

const SIN_EMPLOYEE = '01HZZZZZZZZZZZZZZZZZZZZZZ2';
const SIN_ASSIGNMENT = '01HZZZZZZZZZZZZZZZZZZZZZZ5';
const SIN_STRUCTURE = '01HZZZZZZZZZZZZZZZZZZZZZZ6';

/**
 * The assignment row as the in-force read returns it.
 *
 * @param  array<string, mixed>  $overrides
 */
function sinAssignment(array $overrides = []): object
{
    return (object) array_merge([
        'id' => SIN_ASSIGNMENT, 'employee_id' => SIN_EMPLOYEE, 'salary_structure_id' => SIN_STRUCTURE,
        'basic_salary' => '100000.0000', 'pay_frequency' => 'monthly',
    ], $overrides);
}

/**
 * A component's columns joined onto a structure line or an override row.
 *
 * @param  array<string, mixed>  $overrides
 */
function sinRow(string $code, string|int|float|null $amount, string|int|float|null $percent, array $overrides = []): object
{
    return (object) array_merge([
        'component_id' => str_pad($code, 26, '0'), 'code' => $code, 'name' => 'Name '.$code, 'kind' => 'earning',
        'calculation' => 'fixed', 'is_taxable' => 1, 'is_active' => 1, 'amount' => $amount, 'percent' => $percent,
    ], $overrides);
}

/**
 * @param  list<object>  $structure
 * @param  list<object>  $overrides
 * @return array<string, CalculationLine>
 */
function sinLines(array $structure, array $overrides): array
{
    $input = SalaryInputs::build(sinAssignment(), $structure, $overrides, 2, '2027-03-01');
    $byCode = [];

    foreach ($input->lines as $line) {
        $byCode[$line->code] = $line;
    }

    return $byCode;
}

it('passes the assignment through: ids, frequency, the basic as four decimals, the places and the date', function () {
    $input = SalaryInputs::build(sinAssignment(['basic_salary' => 100000]), [], [], 3, '2027-03-01');

    expect($input)->toBeInstanceOf(CalculationInput::class)
        ->and($input->employeeId)->toBe(SIN_EMPLOYEE)
        ->and($input->date)->toBe('2027-03-01')
        ->and($input->assignmentId)->toBe(SIN_ASSIGNMENT)
        ->and($input->structureId)->toBe(SIN_STRUCTURE)
        ->and($input->payFrequency->value)->toBe('monthly')
        ->and($input->basicSalary)->toBe('100000.0000')
        ->and($input->roundingPlaces)->toBe(3)
        ->and($input->lines)->toBe([]);
});

it('gives a structure line the source structure and its stored value (AC-45)', function () {
    $lines = sinLines([sinRow('TRANSPORT', '10000.0000', null)], []);

    expect($lines)->toHaveCount(1)
        ->and($lines['TRANSPORT']->source->value)->toBe('structure')
        ->and($lines['TRANSPORT']->amount)->toBe('10000.0000')
        ->and($lines['TRANSPORT']->percent)->toBeNull();
});

it('an amount override replaces the structure value and never adds to it (AC-45)', function () {
    $lines = sinLines([sinRow('TRANSPORT', '10000.0000', null)], [sinRow('TRANSPORT', '12000.0000', null)]);

    expect($lines)->toHaveCount(1)
        ->and($lines['TRANSPORT']->source->value)->toBe('override')
        ->and($lines['TRANSPORT']->amount)->toBe('12000.0000');
});

it('replaces a percentage line by a percentage override', function () {
    $epf = ['kind' => 'deduction', 'calculation' => 'percent_of_basic', 'is_taxable' => 0];
    $lines = sinLines([sinRow('EPF', null, '8.0000', $epf)], [sinRow('EPF', null, '9.5000', $epf)]);

    expect($lines['EPF']->source->value)->toBe('override')
        ->and($lines['EPF']->percent)->toBe('9.5000')
        ->and($lines['EPF']->amount)->toBeNull();
});

it('adds an override of a component the structure lacks, source employee (AC-45)', function () {
    $lines = sinLines([sinRow('TRANSPORT', '10000.0000', null)], [sinRow('PERSONAL', '2500.0000', null)]);

    expect($lines)->toHaveCount(2)
        ->and($lines['PERSONAL']->source->value)->toBe('employee')
        ->and($lines['PERSONAL']->amount)->toBe('2500.0000')
        ->and($lines['TRANSPORT']->source->value)->toBe('structure');
});

it('a clear keeps the structure value, and leaves a component the structure lacks absent (AC-45)', function () {
    $lines = sinLines([sinRow('TRANSPORT', '10000.0000', null)], [sinRow('TRANSPORT', null, null), sinRow('PERSONAL', null, null)]);

    expect(array_keys($lines))->toBe(['TRANSPORT'])
        ->and($lines['TRANSPORT']->source->value)->toBe('structure')
        ->and($lines['TRANSPORT']->amount)->toBe('10000.0000');
});

it('a zero override is a present line of 0.0000, never a clear (AC-48)', function () {
    $lines = sinLines([sinRow('TRANSPORT', '10000.0000', null)], [sinRow('TRANSPORT', '0.0000', null)]);

    expect($lines)->toHaveCount(1)
        ->and($lines['TRANSPORT']->source->value)->toBe('override')
        ->and($lines['TRANSPORT']->amount)->toBe('0.0000');
});

it('takes kind, calculation, taxable flag and name from the component row, even when the override row is present (AC-45)', function () {
    $structure = sinRow('MEAL', '3000.0000', null, ['name' => 'Meal (structure join)', 'is_taxable' => 0]);
    $override = sinRow('MEAL', '3500.0000', null, ['name' => 'Meal (override join)', 'is_taxable' => 0]);

    $line = sinLines([$structure], [$override])['MEAL'];

    expect($line->name)->toBe('Meal (override join)')
        ->and($line->isTaxable)->toBeFalse()
        ->and($line->kind->value)->toBe('earning')
        ->and($line->calculation->value)->toBe('fixed');
});

it('uses an inactive component like an active one (AC-45 (5))', function () {
    $lines = sinLines([sinRow('OLD', '100.0000', null, ['is_active' => 0])], [sinRow('NEWER', '50.0000', null, ['is_active' => 0])]);

    expect(array_keys($lines))->toBe(['OLD', 'NEWER'])
        ->and($lines['OLD']->amount)->toBe('100.0000')
        ->and($lines['NEWER']->amount)->toBe('50.0000');
});

it('formats the stand-in shapes of a stored number as four-decimal strings (int, float and string)', function () {
    $lines = sinLines(
        [sinRow('A', 100000, null), sinRow('B', 1000.05, null), sinRow('C', '77.7777', null)],
        [],
    );

    expect($lines['A']->amount)->toBe('100000.0000')
        ->and($lines['B']->amount)->toBe('1000.0500')
        ->and($lines['C']->amount)->toBe('77.7777');

    $percent = sinLines([sinRow('P', null, 8, ['kind' => 'deduction', 'calculation' => 'percent_of_basic', 'is_taxable' => 0])], []);

    expect($percent['P']->percent)->toBe('8.0000');
});

it('W1 (AC-49): the built input, fed to the real core, gives the worked example', function () {
    $input = SalaryInputs::build(
        sinAssignment(),
        [
            sinRow('TRANSPORT', '10000.0000', null),
            sinRow('ATTENDANCE', '5000.0000', null),
            sinRow('EPF', null, '8.0000', ['kind' => 'deduction', 'calculation' => 'percent_of_basic', 'is_taxable' => 0]),
        ],
        [],
        2,
        '2026-06-01',
    );

    $result = (new SalaryCalculator)->calculate($input)->toArray();

    expect($result['basic'])->toBe('100000.0000')
        ->and($result['earnings_total'])->toBe('15000.0000')
        ->and($result['gross'])->toBe('115000.0000')
        ->and($result['taxable_gross'])->toBe('115000.0000')
        ->and($result['deductions_total'])->toBe('8000.0000')
        ->and($result['net'])->toBe('107000.0000')
        ->and($result['net_negative'])->toBeFalse();
});

it('W4 (AC-54): the per-date resolution of the worked example gives the stated lines and gross', function () {
    $transport = static fn (string $amount) => sinRow('TRANSPORT', $amount, null);
    $personal = sinRow('PERSONAL', '2500.0000', null);
    $structure = [$transport('10000.0000')];

    $calculate = static fn (array $overrides): array => (new SalaryCalculator)->calculate(
        SalaryInputs::build(sinAssignment(), $structure, $overrides, 2, '2027-01-01'),
    )->toArray();

    $before = $calculate([]);
    $corrected = $calculate([$transport('11500.0000')]);
    $withPersonal = $calculate([$transport('11500.0000'), $personal]);
    $cleared = $calculate([sinRow('TRANSPORT', null, null), $personal]);

    $amountOf = static fn (array $result, string $code): ?array => array_values(array_filter($result['lines'], static fn (array $line): bool => $line['code'] === $code))[0] ?? null;

    expect($amountOf($before, 'TRANSPORT')['amount'])->toBe('10000.0000')
        ->and($amountOf($before, 'TRANSPORT')['source'])->toBe('structure')
        ->and($amountOf($before, 'PERSONAL'))->toBeNull()
        ->and($amountOf($corrected, 'TRANSPORT')['amount'])->toBe('11500.0000')
        ->and($amountOf($corrected, 'TRANSPORT')['source'])->toBe('override')
        ->and($withPersonal['gross'])->toBe('114000.0000')
        ->and($amountOf($withPersonal, 'PERSONAL')['source'])->toBe('employee')
        ->and($amountOf($cleared, 'TRANSPORT')['amount'])->toBe('10000.0000')
        ->and($amountOf($cleared, 'TRANSPORT')['source'])->toBe('structure')
        ->and($amountOf($cleared, 'PERSONAL')['amount'])->toBe('2500.0000');
});
