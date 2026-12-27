<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Calculation;

use Brick\Math\BigDecimal;
use Flexipos\Payroll\Calculation\Rounding;
use Flexipos\Payroll\Components\CalculationMethod;
use Flexipos\Payroll\Components\ComponentKind;

/*
|--------------------------------------------------------------------------
| T-048 step C1 - the rounding step R and the combination matrix (AC-13,
| AC-46, AC-56). Pure: no database.
|--------------------------------------------------------------------------
*/

it('rounds half up with ties away from zero at every place count and both signs (AC-46, AC-56)', function (string $exact, int $places, string $expected) {
    expect((string) Rounding::apply(BigDecimal::of($exact), $places))->toBe($expected);
})->with([
    'p0 0.5' => ['0.5', 0, '1'],
    'p0 1.5' => ['1.5', 0, '2'],
    'p0 2.5' => ['2.5', 0, '3'],
    'p0 250.5' => ['250.5', 0, '251'],
    'p0 -0.5' => ['-0.5', 0, '-1'],
    'p0 -2.5' => ['-2.5', 0, '-3'],
    'p0 0.4999' => ['0.4999', 0, '0'],
    'p2 1.005' => ['1.005', 2, '1.01'],
    'p2 2.675' => ['2.675', 2, '2.68'],
    'p2 0.125' => ['0.125', 2, '0.13'],
    'p2 -1.005' => ['-1.005', 2, '-1.01'],
    'p2 1.0049' => ['1.0049', 2, '1.00'],
    'p4 55.00275' => ['55.00275', 4, '55.0028'],
    'p4 80.00400000' => ['80.00400000', 4, '80.0040'],
    'p4 an exact value is unchanged' => ['12.3400', 4, '12.3400'],
]);

it('shows why a binary float cannot be used: the naive half-up route loses the two ties (AC-56)', function () {
    // Inside this test only. The exact tie 1.005 is held just below itself as a binary number, so the float
    // route gives 1.00 where the exact route gives 1.01; the same for 1.255, which comes out 1.25 against 1.26.
    $naive = static fn (string $value): float => floor(((float) $value) * 100 + 0.5) / 100;

    expect($naive('1.005'))->toBe(1.0)
        ->and($naive('1.255'))->toBe(1.25)
        ->and((string) Rounding::apply(BigDecimal::of('1.005'), 2))->toBe('1.01')
        ->and((string) Rounding::apply(BigDecimal::of('1.255'), 2))->toBe('1.26')
        ->and((string) Rounding::apply(BigDecimal::of('2.675'), 2))->toBe('2.68');
});

it('allows exactly the combinations of AC-13 (an earning never uses a gross-based method)', function () {
    $matrix = [];

    foreach (ComponentKind::cases() as $kind) {
        foreach (CalculationMethod::cases() as $method) {
            $matrix[$kind->value.'/'.$method->value] = $method->allowedFor($kind);
        }
    }

    expect($matrix)->toBe([
        'earning/fixed' => true,
        'earning/percent_of_basic' => true,
        'earning/percent_of_gross' => false,
        'earning/percent_of_taxable_gross' => false,
        'deduction/fixed' => true,
        'deduction/percent_of_basic' => true,
        'deduction/percent_of_gross' => true,
        'deduction/percent_of_taxable_gross' => true,
    ]);
});

it('names the base of each percentage method and no base for a fixed amount', function () {
    expect(CalculationMethod::Fixed->base())->toBeNull()
        ->and(CalculationMethod::PercentOfBasic->base())->toBe('basic')
        ->and(CalculationMethod::PercentOfGross->base())->toBe('gross')
        ->and(CalculationMethod::PercentOfTaxableGross->base())->toBe('taxable_gross')
        ->and(CalculationMethod::Fixed->isPercent())->toBeFalse()
        ->and(CalculationMethod::PercentOfGross->isPercent())->toBeTrue();
});
