<?php

namespace Flexipos\Notifications\Tests\Rendering;

use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Notifications\Rendering\VariableRules;
use Flexipos\Notifications\Rendering\VariableType;
use RuntimeException;

/*
|--------------------------------------------------------------------------
| Variable values (T-040 plan step 7; AC-39, AC-40, AC-43)
|--------------------------------------------------------------------------
|
| Pure datasets. A value is checked against the type its template declared,
| and a refusal names every failing variable at once.
*/

/**
 * @param  array<string, array{type: string, required: bool, max_length: int}>  $declared
 * @param  array<array-key, mixed>  $values
 */
function notificationsVariableRefusalOf(array $declared, array $values): NotificationRefused
{
    try {
        VariableRules::validate($declared, $values);
    } catch (NotificationRefused $refused) {
        return $refused;
    }

    throw new RuntimeException('The values were accepted but should have been refused.');
}

/**
 * @return array<string, array{type: string, required: bool, max_length: int}>
 */
function notificationsDeclared(): array
{
    return [
        'name' => ['type' => 'string', 'required' => true, 'max_length' => 200],
        'total' => ['type' => 'number', 'required' => true, 'max_length' => 200],
        'due' => ['type' => 'date', 'required' => false, 'max_length' => 200],
        'link' => ['type' => 'url', 'required' => false, 'max_length' => 500],
    ];
}

// ---- number (AC-40) ---------------------------------------------------------

it('accepts a number as a JSON integer or an exact decimal string, and renders it as text', function (mixed $value, string $text) {
    expect(VariableRules::accept(VariableType::Number, 200, $value))->toBe($text);
})->with([
    'an integer' => [12, '12'],
    'a negative decimal string' => ['-3.1415', '-3.1415'],
    'zero' => [0, '0'],
    'a negative integer' => [-7, '-7'],
    'eighteen digits' => ['123456789012345678', '123456789012345678'],
    'eighteen digits and four decimals' => ['123456789012345678.1234', '123456789012345678.1234'],
    'an integer string' => ['42', '42'],
    'the largest integer of eighteen digits' => [999999999999999999, '999999999999999999'],
]);

it('refuses a number that is a float, an exponent, over-precise or too long', function (mixed $value) {
    expect(VariableRules::accept(VariableType::Number, 200, $value))->toBeNull();
})->with([
    'a float' => [1.5],
    'a whole float' => [2.0],
    'an exponent' => ['1e3'],
    'five decimals' => ['1.12345'],
    'nineteen digits as a string' => ['1234567890123456789'],
    'nineteen digits as an integer' => [1234567890123456789],
    'a leading space' => [' 5'],
    'a trailing space' => ['5 '],
    'a trailing newline' => ["5\n"],
    'a leading dot' => ['.5'],
    'a trailing dot' => ['5.'],
    'a plus sign' => ['+5'],
    'empty' => [''],
    'hex' => ['0x10'],
]);

// ---- date (AC-40) -----------------------------------------------------------

it('accepts a real calendar date in strict Y-m-d', function (string $date) {
    expect(VariableRules::accept(VariableType::Date, 200, $date))->toBe($date);
})->with([['2028-02-29'], ['2026-12-31'], ['0001-01-01']]);

it('refuses a date that is not real or not in strict form', function (mixed $date) {
    expect(VariableRules::accept(VariableType::Date, 200, $date))->toBeNull();
})->with([
    'a rolled-over date' => ['2026-02-30'],
    'a non-leap February 29' => ['2027-02-29'],
    'month 13' => ['2026-13-01'],
    'single digits' => ['2026-1-1'],
    'a trailing space' => ['2026-01-01 '],
    'a trailing newline' => ["2026-01-01\n"],
    'a time part' => ['2026-01-01T00:00:00'],
    'an integer' => [20260101],
    'empty' => [''],
]);

// ---- url (AC-40, AC-43) -----------------------------------------------------

it('accepts an absolute https URL', function (string $url) {
    expect(VariableRules::accept(VariableType::Url, 1000, $url))->toBe($url);
})->with([
    'plain' => ['https://example.com'],
    'with a path and query' => ['https://example.com/path?x=1&y=2#top'],
    'with a port' => ['https://example.com:8443/x'],
    'an at sign in the path is not user-info' => ['https://example.com/a@b'],
    'an at sign in the query is not user-info' => ['https://example.com/?to=a@b.com'],
    'exactly 500 characters' => ['https://example.com/'.str_repeat('a', 480)],
]);

it('refuses a URL that is not https, has user-info, whitespace, a control character or is too long', function (mixed $url) {
    expect(VariableRules::accept(VariableType::Url, 1000, $url))->toBeNull();
})->with([
    'http' => ['http://example.com'],
    'javascript' => ['javascript:alert(1)'],
    'data' => ['data:text/html,x'],
    'a relative path' => ['/path'],
    'a bare host' => ['example.com'],
    'user and password' => ['https://u:p@h.example'],
    'user only' => ['https://u@h.example'],
    'a space in the host' => ['https://exa mple.com'],
    'a trailing newline' => ["https://example.com/\n"],
    'a tab' => ["https://example.com/\t"],
    'a bell' => ["https://example.com/\x07"],
    'upper-case scheme' => ['HTTPS://example.com'],
    'no host' => ['https://'],
    'an empty host' => ['https:///path'],
    'a user-info marker right after the scheme' => ['https://@example.com'],
    'a no-break space' => ["https://example.com/\u{00A0}x"],
    '501 characters' => ['https://example.com/'.str_repeat('a', 481)],
    'an integer' => [5],
]);

it('applies the declared max_length to a URL below the 500 cap', function () {
    $url = 'https://example.com/'.str_repeat('a', 30);

    expect(VariableRules::accept(VariableType::Url, 50, $url))->toBe($url)
        ->and(VariableRules::accept(VariableType::Url, 49, $url))->toBeNull();
});

// ---- string (AC-40) ---------------------------------------------------------

it('accepts a string up to max_length characters, counting characters', function () {
    expect(VariableRules::accept(VariableType::String, 5, 'abcde'))->toBe('abcde')
        ->and(VariableRules::accept(VariableType::String, 5, 'ééééé'))->toBe('ééééé')
        ->and(VariableRules::accept(VariableType::String, 5, ''))->toBe('')
        ->and(VariableRules::accept(VariableType::String, 5, "tab\there"))->toBeNull()
        ->and(VariableRules::accept(VariableType::String, 5, 'abcdef'))->toBeNull()
        ->and(VariableRules::accept(VariableType::String, 5, 'éééééé'))->toBeNull();
});

it('keeps a string value exactly as given: it is not trimmed', function () {
    expect(VariableRules::accept(VariableType::String, 50, '  Ada Lovelace  '))->toBe('  Ada Lovelace  ');
});

it('refuses a string with a NUL, invalid UTF-8, or that is not a string', function (mixed $value) {
    expect(VariableRules::accept(VariableType::String, 200, $value))->toBeNull();
})->with([
    'a NUL' => ["a\0b"],
    'invalid UTF-8' => ["a\xC3\x28"],
    'an integer' => [5],
    'a float' => [1.5],
]);

it('refuses arrays, objects, null and booleans for every type', function (VariableType $type, mixed $value) {
    expect(VariableRules::accept($type, 200, $value))->toBeNull();
})->with(function () {
    foreach (VariableType::cases() as $type) {
        foreach (['an array' => [['x']], 'an empty array' => [[]], 'an object' => [new \stdClass], 'null' => [null], 'true' => [true], 'false' => [false]] as $label => $value) {
            yield $type->value.' / '.$label => [$type, $value[0]];
        }
    }
});

// ---- validating a whole request (AC-39) ------------------------------------

it('returns the supplied values as text, ready to render', function () {
    $values = VariableRules::validate(notificationsDeclared(), ['name' => 'Ada', 'total' => 1250, 'due' => '2026-03-01']);

    expect($values)->toBe(['name' => 'Ada', 'total' => '1250', 'due' => '2026-03-01']);
});

it('lets an optional variable be absent', function () {
    expect(VariableRules::validate(notificationsDeclared(), ['name' => 'Ada', 'total' => 1]))->toBe(['name' => 'Ada', 'total' => '1']);
});

it('names every missing variable', function () {
    $refused = notificationsVariableRefusalOf(notificationsDeclared(), []);

    expect($refused->reason)->toBe(NotificationRefusal::MissingVariable)
        ->and($refused->field)->toBe('variables')
        ->and($refused->context)->toBe(['missing' => ['name', 'total'], 'unknown' => [], 'invalid' => []]);
});

it('names every unknown variable, so a typo is caught loudly', function () {
    $refused = notificationsVariableRefusalOf(notificationsDeclared(), ['name' => 'A', 'total' => 1, 'nmae' => 'x', 'extra' => 1]);

    expect($refused->reason)->toBe(NotificationRefusal::UnknownVariable)
        ->and($refused->context)->toBe(['missing' => [], 'unknown' => ['nmae', 'extra'], 'invalid' => []]);
});

it('names every invalid variable', function () {
    $refused = notificationsVariableRefusalOf(notificationsDeclared(), ['name' => ['x'], 'total' => 1.5, 'due' => '2026-02-30']);

    expect($refused->reason)->toBe(NotificationRefusal::InvalidVariable)
        ->and($refused->context)->toBe(['missing' => [], 'unknown' => [], 'invalid' => ['name', 'total', 'due']]);
});

it('reports all three kinds in one refusal, led by the first kind that failed', function () {
    $refused = notificationsVariableRefusalOf(notificationsDeclared(), ['total' => 'abc', 'ghost' => 1]);

    expect($refused->reason)->toBe(NotificationRefusal::MissingVariable)
        ->and($refused->context)->toBe(['missing' => ['name'], 'unknown' => ['ghost'], 'invalid' => ['total']]);
});

it('treats an explicit null for an optional variable as invalid, not as absent', function () {
    $refused = notificationsVariableRefusalOf(notificationsDeclared(), ['name' => 'A', 'total' => 1, 'due' => null]);

    expect($refused->context['invalid'])->toBe(['due']);
});

it('refuses a variable name that is not a string key as unknown', function () {
    $refused = notificationsVariableRefusalOf(notificationsDeclared(), ['name' => 'A', 'total' => 1, 0 => 'x']);

    expect($refused->context['unknown'])->toBe(['0']);
});

it('puts no submitted value into a refusal message or context', function () {
    $secret = 'SENTINEL-VALUE-123';
    $refused = notificationsVariableRefusalOf(notificationsDeclared(), ['name' => $secret.str_repeat('x', 300), 'total' => 1]);

    expect($refused->getMessage())->not->toContain($secret)
        ->and(json_encode($refused->context))->not->toContain($secret);
});
