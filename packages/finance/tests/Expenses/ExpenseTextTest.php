<?php

namespace Flexipos\Finance\Tests\Expenses;

use Flexipos\Finance\Expenses\ExpenseText;
use ReflectionMethod;

/*
|--------------------------------------------------------------------------
| The two journal entry texts of this task (T-046 plan step B1; D-18, D-30,
| D-31, AC-36, AC-49)
|--------------------------------------------------------------------------
|
| Pure. Both texts are fixed words and the category's code, and each builder
| takes the code and nothing else, so no caller-supplied text can reach a
| journal entry description.
*/

it('builds the payment entry text from the fixed words and the code (AC-36)', function () {
    expect(ExpenseText::paymentEntry('RENT'))->toBe('Expense payment RENT')
        ->and(ExpenseText::paymentEntry('FUEL-2'))->toBe('Expense payment FUEL-2');
});

it('builds the reversal text from the fixed words and the code (AC-49)', function () {
    expect(ExpenseText::paymentReversal('RENT'))->toBe('Reversal of expense payment RENT')
        ->and(ExpenseText::paymentReversal('1.A-B'))->toBe('Reversal of expense payment 1.A-B');
});

it('takes the code and no other parameter, so no caller text can reach an entry (D-18)', function (string $method) {
    $parameters = (new ReflectionMethod(ExpenseText::class, $method))->getParameters();

    expect($parameters)->toHaveCount(1)
        ->and($parameters[0]->getName())->toBe('categoryCode')
        ->and((string) $parameters[0]->getType())->toBe('string');
})->with(['paymentEntry' => ['paymentEntry'], 'paymentReversal' => ['paymentReversal']]);

it('says two different things, because the posting service compares the reversal text on a repeat (D-30)', function () {
    expect(ExpenseText::paymentEntry('RENT'))->not->toBe(ExpenseText::paymentReversal('RENT'));
});
