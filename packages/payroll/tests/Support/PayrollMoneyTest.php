<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Support;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\RoundingNecessaryException;
use Flexipos\Payroll\Exceptions\PayrollRefusal;
use Flexipos\Payroll\Exceptions\PayrollRefused;
use Flexipos\Payroll\Support\Money;
use Flexipos\Payroll\Support\Percent;
use InvalidArgumentException;

/*
|--------------------------------------------------------------------------
| T-048 step B3 - money and percentage grammar (conventions, AC-21, AC-26,
| AC-38, AC-60). Pure: no database. Nothing here uses a binary number for a
| money value.
|--------------------------------------------------------------------------
*/

/**
 * @return array{PayrollRefusal, ?string}|null
 */
function pmoneyRefusalOf(callable $call): ?array
{
    try {
        $call();
    } catch (PayrollRefused $e) {
        return [$e->reason, $e->field];
    }

    return null;
}

it('refuses every malformed money value as invalid_amount (conventions)', function (mixed $value) {
    expect(pmoneyRefusalOf(fn () => Money::parse($value, 'amount')))->toBe([PayrollRefusal::InvalidAmount, 'amount']);
})->with([
    'an exponent' => ['1e3'],
    'minus zero' => ['-0'],
    'a negative' => ['-5'],
    'a plus sign' => ['+5'],
    'no integer part' => ['.5'],
    'no decimals after the dot' => ['5.'],
    'five decimals' => ['1.00001'],
    'fifteen integer digits' => ['100000000000000'],
    'an arabic-indic digit' => ['٣'],
    'a trailing null byte' => ["5\0"],
    'a leading space' => [' 5'],
    'a trailing space' => ['5 '],
    'a comma' => ['1,000'],
    'a leading zero' => ['05'],
    'a trailing newline' => ["5\n"],
    'a float' => [1.5],
    'an integer' => [5],
    'null' => [null],
    'a boolean' => [true],
    'an empty string' => [''],
]);

it('accepts the edges of the money grammar and formats every value to four decimals (AC-60)', function () {
    expect(Money::format(Money::parse('0', 'a')))->toBe('0.0000')
        ->and(Money::format(Money::parse('12.5', 'a')))->toBe('12.5000')
        ->and(Money::format(Money::parse('1000.0500', 'a')))->toBe('1000.0500')
        ->and(Money::format(Money::parse('99999999999999.9999', 'a')))->toBe('99999999999999.9999')
        ->and(Money::format(Money::parse('99999999999999', 'a')))->toBe('99999999999999.0000');
});

it('refuses zero in any spelling at the same step as amount_not_positive, and accepts the smallest positive (AC-26)', function (string $zero) {
    expect(pmoneyRefusalOf(fn () => Money::positive($zero, 'basic_salary')))->toBe([PayrollRefusal::AmountNotPositive, 'basic_salary']);
})->with(['0', '0.0', '0.0000', '0.00']);

it('refuses a malformed value before it considers its sign, in positive() as in parse()', function () {
    expect(pmoneyRefusalOf(fn () => Money::positive('-0', 'basic_salary')))->toBe([PayrollRefusal::InvalidAmount, 'basic_salary'])
        ->and(Money::format(Money::positive('0.0001', 'basic_salary')))->toBe('0.0001');
});

it('refuses a malformed percentage as invalid_percent and one above 100 as percent_out_of_range (AC-21, AC-38)', function () {
    foreach (['1000', '1e2', '-1', '.5', '5.', '1.00001', '', ' 5', '5 ', "5\n", 5, 5.5, null] as $value) {
        expect(pmoneyRefusalOf(fn () => Percent::parse($value, 'percent')))->toBe([PayrollRefusal::InvalidPercent, 'percent']);
    }

    foreach (['100.0001', '101', '999.9999'] as $value) {
        expect(pmoneyRefusalOf(fn () => Percent::parse($value, 'percent')))->toBe([PayrollRefusal::PercentOutOfRange, 'percent']);
    }
});

it('accepts 0 for an override and refuses it for a structure line (AC-21, AC-38)', function () {
    expect(Percent::format(Percent::parse('0', 'percent')))->toBe('0.0000')
        ->and(Percent::format(Percent::parse('100', 'percent')))->toBe('100.0000')
        ->and(Percent::format(Percent::line('77.7777', 'percent')))->toBe('77.7777')
        ->and(pmoneyRefusalOf(fn () => Percent::line('0', 'percent')))->toBe([PayrollRefusal::PercentOutOfRange, 'percent'])
        ->and(pmoneyRefusalOf(fn () => Percent::line('0.0000', 'percent')))->toBe([PayrollRefusal::PercentOutOfRange, 'percent'])
        ->and(pmoneyRefusalOf(fn () => Percent::line('100.0001', 'percent')))->toBe([PayrollRefusal::PercentOutOfRange, 'percent']);
});

it('reads a stored value back exactly from a string, an integer and a stand-in number, and refuses anything else', function () {
    expect((string) Money::stored('1000.0500'))->toBe('1000.0500')
        ->and(Money::stored(100000)->isEqualTo(BigDecimal::of('100000.0000')))->toBeTrue()
        ->and(Money::format(Money::stored(1000.05)))->toBe('1000.0500')
        ->and(Money::format(Money::stored(0.1)))->toBe('0.1000');

    expect(fn () => Money::stored(null))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Money::stored([]))->toThrow(InvalidArgumentException::class);
});

it('never rounds a value it formats: a value with more places than four is a programming error', function () {
    expect(fn () => Money::format(BigDecimal::of('1.00005')))->toThrow(RoundingNecessaryException::class);
});
