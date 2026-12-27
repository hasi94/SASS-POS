<?php

namespace Flexipos\Finance\Tests\Statements;

use Flexipos\Finance\Exceptions\FinanceRefusal;
use Flexipos\Finance\Exceptions\FinanceRefused;
use Flexipos\Finance\Statements\StatementInput;
use Flexipos\Finance\Tests\Support\FinanceRefusals;

/*
|--------------------------------------------------------------------------
| The statements' input parsers (T-049 plan step B1; AC-8, AC-9, AC-10,
| AC-15, AC-24, AC-29, AC-55)
|--------------------------------------------------------------------------
|
| Pure datasets: no database, no container. Each refusal is pinned by its
| reason and its field, because "it threw" would also pass for a TypeError.
*/

const STM_INPUT_SENTINEL = 'SENTINEL-free-text-memo';

// ---- keys (AC-8) ----------------------------------------------------------

it('refuses every unknown key in one unknown_field, naming the first and listing all', function () {
    $refused = FinanceRefusals::expect(FinanceRefusal::UnknownField, fn () => StatementInput::keys(
        ['as_at' => '2026-01-31', 'status' => 'posted', 'source_type' => 'manual', 'account_id' => 'x', 'currency' => 'LKR',
            'period_id' => 'p', 'year' => 2026, 'format' => 'pdf', 'page' => 1],
        ['as_at', 'branch_id', 'include_zero'],
    ));

    expect($refused->field)->toBe('status')
        ->and($refused->context)->toBe(['fields' => ['status', 'source_type', 'account_id', 'currency', 'period_id', 'year', 'format', 'page']]);
});

it('accepts a body whose keys are all allowed, and an empty one', function () {
    StatementInput::keys(['as_at' => 1, 'include_zero' => 2], ['as_at', 'branch_id', 'include_zero']);
    StatementInput::keys([], ['as_at']);

    expect(true)->toBeTrue();
});

// ---- dates (AC-9) ---------------------------------------------------------

it('refuses a date that is not a real strict Y-m-d or lies outside 2000 to 2099, naming the field', function (mixed $value) {
    $refused = FinanceRefusals::expect(FinanceRefusal::InvalidDate, fn () => StatementInput::date($value, 'as_at'));

    expect($refused->field)->toBe('as_at');
})->with([
    'impossible day' => ['2026-02-30'],
    'unpadded' => ['2026-1-1'],
    'a date-time' => ['2026-01-31 10:00:00'],
    'null' => [null],
    'an integer' => [20260131],
    'an array' => [['2026-01-31']],
    'a trailing space' => ['2026-01-31 '],
    'a trailing newline' => ["2026-01-31\n"],
    'a leading space' => [' 2026-01-31'],
    'the day before the floor' => ['1999-12-31'],
    'the day after the ceiling' => ['2100-01-01'],
    'a float' => [2026.5],
    'a boolean' => [true],
]);

it('accepts the floor and the ceiling and a leap day', function (string $value) {
    expect(StatementInput::date($value, 'from'))->toBe($value);
})->with(['2000-01-01', '2099-12-31', '2024-02-29', '2026-06-15']);

// ---- ranges (AC-9) --------------------------------------------------------

it('refuses a from after its to as invalid_range naming from', function () {
    $refused = FinanceRefusals::expect(FinanceRefusal::InvalidRange, fn () => StatementInput::range('2026-02-01', '2026-01-31', 'from', 'to'));

    expect($refused->field)->toBe('from')->and($refused->context)->toBe([]);
});

it('names the comparison fields when asked to', function () {
    $refused = FinanceRefusals::expect(FinanceRefusal::InvalidRange, fn () => StatementInput::range('2026-02-01', '2026-01-31', 'compare_from', 'compare_to'));

    expect($refused->field)->toBe('compare_from');

    $refused = FinanceRefusals::expect(FinanceRefusal::RangeTooLarge, fn () => StatementInput::range('2000-01-01', '2020-01-01', 'compare_from', 'compare_to'));

    expect($refused->field)->toBe('compare_to');
});

it('accepts a one-day range and a range of exactly 3660 days', function () {
    StatementInput::range('2026-01-31', '2026-01-31', 'from', 'to');
    // 2020-01-01 to 2029-12-31 is 3653 days; ten years and a week more reaches 3660 on 2030-01-07.
    StatementInput::range('2020-01-01', '2030-01-07', 'from', 'to');

    expect(true)->toBeTrue();
});

it('refuses 3661 days as range_too_large naming to, with the counts as context', function () {
    $refused = FinanceRefusals::expect(FinanceRefusal::RangeTooLarge, fn () => StatementInput::range('2020-01-01', '2030-01-08', 'from', 'to'));

    expect($refused->field)->toBe('to')->and($refused->context)->toBe(['days' => 3661, 'max' => 3660]);
});

it('counts a leap-year span right', function () {
    // 2024-01-01 to 2033-12-31 is 3653 days: within the limit, so accepted.
    StatementInput::range('2024-01-01', '2033-12-31', 'from', 'to');

    $refused = FinanceRefusals::expect(FinanceRefusal::RangeTooLarge, fn () => StatementInput::range('2024-01-01', '2034-01-08', 'from', 'to'));

    expect($refused->context)->toBe(['days' => 3661, 'max' => 3660]);
});

// ---- branch (AC-10) -------------------------------------------------------

it('returns no filter for an absent branch', function () {
    expect(StatementInput::branch([]))->toBeNull()
        ->and(StatementInput::branch(['other' => 1]))->toBeNull();
});

it('folds a well-formed branch id to upper case', function () {
    expect(StatementInput::branch(['branch_id' => '01j8z9x3k4m5n6p7q8r9s0t1v2']))->toBe('01J8Z9X3K4M5N6P7Q8R9S0T1V2')
        ->and(StatementInput::branch(['branch_id' => '01J8Z9X3K4M5N6P7Q8R9S0T1V2']))->toBe('01J8Z9X3K4M5N6P7Q8R9S0T1V2');
});

it('refuses a present branch id that is not a ULID as invalid_branch naming the field', function (mixed $value) {
    $refused = FinanceRefusals::expect(FinanceRefusal::InvalidBranch, fn () => StatementInput::branch(['branch_id' => $value]));

    expect($refused->field)->toBe('branch_id');
})->with([
    'null, which is not "no filter"' => [null],
    'an empty string' => [''],
    'a number' => [123],
    'twenty-five characters' => ['01J8Z9X3K4M5N6P7Q8R9S0T1V'],
    'twenty-seven characters' => ['01J8Z9X3K4M5N6P7Q8R9S0T1V2X'],
    'not a ULID' => ['!!J8Z9X3K4M5N6P7Q8R9S0T1V2'],
    'an array' => [['01J8Z9X3K4M5N6P7Q8R9S0T1V2']],
    'a boolean' => [false],
]);

// ---- include_zero (AC-15) -------------------------------------------------

it('reads include_zero as a strict boolean, false when absent', function () {
    expect(StatementInput::includeZero([]))->toBeFalse()
        ->and(StatementInput::includeZero(['include_zero' => false]))->toBeFalse()
        ->and(StatementInput::includeZero(['include_zero' => true]))->toBeTrue();
});

it('refuses a non-boolean include_zero as validation naming the field', function (mixed $value) {
    $refused = FinanceRefusals::expect(FinanceRefusal::Validation, fn () => StatementInput::includeZero(['include_zero' => $value]));

    expect($refused->field)->toBe('include_zero');
})->with([
    'the string true' => ['true'],
    'one' => [1],
    'the string yes' => ['yes'],
    'null' => [null],
    'zero' => [0],
    'an array' => [[true]],
]);

// ---- page size (AC-29) ----------------------------------------------------

it('returns the default when the page size is absent and accepts 1 and the maximum', function () {
    expect(StatementInput::pageSize([], 50, 200))->toBe(50)
        ->and(StatementInput::pageSize(['page_size' => 1], 50, 200))->toBe(1)
        ->and(StatementInput::pageSize(['page_size' => 200], 50, 200))->toBe(200)
        ->and(StatementInput::pageSize(['page_size' => 17], 50, 200))->toBe(17);
});

it('refuses a page size that is not an integer from 1 to the maximum, never clamping', function (mixed $value) {
    $refused = FinanceRefusals::expect(FinanceRefusal::PageSizeInvalid, fn () => StatementInput::pageSize(['page_size' => $value], 50, 200));

    expect($refused->field)->toBe('page_size');
})->with([
    'a numeric string' => ['10'],
    'zero' => [0],
    'one over the maximum' => [201],
    'negative' => [-1],
    'a float with an integral value' => [2.0],
    'null' => [null],
    'a boolean' => [true],
]);

// ---- cursor (AC-29) -------------------------------------------------------

it('returns no cursor when none of its keys is present', function () {
    expect(StatementInput::cursor([]))->toBeNull()
        ->and(StatementInput::cursor(['page_size' => 5]))->toBeNull();
});

it('reads a whole cursor and folds the number to upper case', function () {
    expect(StatementInput::cursor(['after_entry_date' => '2026-02-10', 'after_number' => 'je-000007', 'after_line_no' => 2]))
        ->toBe(['date' => '2026-02-10', 'number' => 'JE-000007', 'line_no' => 2])
        ->and(StatementInput::cursor(['after_entry_date' => '2026-02-10', 'after_number' => 'JE 7~', 'after_line_no' => 200]))
        ->toBe(['date' => '2026-02-10', 'number' => 'JE 7~', 'line_no' => 200])
        ->and(StatementInput::cursor(['after_entry_date' => '2026-02-10', 'after_number' => str_repeat('a', 30), 'after_line_no' => 1]))
        ->toBe(['date' => '2026-02-10', 'number' => str_repeat('A', 30), 'line_no' => 1]);
});

it('refuses a partial or malformed cursor as cursor_invalid naming cursor', function (array $cursor) {
    $refused = FinanceRefusals::expect(FinanceRefusal::CursorInvalid, fn () => StatementInput::cursor($cursor));

    expect($refused->field)->toBe('cursor');
})->with([
    'the date alone' => [['after_entry_date' => '2026-02-10']],
    'the number alone' => [['after_number' => 'JE-000007']],
    'the line alone' => [['after_line_no' => 1]],
    'date and number' => [['after_entry_date' => '2026-02-10', 'after_number' => 'JE-000007']],
    'date and line' => [['after_entry_date' => '2026-02-10', 'after_line_no' => 1]],
    'number and line' => [['after_number' => 'JE-000007', 'after_line_no' => 1]],
    'a bad date' => [['after_entry_date' => '2026-02-30', 'after_number' => 'JE-000007', 'after_line_no' => 1]],
    'an empty number' => [['after_entry_date' => '2026-02-10', 'after_number' => '', 'after_line_no' => 1]],
    'a 31 character number' => [['after_entry_date' => '2026-02-10', 'after_number' => str_repeat('A', 31), 'after_line_no' => 1]],
    'a tab in the number' => [['after_entry_date' => '2026-02-10', 'after_number' => "JE\t7", 'after_line_no' => 1]],
    'a trailing newline in the number' => [['after_entry_date' => '2026-02-10', 'after_number' => "JE-000007\n", 'after_line_no' => 1]],
    'a non-ASCII number' => [['after_entry_date' => '2026-02-10', 'after_number' => "JE-\u{00E9}", 'after_line_no' => 1]],
    'line number zero' => [['after_entry_date' => '2026-02-10', 'after_number' => 'JE-000007', 'after_line_no' => 0]],
    'line number 201' => [['after_entry_date' => '2026-02-10', 'after_number' => 'JE-000007', 'after_line_no' => 201]],
    'line number as a string' => [['after_entry_date' => '2026-02-10', 'after_number' => 'JE-000007', 'after_line_no' => '3']],
    'a null number' => [['after_entry_date' => '2026-02-10', 'after_number' => null, 'after_line_no' => 1]],
    'a null date' => [['after_entry_date' => null, 'after_number' => 'JE-000007', 'after_line_no' => 1]],
]);

// ---- no free text in a refusal (AC-55) -----------------------------------

it('carries no input value in the message or context of any refusal', function () {
    $sentinel = STM_INPUT_SENTINEL;
    $attempts = [
        'date' => fn () => StatementInput::date($sentinel, 'from'),
        'date out of range' => fn () => StatementInput::date('1999-12-31', 'from'),
        'branch' => fn () => StatementInput::branch(['branch_id' => $sentinel]),
        'include_zero' => fn () => StatementInput::includeZero(['include_zero' => $sentinel]),
        'page_size' => fn () => StatementInput::pageSize(['page_size' => $sentinel], 50, 200),
        'cursor date' => fn () => StatementInput::cursor(['after_entry_date' => $sentinel, 'after_number' => $sentinel, 'after_line_no' => $sentinel]),
        'cursor number' => fn () => StatementInput::cursor(['after_entry_date' => '2026-02-10', 'after_number' => $sentinel.str_repeat('x', 30), 'after_line_no' => 1]),
        'range' => fn () => StatementInput::range('2026-02-01', '2026-01-31', 'from', 'to'),
        'too large' => fn () => StatementInput::range('2000-01-01', '2099-12-31', 'from', 'to'),
        'a key that is a long line with the sentinel' => fn () => StatementInput::keys(["bad\n".$sentinel.str_repeat('x', 200) => 1], ['as_at']),
    ];

    foreach ($attempts as $name => $attempt) {
        $refused = FinanceRefusals::capture($attempt);

        expect($refused)->toBeInstanceOf(FinanceRefused::class)
            ->and($refused->getMessage())->not->toContain($sentinel)
            ->and((string) $refused->field)->not->toContain($sentinel)
            ->and(json_encode($refused->context))->not->toContain($sentinel);
    }
});

it('echoes an unknown key only when it is a short plain name, and counts every other one without naming it', function () {
    $sentinel = STM_INPUT_SENTINEL;
    $long = str_repeat('a', 65);

    $mixed = FinanceRefusals::expect(FinanceRefusal::UnknownField, fn () => StatementInput::keys(
        ["bad\n".$sentinel => 1, 'status' => 2, $long => 3, 'Upper' => 4, 'page_2' => 5, 'as_at' => 6],
        ['as_at'],
    ));

    expect($mixed->field)->toBe('status')
        ->and($mixed->context)->toBe(['fields' => ['status', 'page_2'], 'unnamed' => 3])
        ->and(str_contains($mixed->getMessage(), 'status, page_2'))->toBeTrue()
        ->and(str_contains($mixed->getMessage(), $sentinel) || str_contains($mixed->getMessage(), $long))->toBeFalse();

    $none = FinanceRefusals::expect(FinanceRefusal::UnknownField, fn () => StatementInput::keys(["x\n" => 1, '' => 2, 7 => 3], ['as_at']));

    // An integer key is a plain name once cast; the empty key and the one with a newline are not.
    expect($none->field)->toBe('7')
        ->and($none->context)->toBe(['fields' => ['7'], 'unnamed' => 2]);

    $alone = FinanceRefusals::expect(FinanceRefusal::UnknownField, fn () => StatementInput::keys(["x\n" => 1], ['as_at']));

    expect($alone->field)->toBeNull()
        ->and($alone->context)->toBe(['fields' => [], 'unnamed' => 1]);

    $exact = FinanceRefusals::expect(FinanceRefusal::UnknownField, fn () => StatementInput::keys([str_repeat('b', 64) => 1], ['as_at']));

    expect($exact->context)->toBe(['fields' => [str_repeat('b', 64)]]);
});
