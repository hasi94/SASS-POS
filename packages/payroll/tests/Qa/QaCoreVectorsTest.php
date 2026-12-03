<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Qa;

use Brick\Math\BigDecimal;
use Flexipos\Payroll\Calculation\CalculationInput;
use Flexipos\Payroll\Calculation\CalculationLine;
use Flexipos\Payroll\Calculation\LineSource;
use Flexipos\Payroll\Calculation\Rounding;
use Flexipos\Payroll\Calculation\SalaryCalculator;
use Flexipos\Payroll\Components\CalculationMethod;
use Flexipos\Payroll\Components\ComponentKind;
use Flexipos\Payroll\Exceptions\PayrollRefusal;
use Flexipos\Payroll\Exceptions\PayrollRefused;
use Flexipos\Payroll\Salaries\PayFrequency;
use Flexipos\Payroll\Tests\Qa\Support\QaVectors;
use InvalidArgumentException;

/*
|--------------------------------------------------------------------------
| QA T-048 - the pure core against an oracle written in another language.
|--------------------------------------------------------------------------
|
| `fixtures/core-vectors.json` was produced by an independent script that uses
| exact rational arithmetic (Python `Fraction`) and its own half-away-from-zero
| rounding, written from the spec text (AC-46, AC-47, AC-52, AC-56.a) and not
| from the PHP. The developer's oracle is a second, PHP, scaled-integer
| implementation; this is a third, so a shared misreading of the spec would have
| to be made three times. Each vector holds the input, and either every expected
| field (money fields and each line's amount, base and percent, in the order the
| result must give them) or the name of the first figure that is too large.
*/

it('equals an exact-rational oracle written in another language on every vector, every figure of every line (AC-44, AC-46, AC-47, AC-52, AC-56.a)', function () {
    $vectors = QaVectors::all();
    $mismatches = [];
    $examined = 0;
    $overflows = [];
    $places = [];
    $linesSeen = 0;
    $negatives = 0;

    foreach ($vectors as $index => $vector) {
        $expect = $vector['expect'];
        $places[$vector['places']] = true;

        try {
            $result = (new SalaryCalculator)->calculate(QaVectors::input($vector))->toArray();
        } catch (PayrollRefused $refused) {
            $got = ['error' => $refused->field, 'reason' => $refused->reason->value, 'context' => $refused->context];

            if (($expect['error'] ?? null) !== $refused->field || $refused->reason !== PayrollRefusal::AmountTooLarge || $refused->context !== []) {
                $mismatches[] = ['vector' => $index, 'basic' => $vector['basic'], 'places' => $vector['places'], 'expected' => $expect['error'] ?? 'a result', 'got' => $got];
            } else {
                $overflows[$refused->field] = ($overflows[$refused->field] ?? 0) + 1;
            }

            $examined++;

            continue;
        }

        $examined++;

        if (isset($expect['error'])) {
            $mismatches[] = ['vector' => $index, 'basic' => $vector['basic'], 'places' => $vector['places'], 'expected' => 'refusal naming '.$expect['error'], 'got' => 'a result'];

            continue;
        }

        $actual = [
            'basic' => $result['basic'], 'earnings_total' => $result['earnings_total'], 'gross' => $result['gross'],
            'taxable_gross' => $result['taxable_gross'], 'deductions_total' => $result['deductions_total'], 'net' => $result['net'],
            'net_negative' => $result['net_negative'],
            'lines' => array_map(static fn (array $line): array => [$line['code'], $line['amount'], $line['base_amount'], $line['percent']], $result['lines']),
        ];

        $negatives += $expect['net_negative'] ? 1 : 0;
        $linesSeen += count($expect['lines']);

        if ($actual !== $expect) {
            $mismatches[] = ['vector' => $index, 'basic' => $vector['basic'], 'places' => $vector['places'], 'expected' => $expect, 'got' => $actual];
        }
    }

    fwrite(STDOUT, sprintf(
        "\nQA core vectors: %d examined, %d lines compared, %d overflow refusals (%s), %d negative nets, places seen %s\n",
        $examined, $linesSeen, array_sum($overflows), json_encode($overflows), $negatives, implode(',', array_keys($places)),
    ));

    expect($mismatches)->toBe([])
        ->and($examined)->toBeGreaterThan(300)
        ->and($linesSeen)->toBeGreaterThan(500)
        ->and(array_keys($places))->toContain(0, 1, 2, 3, 4)
        ->and(array_keys($overflows))->toContain('basic', 'earnings_total', 'gross', 'deductions_total')
        ->and($negatives)->toBeGreaterThan(10);
});

it('gives the identical result whatever order the lines arrive in, on every vector (AC-44, AC-52)', function () {
    $checked = 0;

    foreach (QaVectors::all() as $index => $vector) {
        if (isset($vector['expect']['error']) || count($vector['lines']) < 2) {
            continue;
        }

        $forward = (new SalaryCalculator)->calculate(QaVectors::input($vector))->toArray();
        $reversed = (new SalaryCalculator)->calculate(QaVectors::input($vector, true))->toArray();

        expect($reversed)->toBe($forward, 'vector '.$index);

        $checked++;
    }

    expect($checked)->toBeGreaterThan(100);
});

it('names the first overflowing figure the same way when the lines arrive reversed (AC-56.a)', function () {
    $checked = 0;

    foreach (QaVectors::all() as $index => $vector) {
        if (! isset($vector['expect']['error'])) {
            continue;
        }

        $field = null;

        try {
            (new SalaryCalculator)->calculate(QaVectors::input($vector, true));
        } catch (PayrollRefused $refused) {
            $field = $refused->field;
        }

        expect($field)->toBe($vector['expect']['error'], 'vector '.$index);

        $checked++;
    }

    expect($checked)->toBeGreaterThan(10);
});

/**
 * Ties at every place count and both signs, against a table built by hand: the exact half way point between two
 * representable values rounds away from zero; one digit under it does not.
 *
 * @return array<string, array{0: string, 1: int, 2: string}>
 */
function qa48Ties(): array
{
    $rows = [];

    foreach ([0, 1, 2, 3, 4] as $p) {
        $unit = $p === 0 ? '1' : '0.'.str_repeat('0', $p - 1).'1';
        $tie = $p === 0 ? '0.5' : '0.'.str_repeat('0', $p).'5';
        $under = $p === 0 ? '0.4999' : '0.'.str_repeat('0', $p).'4999';

        $rows['p'.$p.' +tie from zero'] = [$tie, $p, $unit];
        $rows['p'.$p.' -tie from zero'] = ['-'.$tie, $p, '-'.$unit];
        $rows['p'.$p.' just under +'] = [$under, $p, $p === 0 ? '0' : '0.'.str_repeat('0', $p)];
        $rows['p'.$p.' just under -'] = ['-'.$under, $p, $p === 0 ? '0' : '0.'.str_repeat('0', $p)];
    }

    // Ties after a nonzero integer and fraction part, odd and even neighbours (a half-even rule gives the other neighbour for one of each pair).
    $rows['p0 1.5'] = ['1.5', 0, '2'];
    $rows['p0 2.5'] = ['2.5', 0, '3'];
    $rows['p0 -1.5'] = ['-1.5', 0, '-2'];
    $rows['p0 -2.5'] = ['-2.5', 0, '-3'];
    $rows['p1 0.25'] = ['0.25', 1, '0.3'];
    $rows['p1 0.35'] = ['0.35', 1, '0.4'];
    $rows['p1 -0.25'] = ['-0.25', 1, '-0.3'];
    $rows['p1 -0.35'] = ['-0.35', 1, '-0.4'];
    $rows['p2 0.125'] = ['0.125', 2, '0.13'];
    $rows['p2 0.135'] = ['0.135', 2, '0.14'];
    $rows['p2 -0.125'] = ['-0.125', 2, '-0.13'];
    $rows['p3 1.0005'] = ['1.0005', 3, '1.001'];
    $rows['p3 1.0015'] = ['1.0015', 3, '1.002'];
    $rows['p3 -1.0015'] = ['-1.0015', 3, '-1.002'];
    $rows['p4 0.00005'] = ['0.00005', 4, '0.0001'];
    $rows['p4 0.00015'] = ['0.00015', 4, '0.0002'];
    $rows['p4 -0.00015'] = ['-0.00015', 4, '-0.0002'];
    $rows['p4 99999999999999.99995'] = ['99999999999999.99995', 4, '100000000000000.0000'];

    return $rows;
}

it('rounds every tie away from zero at places 0 to 4 and both signs, and never rounds a value one digit under it up (AC-46, AC-56)', function () {
    foreach (qa48Ties() as $label => [$value, $places, $expected]) {
        expect((string) Rounding::apply(BigDecimal::of($value), $places))->toBe($expected, $label);
    }
});

it('refuses a percent above 100 and a malformed one as a programming error and accepts 100 and 0 (AC-44, AC-21, S-1)', function () {
    $line = static fn (string $percent): CalculationLine => new CalculationLine('A', 'PCT', 'Percent', ComponentKind::Deduction, CalculationMethod::PercentOfBasic, false, LineSource::Structure, null, $percent);
    $calculate = static fn (string $percent): array => (new SalaryCalculator)->calculate(new CalculationInput('E', '2026-12-31', 'A', null, PayFrequency::Monthly, '1000', 2, [$line($percent)]))->toArray();

    expect($calculate('100')['net'])->toBe('0.0000')
        ->and($calculate('100.0000')['net'])->toBe('0.0000')
        ->and($calculate('0')['net'])->toBe('1000.0000')
        ->and($calculate('0')['lines'][0]['amount'])->toBe('0.0000')
        ->and($calculate('0')['lines'][0]['base_amount'])->toBe('1000.0000');

    foreach (['100.0001', '101', '1000', '-1', '1e1', '1,5', ' 5', '5 ', '', '00', '05', '1.00001', '.5', '5.', "5\n", "100\n", "0\n"] as $bad) {
        expect(fn () => $calculate($bad))->toThrow(InvalidArgumentException::class);
    }
});

it('refuses a malformed amount or basic as a programming error and prints no value in the message (AC-44)', function () {
    $calculate = static fn (string $basic, ?string $amount): array => (new SalaryCalculator)->calculate(new CalculationInput(
        'E', '2026-12-31', 'A', null, PayFrequency::Monthly, $basic, 2,
        $amount === null ? [] : [new CalculationLine('A', 'FIX', 'Fixed', ComponentKind::Earning, CalculationMethod::Fixed, true, LineSource::Structure, $amount, null)],
    ))->toArray();

    foreach (['-1', '1e3', '1,000', ' 1', '1 ', '+1', '01', '1.', '.5', '1.00001', '100000000000000', '123456789012345', '', '١٢٣', "1\n", "0\n", "1.5\n"] as $bad) {
        foreach ([[$bad, null], ['100', $bad]] as [$basic, $amount]) {
            try {
                $calculate($basic, $amount);
                $message = 'NO EXCEPTION for '.$bad;
            } catch (InvalidArgumentException $e) {
                $message = $e->getMessage();
            }

            expect($message)->not->toBe('NO EXCEPTION for '.$bad)
                ->and($bad === '' || str_contains($message, $bad) === false)->toBeTrue();
        }
    }
});

it('prints zero as 0.0000 and never as negative zero, and a net exactly zero is not negative (AC-52, AC-55)', function () {
    $result = (new SalaryCalculator)->calculate(new CalculationInput('E', '2026-12-31', 'A', null, PayFrequency::Hourly, '1000', 2, [
        new CalculationLine('A', 'D', 'Deduct', ComponentKind::Deduction, CalculationMethod::Fixed, false, LineSource::Employee, '1000', null),
    ]))->toArray();

    expect($result['net'])->toBe('0.0000')
        ->and($result['net_negative'])->toBeFalse()
        ->and($result['pay_frequency'])->toBe('hourly')
        ->and($result['lines'][0]['source'])->toBe('employee');

    $negative = (new SalaryCalculator)->calculate(new CalculationInput('E', '2026-12-31', 'A', null, PayFrequency::Daily, '0', 4, [
        new CalculationLine('A', 'D', 'Deduct', ComponentKind::Deduction, CalculationMethod::Fixed, false, LineSource::Override, '0.0001', null),
    ]))->toArray();

    expect($negative['net'])->toBe('-0.0001')
        ->and($negative['net_negative'])->toBeTrue()
        ->and($negative['gross'])->toBe('0.0000');

    $zeroBasic = (new SalaryCalculator)->calculate(new CalculationInput('E', '2026-12-31', 'A', null, PayFrequency::Weekly, '0', 2, []))->toArray();

    expect($zeroBasic['basic'])->toBe('0.0000')->and($zeroBasic['net'])->toBe('0.0000')->and($zeroBasic['lines'])->toBe([]);
});

it('gives one result for two lines that share a code, whatever order they arrive in: the component id breaks the tie (AC-44, AC-52)', function () {
    $make = static fn (string $id, string $amount): CalculationLine => new CalculationLine($id, 'SAME', 'Name '.$id, ComponentKind::Earning, CalculationMethod::Fixed, true, LineSource::Structure, $amount, null);
    $a = $make('0000000000000000000000000A', '10');
    $b = $make('0000000000000000000000000B', '20');

    $forward = (new SalaryCalculator)->calculate(new CalculationInput('E', '2026-12-31', 'A', null, PayFrequency::Monthly, '100', 2, [$a, $b]))->toArray();
    $reversed = (new SalaryCalculator)->calculate(new CalculationInput('E', '2026-12-31', 'A', null, PayFrequency::Monthly, '100', 2, [$b, $a]))->toArray();

    expect($reversed)->toBe($forward)
        ->and(array_column($forward['lines'], 'component_id'))->toBe(['0000000000000000000000000A', '0000000000000000000000000B']);
});
