<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Salaries;

use Flexipos\Payroll\Exceptions\PayrollRefused;
use Flexipos\Payroll\Salaries\PayFrequency;
use Flexipos\Payroll\Salaries\SalaryAssignmentInput;
use Flexipos\Payroll\Support\Money;

/*
|--------------------------------------------------------------------------
| T-050 step I3 - SalaryAssignmentInput (T-048 AC-25, AC-26, AC-27 pure half,
| AC-28 self half, AC-71; plan Ruling 5 step 2). Pure: no database.
|--------------------------------------------------------------------------
*/

/**
 * A body that passes every pure check, with overrides.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function saiBody(array $overrides = []): array
{
    return array_merge([
        'assignment_id' => '01HZZZZZZZZZZZZZZZZZZZZZZ1',
        'employee_id' => '01HZZZZZZZZZZZZZZZZZZZZZZ2',
        'effective_from' => '2026-07-01',
        'salary_structure_id' => null,
        'basic_salary' => '1000.5',
        'pay_frequency' => 'monthly',
        'reason' => null,
    ], $overrides);
}

/**
 * What parsing a body refuses with, as `[reason, field]`, or null.
 *
 * @param  array<string, mixed>  $body
 * @return array{string, ?string}|null
 */
function saiRefusal(array $body, string $actor = '01HZZZZZZZZZZZZZZZZZZZZZZ3'): ?array
{
    try {
        SalaryAssignmentInput::parse($body, $actor);
    } catch (PayrollRefused $e) {
        return [$e->reason->value, $e->field];
    }

    return null;
}

it('parses a full body into an exact draft (AC-26)', function () {
    $draft = SalaryAssignmentInput::parse(saiBody(['salary_structure_id' => '01hzzzzzzzzzzzzzzzzzzzzzz4', 'reason' => '  raise  ']), '01HZZZZZZZZZZZZZZZZZZZZZZ3');

    expect($draft->assignmentId)->toBe('01HZZZZZZZZZZZZZZZZZZZZZZ1')
        ->and($draft->employeeId)->toBe('01HZZZZZZZZZZZZZZZZZZZZZZ2')
        ->and($draft->effectiveFrom)->toBe('2026-07-01')
        ->and($draft->structureId)->toBe('01HZZZZZZZZZZZZZZZZZZZZZZ4')
        ->and(Money::format($draft->basicSalary))->toBe('1000.5000')
        ->and($draft->payFrequency)->toBe(PayFrequency::Monthly)
        ->and($draft->reason)->toBe('raise');
});

it('accepts an absent-valued structure as null and a blank reason as null (AC-26)', function () {
    $draft = SalaryAssignmentInput::parse(saiBody(['reason' => '   ']), '01HZZZZZZZZZZZZZZZZZZZZZZ3');

    expect($draft->structureId)->toBeNull()
        ->and($draft->reason)->toBeNull();
});

it('names every forbidden key together in one unknown_field (AC-25)', function () {
    $forbidden = ['effective_to', 'status', 'revision', 'components', 'allowances', 'deductions', 'currency', 'net', 'gross', 'id', 'created_by', 'created_at'];

    try {
        SalaryAssignmentInput::parse(saiBody(array_fill_keys($forbidden, 'x')), '01HZZZZZZZZZZZZZZZZZZZZZZ3');
        $caught = null;
    } catch (PayrollRefused $e) {
        $caught = $e;
    }

    expect($caught)->not->toBeNull()
        ->and($caught?->reason->value)->toBe('unknown_field')
        ->and($caught?->field)->toBe('effective_to');

    foreach ($forbidden as $key) {
        expect($caught?->getMessage())->toContain($key);
    }
});

it('refuses a missing or malformed structure id as validation, but accepts null (AC-26)', function (array $overrides, ?array $expected) {
    $body = saiBody($overrides);

    if ($overrides === ['salary_structure_id' => '__absent__']) {
        unset($body['salary_structure_id']);
    }

    expect(saiRefusal($body))->toBe($expected);
})->with([
    'absent' => [['salary_structure_id' => '__absent__'], ['validation', 'salary_structure_id']],
    'null' => [['salary_structure_id' => null], null],
    'malformed' => [['salary_structure_id' => 'nope'], ['validation', 'salary_structure_id']],
    'integer' => [['salary_structure_id' => 5], ['validation', 'salary_structure_id']],
]);

it('refuses every malformed basic salary spelling as invalid_amount (AC-26, conventions)', function (mixed $value) {
    expect(saiRefusal(saiBody(['basic_salary' => $value])))->toBe(['invalid_amount', 'basic_salary']);
})->with([
    'integer' => [1000],
    'float' => [1000.5],
    'negative' => ['-1'],
    'exponent' => ['1e3'],
    'comma' => ['1,000'],
    'five decimals' => ['1.00001'],
    'leading space' => [' 1'],
    'empty' => [''],
    'null' => [null],
    'fifteen integer digits' => ['100000000000000'],
]);

it('refuses zero in every spelling as amount_not_positive (AC-26)', function (string $value) {
    expect(saiRefusal(saiBody(['basic_salary' => $value])))->toBe(['amount_not_positive', 'basic_salary']);
})->with(['0', '0.0', '0.0000']);

it('keeps 1000.5 as a value equal to 1000.5000 (AC-34)', function () {
    $draft = SalaryAssignmentInput::parse(saiBody(['basic_salary' => '1000.5']), '01HZZZZZZZZZZZZZZZZZZZZZZ3');

    expect($draft->basicSalary->compareTo('1000.5000'))->toBe(0);
});

it('accepts each of the five frequencies and refuses anything else as validation (AC-26)', function () {
    foreach (['monthly', 'biweekly', 'weekly', 'daily', 'hourly'] as $frequency) {
        expect(SalaryAssignmentInput::parse(saiBody(['pay_frequency' => $frequency]), '01HZZZZZZZZZZZZZZZZZZZZZZ3')->payFrequency->value)->toBe($frequency);
    }

    foreach (['Monthly', 'annual', null, 5, ''] as $bad) {
        expect(saiRefusal(saiBody(['pay_frequency' => $bad])))->toBe(['validation', 'pay_frequency']);
    }

    $body = saiBody();
    unset($body['pay_frequency']);

    expect(saiRefusal($body))->toBe(['validation', 'pay_frequency']);
});

it('accepts a 200-character reason, refuses 201 and a control character (AC-26)', function () {
    expect(saiRefusal(saiBody(['reason' => str_repeat('a', 200)])))->toBeNull()
        ->and(saiRefusal(saiBody(['reason' => str_repeat('a', 201)])))->toBe(['validation', 'reason'])
        ->and(saiRefusal(saiBody(['reason' => "bad\x07"])))->toBe(['validation', 'reason'])
        ->and(saiRefusal(saiBody(['reason' => 5])))->toBe(['validation', 'reason']);
});

it('refuses every conventions date spelling as invalid_date, absent included (AC-26)', function (mixed $value) {
    expect(saiRefusal(saiBody(['effective_from' => $value])))->toBe(['invalid_date', 'effective_from']);
})->with([
    'slashes' => ['2026/07/01'],
    'day first' => ['01-07-2026'],
    'not a day' => ['2026-02-30'],
    'before the floor' => ['1999-12-31'],
    'after the ceiling' => ['2100-01-01'],
    'with a time' => ['2026-07-01 00:00:00'],
    'trailing newline' => ["2026-07-01\n"],
    'integer' => [20260701],
    'null' => [null],
]);

it('refuses a missing effective_from as invalid_date', function () {
    $body = saiBody();
    unset($body['effective_from']);

    expect(saiRefusal($body))->toBe(['invalid_date', 'effective_from']);
});

it('refuses a self change whichever side is in lower case, naming employee_id (AC-28)', function () {
    $id = '01HZZZZZZZZZZZZZZZZZZZZZZ2';

    expect(saiRefusal(saiBody(['employee_id' => $id]), $id))->toBe(['self_change_not_allowed', 'employee_id'])
        ->and(saiRefusal(saiBody(['employee_id' => strtolower($id)]), $id))->toBe(['self_change_not_allowed', 'employee_id'])
        ->and(saiRefusal(saiBody(['employee_id' => $id]), strtolower($id)))->toBe(['self_change_not_allowed', 'employee_id']);
});

it('R-1 pairs (AC-27): the first violated check of each adjacent pair is the one reported', function (array $overrides, array $expected) {
    // Every check below the named one is also violated, so a later check reported would be a reordering.
    $worst = [
        'assignment_id' => 'bad', 'employee_id' => 'bad', 'effective_from' => 'bad', 'salary_structure_id' => 'bad',
        'basic_salary' => 'bad', 'pay_frequency' => 'bad', 'reason' => str_repeat('a', 201),
    ];

    $body = array_merge($worst, $overrides);

    expect(saiRefusal($body, '01HZZZZZZZZZZZZZZZZZZZZZZ2'))->toBe($expected);
})->with([
    'unknown key before assignment_id' => [['bogus' => 1], ['unknown_field', 'bogus']],
    'assignment_id before employee_id' => [[], ['validation', 'assignment_id']],
    'employee_id before effective_from' => [['assignment_id' => '01HZZZZZZZZZZZZZZZZZZZZZZ1'], ['validation', 'employee_id']],
    'effective_from before structure' => [['assignment_id' => '01HZZZZZZZZZZZZZZZZZZZZZZ1', 'employee_id' => '01HZZZZZZZZZZZZZZZZZZZZZZ2'], ['invalid_date', 'effective_from']],
    'structure before basic' => [['assignment_id' => '01HZZZZZZZZZZZZZZZZZZZZZZ1', 'employee_id' => '01HZZZZZZZZZZZZZZZZZZZZZZ2', 'effective_from' => '2026-07-01'], ['validation', 'salary_structure_id']],
    'basic before frequency' => [['assignment_id' => '01HZZZZZZZZZZZZZZZZZZZZZZ1', 'employee_id' => '01HZZZZZZZZZZZZZZZZZZZZZZ2', 'effective_from' => '2026-07-01', 'salary_structure_id' => null], ['invalid_amount', 'basic_salary']],
    'frequency before reason' => [['assignment_id' => '01HZZZZZZZZZZZZZZZZZZZZZZ1', 'employee_id' => '01HZZZZZZZZZZZZZZZZZZZZZZ2', 'effective_from' => '2026-07-01', 'salary_structure_id' => null, 'basic_salary' => '1'], ['validation', 'pay_frequency']],
    'reason before self change' => [['assignment_id' => '01HZZZZZZZZZZZZZZZZZZZZZZ1', 'employee_id' => '01HZZZZZZZZZZZZZZZZZZZZZZ2', 'effective_from' => '2026-07-01', 'salary_structure_id' => null, 'basic_salary' => '1', 'pay_frequency' => 'daily'], ['validation', 'reason']],
]);

it('reports the self change last, once every other check passes (AC-27)', function () {
    $id = '01HZZZZZZZZZZZZZZZZZZZZZZ2';

    expect(saiRefusal(saiBody(['employee_id' => $id]), $id))->toBe(['self_change_not_allowed', 'employee_id']);
});
