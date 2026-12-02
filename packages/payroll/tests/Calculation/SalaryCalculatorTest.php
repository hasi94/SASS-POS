<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Calculation;

use Flexipos\Payroll\Calculation\CalculationInput;
use Flexipos\Payroll\Calculation\CalculationLine;
use Flexipos\Payroll\Calculation\LineSource;
use Flexipos\Payroll\Calculation\SalaryCalculator;
use Flexipos\Payroll\Components\CalculationMethod;
use Flexipos\Payroll\Components\ComponentKind;
use Flexipos\Payroll\Exceptions\PayrollRefusal;
use Flexipos\Payroll\Exceptions\PayrollRefused;
use Flexipos\Payroll\Salaries\PayFrequency;
use InvalidArgumentException;
use PHPUnit\Framework\SkippedWithMessageException;

/*
|--------------------------------------------------------------------------
| T-048 step C2 - the pure calculation (AC-44, AC-46 to AC-52, AC-55, AC-56,
| AC-78 core half), the worked examples W1 to W8 of the plan.
|--------------------------------------------------------------------------
|
| Every example is compared as a whole `toArray()` result. Pure: no database,
| no container, no clock.
*/

/**
 * One line the core is given. Ids are the code padded to 26 characters.
 */
function scLine(string $code, string $kind, string $calculation, bool $taxable, ?string $amount = null, ?string $percent = null, string $source = 'structure'): CalculationLine
{
    return new CalculationLine(
        str_pad($code, 26, '0'),
        $code,
        'Name '.$code,
        ComponentKind::from($kind),
        CalculationMethod::from($calculation),
        $taxable,
        LineSource::from($source),
        $amount,
        $percent,
    );
}

/**
 * @param  list<CalculationLine>  $lines
 */
function scInput(string $basic, int $places, array $lines): CalculationInput
{
    return new CalculationInput('EMP00000000000000000000AA', '2026-12-31', 'ASG00000000000000000000AA', 'STR00000000000000000000AA', PayFrequency::Monthly, $basic, $places, $lines);
}

/**
 * What a result must be, whole: the identity echoed, the money fields, and each line
 * given as [code, percent, base, amount] in the order it must come out.
 *
 * @param  array<string, string|bool>  $money
 * @param  list<array{0: string, 1: ?string, 2: ?string, 3: string}>  $expectedLines
 * @param  list<CalculationLine>  $inputLines
 * @return array<string, mixed>
 */
function scExpected(array $money, array $expectedLines, array $inputLines, int $places = 2): array
{
    $byCode = [];

    foreach ($inputLines as $line) {
        $byCode[$line->code] = $line;
    }

    $lines = [];

    foreach ($expectedLines as [$code, $percent, $base, $amount]) {
        $line = $byCode[$code];
        $lines[] = [
            'component_id' => $line->componentId,
            'code' => $code,
            'name' => 'Name '.$code,
            'kind' => $line->kind->value,
            'calculation' => $line->calculation->value,
            'is_taxable' => $line->isTaxable,
            'source' => $line->source->value,
            'percent' => $percent,
            'base_amount' => $base,
            'amount' => $amount,
        ];
    }

    return [
        'employee_id' => 'EMP00000000000000000000AA',
        'date' => '2026-12-31',
        'assignment_id' => 'ASG00000000000000000000AA',
        'structure_id' => 'STR00000000000000000000AA',
        'pay_frequency' => 'monthly',
        'rounding_places' => $places,
        'basic' => $money['basic'],
        'earnings_total' => $money['earnings_total'],
        'gross' => $money['gross'],
        'taxable_gross' => $money['taxable_gross'],
        'deductions_total' => $money['deductions_total'],
        'net' => $money['net'],
        'net_negative' => $money['net_negative'] ?? false,
        'lines' => $lines,
    ];
}

/**
 * The worked examples that succeed: name => [basic, places, input lines, money, expected lines].
 *
 * @return array<string, array{string, int, list<CalculationLine>, array<string, string|bool>, list<array{0: string, 1: ?string, 2: ?string, 3: string}>}>
 */
function scWorkedExamples(): array
{
    $w2 = [
        scLine('EARN', 'earning', 'percent_of_basic', false, null, '10'),
        scLine('A', 'deduction', 'percent_of_basic', false, null, '8'),
        scLine('B', 'deduction', 'percent_of_gross', false, null, '5'),
    ];
    $w3 = [
        scLine('TRANSPORT', 'earning', 'fixed', true, '10000.00'),
        scLine('MEAL', 'earning', 'fixed', false, '3000.00'),
        scLine('EPF', 'deduction', 'percent_of_basic', false, null, '8'),
        scLine('TAX', 'deduction', 'percent_of_taxable_gross', false, null, '6'),
    ];
    $w3c = [
        scLine('TRANSPORT', 'earning', 'fixed', true, '10000.00'),
        scLine('MEAL', 'earning', 'fixed', true, '3000.00'),
        scLine('EPF', 'deduction', 'percent_of_basic', false, null, '8'),
        scLine('TAX', 'deduction', 'percent_of_taxable_gross', false, null, '6'),
    ];

    return [
        'W1 (AC-49)' => ['100000.00', 2, [
            scLine('TRANSPORT', 'earning', 'fixed', true, '10000.00'),
            scLine('ATTEND', 'earning', 'fixed', true, '5000.00'),
            scLine('EPF', 'deduction', 'percent_of_basic', false, null, '8'),
        ], [
            'basic' => '100000.0000', 'earnings_total' => '15000.0000', 'gross' => '115000.0000', 'taxable_gross' => '115000.0000',
            'deductions_total' => '8000.0000', 'net' => '107000.0000',
        ], [
            ['ATTEND', null, null, '5000.0000'],
            ['TRANSPORT', null, null, '10000.0000'],
            ['EPF', '8.0000', '100000.0000', '8000.0000'],
        ]],
        'W2a (AC-50, p = 2)' => ['1000.05', 2, $w2, [
            'basic' => '1000.0500', 'earnings_total' => '100.0100', 'gross' => '1100.0600', 'taxable_gross' => '1000.0500',
            'deductions_total' => '135.0000', 'net' => '965.0600',
        ], [
            ['EARN', '10.0000', '1000.0500', '100.0100'],
            ['A', '8.0000', '1000.0500', '80.0000'],
            ['B', '5.0000', '1100.0600', '55.0000'],
        ]],
        'W2b (AC-50, p = 0)' => ['1000.05', 0, $w2, [
            'basic' => '1000.0000', 'earnings_total' => '100.0000', 'gross' => '1100.0000', 'taxable_gross' => '1000.0000',
            'deductions_total' => '135.0000', 'net' => '965.0000',
        ], [
            ['EARN', '10.0000', '1000.0000', '100.0000'],
            ['A', '8.0000', '1000.0000', '80.0000'],
            ['B', '5.0000', '1100.0000', '55.0000'],
        ]],
        'W2c (AC-50, p = 4)' => ['1000.05', 4, $w2, [
            'basic' => '1000.0500', 'earnings_total' => '100.0050', 'gross' => '1100.0550', 'taxable_gross' => '1000.0500',
            'deductions_total' => '135.0068', 'net' => '965.0482',
        ], [
            ['EARN', '10.0000', '1000.0500', '100.0050'],
            ['A', '8.0000', '1000.0500', '80.0040'],
            ['B', '5.0000', '1100.0550', '55.0028'],
        ]],
        'W3 (AC-51)' => ['100000.00', 2, $w3, [
            'basic' => '100000.0000', 'earnings_total' => '13000.0000', 'gross' => '113000.0000', 'taxable_gross' => '110000.0000',
            'deductions_total' => '14600.0000', 'net' => '98400.0000',
        ], [
            ['MEAL', null, null, '3000.0000'],
            ['TRANSPORT', null, null, '10000.0000'],
            ['EPF', '8.0000', '100000.0000', '8000.0000'],
            ['TAX', '6.0000', '110000.0000', '6600.0000'],
        ]],
        'W3c (AC-51 control: meal taxable)' => ['100000.00', 2, $w3c, [
            'basic' => '100000.0000', 'earnings_total' => '13000.0000', 'gross' => '113000.0000', 'taxable_gross' => '113000.0000',
            'deductions_total' => '14780.0000', 'net' => '98220.0000',
        ], [
            ['MEAL', null, null, '3000.0000'],
            ['TRANSPORT', null, null, '10000.0000'],
            ['EPF', '8.0000', '100000.0000', '8000.0000'],
            ['TAX', '6.0000', '113000.0000', '6780.0000'],
        ]],
        'W5 (AC-55, a deduction larger than pay)' => ['1000.00', 2, [
            scLine('LOAN', 'deduction', 'fixed', false, '1500.00'),
        ], [
            'basic' => '1000.0000', 'earnings_total' => '0.0000', 'gross' => '1000.0000', 'taxable_gross' => '1000.0000',
            'deductions_total' => '1500.0000', 'net' => '-500.0000', 'net_negative' => true,
        ], [
            ['LOAN', null, null, '1500.0000'],
        ]],
        'W5c (AC-55 control)' => ['1000.00', 2, [
            scLine('LOAN', 'deduction', 'fixed', false, '1000.00'),
        ], [
            'basic' => '1000.0000', 'earnings_total' => '0.0000', 'gross' => '1000.0000', 'taxable_gross' => '1000.0000',
            'deductions_total' => '1000.0000', 'net' => '0.0000',
        ], [
            ['LOAN', null, null, '1000.0000'],
        ]],
        'W6 (AC-56, fourteen digits, no digit lost)' => ['49999999999999.9999', 4, [
            scLine('DOUBLE', 'earning', 'percent_of_basic', false, null, '100'),
        ], [
            'basic' => '49999999999999.9999', 'earnings_total' => '49999999999999.9999', 'gross' => '99999999999999.9998',
            'taxable_gross' => '49999999999999.9999', 'deductions_total' => '0.0000', 'net' => '99999999999999.9998',
        ], [
            ['DOUBLE', '100.0000', '49999999999999.9999', '49999999999999.9999'],
        ]],
        'W6d (AC-56.a, the same basic at p = 4 with no lines)' => ['99999999999999.9999', 4, [], [
            'basic' => '99999999999999.9999', 'earnings_total' => '0.0000', 'gross' => '99999999999999.9999',
            'taxable_gross' => '99999999999999.9999', 'deductions_total' => '0.0000', 'net' => '99999999999999.9999',
        ], []],
        'W6e (AC-56.a control)' => ['99999999999999.0000', 2, [], [
            'basic' => '99999999999999.0000', 'earnings_total' => '0.0000', 'gross' => '99999999999999.0000',
            'taxable_gross' => '99999999999999.0000', 'deductions_total' => '0.0000', 'net' => '99999999999999.0000',
        ], []],
        'W7 (AC-48, a zero override is a visible waiver)' => ['1000.00', 2, [
            scLine('X', 'earning', 'fixed', true, '0', null, 'override'),
        ], [
            'basic' => '1000.0000', 'earnings_total' => '0.0000', 'gross' => '1000.0000', 'taxable_gross' => '1000.0000',
            'deductions_total' => '0.0000', 'net' => '1000.0000',
        ], [
            ['X', null, null, '0.0000'],
        ]],
    ];
}

it('gives the worked results, compared whole (AC-46 to AC-52, AC-55, AC-56)', function (string $basic, int $places, array $lines, array $money, array $expectedLines) {
    $result = (new SalaryCalculator)->calculate(scInput($basic, $places, $lines));

    expect($result->toArray())->toBe(scExpected($money, $expectedLines, $lines, $places));
})->with(scWorkedExamples());

it('refuses a figure of fifteen integer digits naming the first one too large, with no context and no figure (AC-56, AC-56.a)', function (string $basic, int $places, array $lines, string $field) {
    try {
        (new SalaryCalculator)->calculate(scInput($basic, $places, $lines));
        $refusal = null;
    } catch (PayrollRefused $e) {
        $refusal = $e;
    }

    expect($refusal?->reason)->toBe(PayrollRefusal::AmountTooLarge)
        ->and($refusal?->field)->toBe($field)
        ->and($refusal?->context)->toBe([])
        ->and($refusal?->getMessage())->toBe('A calculated figure is too large.');
})->with([
    'W6c: gross (earning and earnings_total fit)' => ['50000000000000.0000', 4, [scLine('DOUBLE', 'earning', 'percent_of_basic', false, null, '100')], 'gross'],
    'W6b: basic rounds up to fifteen digits at p = 2' => ['99999999999999.9999', 2, [], 'basic'],
    'a fixed earning of 10^14 names its line' => ['1.00', 2, [scLine('BIG', 'earning', 'fixed', false, '99999999999999.9999')], 'lines.0.amount'],
    'a deduction of 10^14 names its line after the earnings' => ['1.00', 2, [
        scLine('E1', 'earning', 'fixed', false, '5.00'),
        scLine('D1', 'deduction', 'fixed', false, '99999999999999.9999'),
    ], 'lines.1.amount'],
    'deductions_total over the limit' => ['1.00', 0, [
        scLine('D1', 'deduction', 'fixed', false, '99999999999999'),
        scLine('D2', 'deduction', 'fixed', false, '99999999999999'),
    ], 'deductions_total'],
    'earnings_total over the limit' => ['1.00', 0, [
        scLine('E1', 'earning', 'fixed', false, '99999999999999'),
        scLine('E2', 'earning', 'fixed', false, '99999999999999'),
    ], 'earnings_total'],
]);

it('gives identical results for the four lines of W3 in all 24 orders, earnings by code then deductions by code (W8, AC-44, AC-52)', function () {
    $lines = [
        scLine('TRANSPORT', 'earning', 'fixed', true, '10000.00'),
        scLine('MEAL', 'earning', 'fixed', false, '3000.00'),
        scLine('EPF', 'deduction', 'percent_of_basic', false, null, '8'),
        scLine('TAX', 'deduction', 'percent_of_taxable_gross', false, null, '6'),
    ];

    $permute = static function (array $items) use (&$permute): array {
        if (count($items) <= 1) {
            return [$items];
        }

        $all = [];

        foreach ($items as $index => $item) {
            $rest = $items;
            unset($rest[$index]);

            foreach ($permute(array_values($rest)) as $tail) {
                $all[] = [$item, ...$tail];
            }
        }

        return $all;
    };

    $orders = $permute($lines);
    $results = array_map(static fn (array $order): array => (new SalaryCalculator)->calculate(scInput('100000.00', 2, $order))->toArray(), $orders);

    expect($orders)->toHaveCount(24)
        ->and(count(array_unique(array_map('serialize', $results))))->toBe(1)
        ->and(array_column($results[0]['lines'], 'code'))->toBe(['MEAL', 'TRANSPORT', 'EPF', 'TAX']);
});

it('sorts by the byte order of the code, so A.1 precedes A1 and 10 precedes 9 (AC-52)', function () {
    $lines = [
        scLine('A1', 'earning', 'fixed', false, '1'),
        scLine('A.1', 'earning', 'fixed', false, '1'),
        scLine('9', 'earning', 'fixed', false, '1'),
        scLine('10', 'earning', 'fixed', false, '1'),
    ];

    $result = (new SalaryCalculator)->calculate(scInput('100', 2, $lines))->toArray();

    expect(array_column($result['lines'], 'code'))->toBe(['10', '9', 'A.1', 'A1']);
});

it('gives the same result for the same input twice (AC-44)', function () {
    $lines = [scLine('EPF', 'deduction', 'percent_of_basic', false, null, '8')];
    $calculator = new SalaryCalculator;

    expect($calculator->calculate(scInput('1234.56', 2, $lines))->toArray())->toBe($calculator->calculate(scInput('1234.56', 2, $lines))->toArray());
});

it('treats every input that breaks the core\'s rules as a programming error with a fixed message and no value (AC-44)', function (CalculationInput $input, string $message) {
    try {
        (new SalaryCalculator)->calculate($input);
        $caught = null;
    } catch (InvalidArgumentException $e) {
        $caught = $e;
    }

    expect($caught?->getMessage())->toBe($message);
})->with([
    'places 5' => [scInput('1', 5, []), 'The rounding places must be from 0 to 4.'],
    'places -1' => [scInput('1', -1, []), 'The rounding places must be from 0 to 4.'],
    'a basic salary that is not money' => [scInput('1e3', 2, []), 'The basic salary is not a money string.'],
    'a negative basic salary' => [scInput('-1', 2, []), 'The basic salary is not a money string.'],
    'a component twice' => [scInput('1', 2, [scLine('A', 'earning', 'fixed', false, '1'), scLine('A', 'earning', 'fixed', false, '2')]), 'A component is named twice.'],
    'a fixed line without an amount' => [scInput('1', 2, [scLine('A', 'earning', 'fixed', false)]), 'A fixed line takes an amount and no percent.'],
    'a fixed line with a percent' => [scInput('1', 2, [scLine('A', 'earning', 'fixed', false, '1', '5')]), 'A fixed line takes an amount and no percent.'],
    'a percent line with an amount' => [scInput('1', 2, [scLine('A', 'earning', 'percent_of_basic', false, '1', '5')]), 'A percentage line takes a percent and no amount.'],
    'a percent line without a percent' => [scInput('1', 2, [scLine('A', 'earning', 'percent_of_basic', false)]), 'A percentage line takes a percent and no amount.'],
    'an earning on a gross-based method' => [scInput('1', 2, [scLine('A', 'earning', 'percent_of_gross', false, null, '5')]), 'An earning cannot use a gross-based method.'],
    'a taxable deduction' => [scInput('1', 2, [scLine('A', 'deduction', 'fixed', true, '5')]), 'A deduction cannot be marked taxable.'],
    'an amount outside the grammar' => [scInput('1', 2, [scLine('A', 'earning', 'fixed', false, '-5')]), 'An amount is not a money string.'],
    'a percent above 100 (S-1)' => [scInput('1', 2, [scLine('A', 'earning', 'percent_of_basic', false, null, '100.0001')]), 'A percent is above 100.'],
    'a percent of 999.9999 (S-1)' => [scInput('1', 2, [scLine('A', 'deduction', 'percent_of_gross', false, null, '999.9999')]), 'A percent is above 100.'],
    'a percent outside the grammar' => [scInput('1', 2, [scLine('A', 'earning', 'percent_of_basic', false, null, '1000')]), 'A percent is not a percentage string.'],
]);

it('produces the same results under two timezones and two number locales (AC-78, core half)', function () {
    $examples = scWorkedExamples();
    $baseline = [];

    foreach ($examples as $name => [$basic, $places, $lines]) {
        $baseline[$name] = (new SalaryCalculator)->calculate(scInput($basic, $places, $lines))->toArray();
    }

    $timezone = date_default_timezone_get();
    $locale = setlocale(LC_NUMERIC, '0');
    $commaLocale = false;

    try {
        foreach (['Asia/Colombo', 'UTC'] as $zone) {
            date_default_timezone_set($zone);

            foreach (['C', 'comma'] as $variant) {
                if ($variant === 'C') {
                    setlocale(LC_NUMERIC, 'C');
                } else {
                    $commaLocale = setlocale(LC_NUMERIC, 'de_DE.UTF-8', 'de_DE', 'German_Germany.1252') !== false || $commaLocale;
                }

                foreach ($examples as $name => [$basic, $places, $lines]) {
                    expect((new SalaryCalculator)->calculate(scInput($basic, $places, $lines))->toArray())->toBe($baseline[$name], $zone.' '.$variant.' '.$name);
                }
            }
        }
    } finally {
        date_default_timezone_set($timezone);
        setlocale(LC_NUMERIC, $locale === false ? 'C' : $locale);
    }

    if (! $commaLocale) {
        throw new SkippedWithMessageException('NOT VERIFIED: no comma-decimal locale exists on this machine, so the locale half of AC-78 was not exercised.');
    }
});
