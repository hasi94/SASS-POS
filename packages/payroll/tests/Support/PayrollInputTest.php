<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Support;

use Flexipos\Payroll\Exceptions\PayrollRefusal;
use Flexipos\Payroll\Exceptions\PayrollRefused;
use Flexipos\Payroll\Support\Cursor;
use Flexipos\Payroll\Support\Fields;
use Flexipos\Payroll\Support\Input;
use Flexipos\Payroll\Support\PageSize;

/*
|--------------------------------------------------------------------------
| T-048 step B3 - the shared input primitives (conventions, AC-11, AC-12,
| AC-24, AC-26, AC-71). Pure: no database.
|--------------------------------------------------------------------------
*/

/**
 * @return array{PayrollRefusal, ?string}|null the refusal a callable throws, or null
 */
function pinRefusalOf(callable $call): ?array
{
    try {
        $call();
    } catch (PayrollRefused $e) {
        return [$e->reason, $e->field];
    }

    return null;
}

it('refuses every malformed code as invalid_code, never trims, and folds lower case (AC-11)', function (mixed $value) {
    expect(pinRefusalOf(fn () => Input::code($value)))->toBe([PayrollRefusal::InvalidCode, 'code']);
})->with([
    'empty' => [''],
    '21 characters' => [str_repeat('A', 21)],
    'an inner space' => ['AB CD'],
    'a leading dot' => ['.ABC'],
    'a leading dash' => ['-ABC'],
    'a capital E acute' => ['ÉABC'],
    'a full-width letter' => ['ＡＢＣ'],
    'a null byte' => ["AB\0C"],
    'a tab' => ["AB\tC"],
    'a newline at the end' => ["ABC\n"],
    'a leading space' => [' ABC'],
    'a trailing space' => ['ABC '],
    'an integer' => [5],
    'null' => [null],
    'an array' => [['A']],
]);

it('accepts a code of 20 characters and folds lower case to upper (AC-11)', function () {
    expect(Input::code(str_repeat('a', 20)))->toBe(str_repeat('A', 20))
        ->and(Input::code('epf-8.1'))->toBe('EPF-8.1')
        ->and(Input::code('0'))->toBe('0')
        ->and(Input::code('A.1'))->toBe('A.1');
});

it('names the field it was asked about in a code refusal', function () {
    expect(pinRefusalOf(fn () => Input::code('', 'source_code')))->toBe([PayrollRefusal::InvalidCode, 'source_code']);
});

it('trims free text, refuses what cannot be text, and stores a blank optional value as null (AC-12, AC-26)', function () {
    expect(Input::text('  Basic pay  ', 150, true, 'name'))->toBe('Basic pay')
        ->and(Input::text(str_repeat('é', 150), 150, true, 'name'))->toBe(str_repeat('é', 150))
        ->and(Input::text('   ', 500, false, 'description'))->toBeNull()
        ->and(Input::text(null, 500, false, 'description'))->toBeNull();

    foreach ([
        'too long' => str_repeat('é', 151),
        'blank but required' => '   ',
        'a control character' => "a\x07b",
        'a trailing newline is a control character' => "Pay\n",
        'invalid UTF-8' => "a\xFFb",
        'an integer' => 5,
        'null but required' => null,
    ] as $label => $value) {
        expect(pinRefusalOf(fn () => Input::text($value, 150, true, 'name')))->toBe([PayrollRefusal::Validation, 'name'], $label);
    }
});

it('accepts only a strict boolean (AC-12)', function (mixed $value) {
    expect(pinRefusalOf(fn () => Input::flag($value, 'is_taxable')))->toBe([PayrollRefusal::Validation, 'is_taxable']);
})->with([
    'the string true' => ['true'],
    'one' => [1],
    'zero' => [0],
    'null' => [null],
    'an empty string' => [''],
]);

it('returns a boolean as it is', function () {
    expect(Input::flag(true, 'f'))->toBeTrue()
        ->and(Input::flag(false, 'f'))->toBeFalse();
});

it('refuses every malformed or out-of-range date as invalid_date and never defaults to today (conventions)', function (mixed $value) {
    expect(pinRefusalOf(fn () => Input::date($value, 'effective_from')))->toBe([PayrollRefusal::InvalidDate, 'effective_from']);
})->with([
    'a day that does not exist' => ['2026-02-30'],
    'a short month' => ['2026-1-1'],
    'a date-time' => ['2026-01-01 00:00:00'],
    'a date-time with T' => ['2026-01-01T00:00:00'],
    'before the range' => ['1999-12-31'],
    'after the range' => ['2100-01-01'],
    'null' => [null],
    'an integer' => [20260101],
    'a trailing newline' => ["2026-01-01\n"],
    'a non-ASCII digit' => ['٢٠٢٦-٠١-٠١'],
]);

it('accepts the two ends of the date range (conventions)', function () {
    expect(Input::date('2000-01-01', 'd'))->toBe('2000-01-01')
        ->and(Input::date('2099-12-31', 'd'))->toBe('2099-12-31')
        ->and(Input::date('2028-02-29', 'd'))->toBe('2028-02-29');
});

it('folds a ULID to upper case and refuses every other length, case of newline or alphabet (AC-71)', function () {
    expect(Input::id('01arz3ndektsv4rrffq69g5fav', 'component_id'))->toBe('01ARZ3NDEKTSV4RRFFQ69G5FAV');

    foreach ([
        'twenty-five characters' => '01ARZ3NDEKTSV4RRFFQ69G5FA',
        'twenty-seven characters' => '01ARZ3NDEKTSV4RRFFQ69G5FAVA',
        'a trailing newline' => "01ARZ3NDEKTSV4RRFFQ69G5FA\n",
        'a letter outside the alphabet' => '01ARZ3NDEKTSV4RRFFQ69G5FAU',
        'a first digit above seven' => '81ARZ3NDEKTSV4RRFFQ69G5FAV',
        'null' => null,
        'an integer' => 5,
    ] as $label => $value) {
        expect(pinRefusalOf(fn () => Input::id($value, 'component_id')))->toBe([PayrollRefusal::Validation, 'component_id'], $label);
    }
});

enum PinColour: string
{
    case Red = 'red';
}

it('accepts an enum value case-sensitively and names the field when it is not one (AC-12)', function () {
    expect(Input::enum('red', PinColour::class, 'colour'))->toBe(PinColour::Red);

    foreach (['Red', 'blue', null, 1, ''] as $value) {
        expect(pinRefusalOf(fn () => Input::enum($value, PinColour::class, 'colour')))->toBe([PayrollRefusal::Validation, 'colour']);
    }
});

it('names every unknown key at once, in key order, and no value (AC-71)', function () {
    $secret = 'sentinel-salary-reason';

    try {
        Fields::only(['code' => 'A', 'amount' => $secret, 'percent' => '55555.5555', "bad key\n" => 1, 'name' => 'x'], ['code', 'name']);
        $refusal = null;
    } catch (PayrollRefused $e) {
        $refusal = $e;
    }

    expect($refusal?->reason)->toBe(PayrollRefusal::UnknownField)
        ->and($refusal?->field)->toBe('amount')
        ->and($refusal?->getMessage())->toBe('These fields are not accepted here: amount, percent, (invalid field name).')
        ->and($refusal?->context)->toBe([]);

    Fields::only(['code' => 'A'], ['code', 'name']);
});

it('prefixes a nested element path (AC-21)', function () {
    try {
        Fields::only(['component_id' => 'x', 'currency' => 'LKR'], ['component_id', 'amount', 'percent'], 'lines.3.');
        $refusal = null;
    } catch (PayrollRefused $e) {
        $refusal = $e;
    }

    expect($refusal?->field)->toBe('lines.3.currency');
});

it('accepts a page size from 1 to 200 as an integer only, and defaults to 50 (AC-24)', function () {
    expect(PageSize::of(null))->toBe(50)
        ->and(PageSize::of(1))->toBe(1)
        ->and(PageSize::of(200))->toBe(200);

    foreach ([0, 201, -1, '50', 50.0, true, []] as $value) {
        expect(pinRefusalOf(fn () => PageSize::of($value)))->toBe([PayrollRefusal::PageSizeInvalid, 'page_size']);
    }
});

it('takes a keyset position as both halves or neither (AC-24)', function () {
    $id = '01ARZ3NDEKTSV4RRFFQ69G5FAV';

    expect(Cursor::of(null, null))->toBeNull()
        ->and(Cursor::of('EPF', $id))->toBe(['code' => 'EPF', 'id' => $id]);

    foreach ([
        'half: code only' => ['EPF', null],
        'half: id only' => [null, $id],
        'a lower-case code' => ['epf', $id],
        'a lower-case id' => ['EPF', strtolower($id)],
        'a short id' => ['EPF', 'ABC'],
        'an integer code' => [5, $id],
        'a code with a space' => ['E PF', $id],
    ] as $label => [$code, $position]) {
        expect(pinRefusalOf(fn () => Cursor::of($code, $position)))->toBe([PayrollRefusal::CursorInvalid, 'cursor'], $label);
    }
});
