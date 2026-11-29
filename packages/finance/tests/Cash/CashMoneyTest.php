<?php

namespace Flexipos\Finance\Tests\Cash;

use Brick\Math\BigDecimal;
use Flexipos\Finance\Cash\Money;
use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;

/*
|--------------------------------------------------------------------------
| Exact decimal money for the cash slices (T-042 plan step B2; AC-20, AC-35,
| AC-41, plan Ruling 5)
|--------------------------------------------------------------------------
|
| Pure: no database. The file is `CashMoneyTest`, not `MoneyTest`, because
| the suite refuses two collected test files with one basename and the sales
| package already has a `MoneyTest`.
*/

/**
 * The refusal `Money::parse` raises for a value, or null when it parses.
 */
function cashMoneyRefusal(mixed $value, string $field = 'amount'): ?FinanceRefused
{
    try {
        Money::parse($value, $field);
    } catch (FinanceRefused $refused) {
        return $refused;
    }

    return null;
}

it('refuses every spelling AC-20 and AC-41 name as invalid_amount, naming the field', function (mixed $value) {
    $refused = cashMoneyRefusal($value, 'opening_balance');

    expect($refused)->not->toBeNull()
        ->and($refused?->reason)->toBe(FinanceRefusal::InvalidAmount)
        ->and($refused?->field)->toBe('opening_balance');
})->with([
    'an integer' => [1],
    'a float' => [1.0],
    'a boolean' => [true],
    'null' => [null],
    'the empty string' => [''],
    'a negative' => ['-1'],
    'a negative zero' => ['-0'],
    'a leading plus' => ['+5'],
    'an exponent' => ['1e3'],
    'a thousands comma' => ['1,000.00'],
    'a leading space' => [' 5'],
    'a trailing space' => ['5 '],
    'no integer part' => ['.5'],
    'no fraction digits' => ['5.'],
    'five decimal places' => ['1.00001'],
    'a 15-digit integer part' => ['123456789012345'],
    'a non-ASCII digit' => ['٣'],
    'a trailing null byte' => ["5\0"],
    'a trailing newline' => ["5\n"],
    'a leading zero' => ['05'],
    'an array' => [['5']],
]);

it('parses a valid string exactly and formats it with four decimals', function (string $given, string $expected) {
    $parsed = Money::parse($given, 'amount');

    expect($parsed)->toBeInstanceOf(BigDecimal::class)
        ->and(Money::format($parsed))->toBe($expected);
})->with([
    ['12.5', '12.5000'],
    ['12.5000', '12.5000'],
    ['0', '0.0000'],
    ['1', '1.0000'],
    ['99999999999999.9999', '99999999999999.9999'],
    ['0.0001', '0.0001'],
]);

it('detects zero in three spellings and a positive value, so the callers can tell no amount from an amount', function () {
    foreach (['0', '0.0', '0.0000'] as $zero) {
        expect(Money::parse($zero, 'amount')->isZero())->toBeTrue($zero);
    }

    expect(Money::parse('0.0001', 'amount')->isPositive())->toBeTrue();
});

it('adds in exact decimal: 0.1 plus 0.2 is 0.3000, which a float cast does not give', function () {
    $sum = Money::parse('0.1', 'amount')->plus(Money::parse('0.2', 'amount'));

    expect(Money::format($sum))->toBe('0.3000')
        // The control the exact comparison exists for: a binary float disagrees.
        ->and($sum->compareTo(Money::parse('0.3', 'amount')))->toBe(0);

    expect(0.1 + 0.2)->not->toBe(0.3);
});

it('reads a stored value of any driver type back as four decimals', function (mixed $stored, string $expected) {
    expect(Money::stored($stored))->toBe($expected);
})->with([
    'a string' => ['1250.5', '1250.5000'],
    'an integer' => [30, '30.0000'],
    'a stand-in float' => [0.30000000000000004, '0.3000'],
    'a negative' => ['-30', '-30.0000'],
]);
