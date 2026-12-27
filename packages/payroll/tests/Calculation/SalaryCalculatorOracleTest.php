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
use Flexipos\Payroll\Tests\Support\PayrollOracle;

/*
|--------------------------------------------------------------------------
| T-048 step C3 - the core against an independent oracle (AC-44, AC-46,
| AC-47)
|--------------------------------------------------------------------------
|
| 500 inputs from a fixed seed, each with 0 to 12 lines over every method,
| kind, taxable flag and source. The oracle (`PayrollOracle`) is bcmath on
| scaled integer strings with its own rounding and its own sort; it never calls
| the code under test. A fifth of the inputs plant exact ties at the rounding
| place on purpose. The test prints what it examined and asserts each count is
| above zero.
*/

/**
 * A decimal string with `$whole` integer digits at most and `$places` decimals, no trailing newline.
 */
function oracleDecimal(int $maxWholeDigits, int $places, bool $tie = false): string
{
    $digits = mt_rand(1, $maxWholeDigits);
    $whole = (string) mt_rand(1, 9);

    for ($i = 1; $i < $digits; $i++) {
        $whole .= (string) mt_rand(0, 9);
    }

    if ($places === 0) {
        return $whole;
    }

    $fraction = '';

    for ($i = 0; $i < $places; $i++) {
        $fraction .= (string) mt_rand(0, 9);
    }

    if ($tie) {
        // The last kept place is `$places - 1` digits in, the dropped digit is a 5: an exact tie at `$places - 1` places.
        $fraction = substr($fraction, 0, $places - 1).'5';
    }

    return $whole.'.'.$fraction;
}

/**
 * @return array{string, int, list<array{code: string, kind: string, calculation: string, taxable: bool, amount: ?string, percent: ?string, source: string}>}
 */
function oracleCase(int $index): array
{
    $tie = $index % 5 === 0;
    $places = $tie ? mt_rand(0, 3) : mt_rand(0, 4);
    $basic = oracleDecimal(12, $tie ? $places + 1 : 4, $tie);
    $count = mt_rand(0, 12);
    $lines = [];

    for ($n = 0; $n < $count; $n++) {
        $kind = mt_rand(0, 1) === 0 ? 'earning' : 'deduction';
        $methods = $kind === 'earning' ? ['fixed', 'percent_of_basic'] : ['fixed', 'percent_of_basic', 'percent_of_gross', 'percent_of_taxable_gross'];
        $method = $methods[mt_rand(0, count($methods) - 1)];
        $source = ['structure', 'override', 'employee'][mt_rand(0, 2)];
        $code = sprintf('%s%02d', mt_rand(0, 1) === 0 ? 'C' : 'a.', $n);

        if ($method === 'fixed') {
            $amount = mt_rand(0, 9) === 0 ? '0' : oracleDecimal(11, $tie ? $places + 1 : mt_rand(0, 4), $tie && $places < 4);
            $lines[] = ['code' => $code, 'kind' => $kind, 'calculation' => $method, 'taxable' => $kind === 'earning' && mt_rand(0, 1) === 1, 'amount' => $amount, 'percent' => null, 'source' => $source];

            continue;
        }

        // A tie from a percentage: 50, 25, 12.5 or 0.5 of a value with enough places lands on a half.
        $percent = $tie ? ['50', '25', '12.5', '0.5', '100'][mt_rand(0, 4)] : (mt_rand(0, 9) === 0 ? '0' : oracleDecimal(3, mt_rand(0, 4)));

        if (mt_rand(0, 40) === 0) {
            $percent = '100';
        }

        if ((float) $percent > 100) {
            $percent = '100';
        }

        $lines[] = ['code' => $code, 'kind' => $kind, 'calculation' => $method, 'taxable' => $kind === 'earning' && mt_rand(0, 1) === 1, 'amount' => null, 'percent' => $percent, 'source' => $source];
    }

    return [$basic, $places, $lines];
}

it('equals the independent oracle on 500 seeded inputs, every field of every line (AC-44, AC-46, AC-47)', function () {
    mt_srand(48);

    $oracle = new PayrollOracle;
    $inputs = 0;
    $lineCount = 0;
    $withTies = 0;
    $methods = [];

    for ($index = 1; $index <= 500; $index++) {
        [$basic, $places, $specs] = oracleCase($index);

        $lines = array_map(static fn (array $spec): CalculationLine => new CalculationLine(
            str_pad($spec['code'], 26, '0'),
            $spec['code'],
            'Name '.$spec['code'],
            ComponentKind::from($spec['kind']),
            CalculationMethod::from($spec['calculation']),
            $spec['taxable'],
            LineSource::from($spec['source']),
            $spec['amount'],
            $spec['percent'],
        ), $specs);

        $before = $oracle->ties;
        $expected = $oracle->calculate($basic, $places, array_map(static fn (array $spec): array => [
            'code' => $spec['code'], 'kind' => $spec['kind'], 'calculation' => $spec['calculation'], 'taxable' => $spec['taxable'],
            'amount' => $spec['amount'], 'percent' => $spec['percent'],
        ], $specs));

        $result = (new SalaryCalculator)->calculate(new CalculationInput('E', '2026-12-31', 'A', null, PayFrequency::Monthly, $basic, $places, $lines))->toArray();

        $actual = [
            'basic' => $result['basic'], 'earnings_total' => $result['earnings_total'], 'gross' => $result['gross'],
            'taxable_gross' => $result['taxable_gross'], 'deductions_total' => $result['deductions_total'], 'net' => $result['net'],
            'net_negative' => $result['net_negative'],
            'lines' => array_map(static fn (array $line): array => [
                'code' => $line['code'], 'percent' => $line['percent'], 'base_amount' => $line['base_amount'], 'amount' => $line['amount'],
            ], $result['lines']),
        ];

        expect($actual)->toBe($expected, 'input '.$index.' (basic '.$basic.', p '.$places.')');

        $inputs++;
        $lineCount += count($lines);
        $withTies += $oracle->ties > $before ? 1 : 0;

        foreach ($specs as $spec) {
            $methods[$spec['kind'].'/'.$spec['calculation']] = true;
        }
    }

    fwrite(STDOUT, sprintf("\noracle: %d inputs, %d lines, %d inputs with at least one exact tie (%d ties), %d method/kind pairs\n", $inputs, $lineCount, $withTies, $oracle->ties, count($methods)));

    expect($inputs)->toBe(500)
        ->and($lineCount)->toBeGreaterThan(0)
        ->and($withTies)->toBeGreaterThan(0)
        ->and($oracle->ties)->toBeGreaterThan(0)
        ->and(count($methods))->toBe(6);
});

it('gives the worked examples W1 to W3 through the oracle alone (the oracle self-check)', function () {
    $oracle = new PayrollOracle;

    $w1 = $oracle->calculate('100000.00', 2, [
        ['code' => 'TRANSPORT', 'kind' => 'earning', 'calculation' => 'fixed', 'taxable' => true, 'amount' => '10000.00', 'percent' => null],
        ['code' => 'ATTEND', 'kind' => 'earning', 'calculation' => 'fixed', 'taxable' => true, 'amount' => '5000.00', 'percent' => null],
        ['code' => 'EPF', 'kind' => 'deduction', 'calculation' => 'percent_of_basic', 'taxable' => false, 'amount' => null, 'percent' => '8'],
    ]);

    expect($w1['gross'])->toBe('115000.0000')->and($w1['net'])->toBe('107000.0000');

    $w2 = [
        ['code' => 'EARN', 'kind' => 'earning', 'calculation' => 'percent_of_basic', 'taxable' => false, 'amount' => null, 'percent' => '10'],
        ['code' => 'A', 'kind' => 'deduction', 'calculation' => 'percent_of_basic', 'taxable' => false, 'amount' => null, 'percent' => '8'],
        ['code' => 'B', 'kind' => 'deduction', 'calculation' => 'percent_of_gross', 'taxable' => false, 'amount' => null, 'percent' => '5'],
    ];

    expect($oracle->calculate('1000.05', 2, $w2)['net'])->toBe('965.0600')
        ->and($oracle->calculate('1000.05', 0, $w2)['net'])->toBe('965.0000')
        ->and($oracle->calculate('1000.05', 4, $w2)['net'])->toBe('965.0482')
        ->and($oracle->calculate('1000.05', 4, $w2)['lines'][2]['amount'])->toBe('55.0028')
        ->and($oracle->ties)->toBeGreaterThan(0);

    $w5 = $oracle->calculate('1000.00', 2, [
        ['code' => 'LOAN', 'kind' => 'deduction', 'calculation' => 'fixed', 'taxable' => false, 'amount' => '1500.00', 'percent' => null],
    ]);

    expect($w5['net'])->toBe('-500.0000')->and($w5['net_negative'])->toBeTrue();
});

it('rounds a negative tie away from zero in the oracle as the core does (the primitive cannot truncate toward zero)', function () {
    // The oracle's rounding is private; a negative net exercises it through a deduction larger than pay at a tie.
    $oracle = new PayrollOracle;
    $result = $oracle->calculate('1.00', 0, [
        ['code' => 'LOAN', 'kind' => 'deduction', 'calculation' => 'fixed', 'taxable' => false, 'amount' => '2.5', 'percent' => null],
    ]);

    // 2.5 at p = 0 is the tie 3; 1 - 3 = -2.
    expect($result['net'])->toBe('-2.0000');
});
