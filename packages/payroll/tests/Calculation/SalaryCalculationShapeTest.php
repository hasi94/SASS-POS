<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Calculation;

use Flexipos\Payroll\Calculation\CalculationInput;
use Flexipos\Payroll\Calculation\CalculationLine;
use Flexipos\Payroll\Calculation\LineSource;
use Flexipos\Payroll\Calculation\SalaryCalculator;
use Flexipos\Payroll\Components\CalculationMethod;
use Flexipos\Payroll\Components\ComponentKind;
use Flexipos\Payroll\Salaries\PayFrequency;

/*
|--------------------------------------------------------------------------
| T-048 step C2 - the result shape, the contract the later payroll tasks read
| (AC-52, AC-86). Pinned in both directions: a field added or removed is red.
|--------------------------------------------------------------------------
*/

/**
 * @return array<string, mixed>
 */
function shapeResult(int $places): array
{
    $lines = [
        new CalculationLine(str_pad('T', 26, '0'), 'T', 'Transport', ComponentKind::Earning, CalculationMethod::Fixed, true, LineSource::Structure, '10000.00', null),
        new CalculationLine(str_pad('B', 26, '0'), 'B', 'Bonus', ComponentKind::Earning, CalculationMethod::PercentOfBasic, false, LineSource::Employee, null, '12.5'),
        new CalculationLine(str_pad('E', 26, '0'), 'E', 'EPF', ComponentKind::Deduction, CalculationMethod::PercentOfGross, false, LineSource::Override, null, '8'),
    ];

    return (new SalaryCalculator)->calculate(
        new CalculationInput('EMP', '2026-12-31', 'ASG', null, PayFrequency::Weekly, '100000.00', $places, $lines),
    )->toArray();
}

/**
 * Every leaf of an array, with its path.
 *
 * @param  array<array-key, mixed>  $value
 * @return array<string, mixed>
 */
function shapeLeaves(array $value, string $path = ''): array
{
    $leaves = [];

    foreach ($value as $key => $item) {
        $at = $path === '' ? (string) $key : $path.'.'.$key;

        if (is_array($item)) {
            $leaves += shapeLeaves($item, $at);
        } else {
            $leaves[$at] = $item;
        }
    }

    return $leaves;
}

it('has exactly these result fields, in this order (AC-52)', function () {
    expect(array_keys(shapeResult(2)))->toBe([
        'employee_id', 'date', 'assignment_id', 'structure_id', 'pay_frequency', 'rounding_places', 'basic',
        'earnings_total', 'gross', 'taxable_gross', 'deductions_total', 'net', 'net_negative', 'lines',
    ]);
});

it('has exactly these line fields, in this order (AC-52)', function () {
    $lines = shapeResult(2)['lines'];

    expect($lines)->not->toBe([]);

    foreach ($lines as $line) {
        expect(array_keys($line))->toBe([
            'component_id', 'code', 'name', 'kind', 'calculation', 'is_taxable', 'source', 'percent', 'base_amount', 'amount',
        ]);
    }
});

it('names no payslip, ledger or period field and no reason (AC-52, AC-88)', function () {
    $result = shapeResult(2);
    $names = [...array_keys($result), ...array_keys($result['lines'][0])];

    foreach (['account_id', 'payslip', 'payslip_id', 'period', 'payroll_period_id', 'reason', 'journal_entry_id'] as $forbidden) {
        expect($names)->not->toContain($forbidden);
    }
});

it('gives every money field exactly four decimals whatever the places are (AC-52)', function (int $places) {
    $result = shapeResult($places);
    $pattern = '/\A-?(0|[1-9][0-9]{0,13})\.[0-9]{4}\z/';

    foreach (['basic', 'earnings_total', 'gross', 'taxable_gross', 'deductions_total', 'net'] as $field) {
        expect(preg_match($pattern, $result[$field]))->toBe(1, $field.' at '.$places);
    }

    foreach ($result['lines'] as $line) {
        expect(preg_match($pattern, $line['amount']))->toBe(1);

        if ($line['percent'] !== null) {
            expect(preg_match($pattern, $line['percent']))->toBe(1)
                ->and(preg_match($pattern, (string) $line['base_amount']))->toBe(1);
        }
    }
})->with([[0], [2], [4]]);

it('types rounding_places as an int, net_negative as a bool and nothing as a float (AC-52)', function () {
    $result = shapeResult(2);

    expect($result['rounding_places'])->toBeInt()
        ->and($result['net_negative'])->toBeBool()
        ->and($result['structure_id'])->toBeNull()
        ->and($result['pay_frequency'])->toBe('weekly');

    foreach (shapeLeaves($result) as $path => $leaf) {
        expect(is_float($leaf))->toBeFalse($path);
    }

    // Anti-vacuity: the walk reached every field and the lines.
    expect(count(shapeLeaves($result)))->toBeGreaterThan(30);
});

it('orders the lines earnings first then deductions, each by code (AC-52)', function () {
    expect(array_column(shapeResult(2)['lines'], 'code'))->toBe(['B', 'T', 'E']);
});
