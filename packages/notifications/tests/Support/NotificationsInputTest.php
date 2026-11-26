<?php

namespace Flexipos\Notifications\Tests\Support;

use Flexipos\Contracts\Notifications\Channel;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Notifications\Support\Fields;
use Flexipos\Notifications\Support\Input;
use RuntimeException;

/*
|--------------------------------------------------------------------------
| Strict input parsing (T-040 plan step 5; AC-13, AC-14, AC-15)
|--------------------------------------------------------------------------
|
| Pure datasets: no database, no container. Each refusal is pinned by its
| reason, because "it threw" would also pass for a TypeError. Nothing here
| trims or coerces: that is the point of the file.
*/

/**
 * Run a parse that must refuse, and return what it refused with.
 */
function notificationsRefusalOf(callable $parse): NotificationRefused
{
    try {
        $parse();
    } catch (NotificationRefused $refused) {
        return $refused;
    }

    throw new RuntimeException('The input was accepted but should have been refused.');
}

// ---- enum (AC-13) -----------------------------------------------------------

it('accepts a value that is exactly one of the documented ones', function () {
    expect(Input::enum('email', Channel::class, 'channel'))->toBe(Channel::Email)
        ->and(Input::enum('in_app', Channel::class, 'channel'))->toBe(Channel::InApp);
});

it('refuses a near-miss of an enum value and never coerces it', function (mixed $submitted) {
    $refused = notificationsRefusalOf(fn () => Input::enum($submitted, Channel::class, 'channel'));

    expect($refused->reason)->toBe(NotificationRefusal::Validation)
        ->and($refused->field)->toBe('channel');
})->with([
    'capitalised' => ['Email'],
    'upper case' => ['EMAIL'],
    'leading space' => [' email'],
    'trailing space' => ['email '],
    'trailing newline' => ["email\n"],
    'an integer' => [1],
    'a boolean' => [true],
    'null' => [null],
    'a list holding the value' => [['email']],
    'empty' => [''],
]);

// ---- flag (AC-13) -----------------------------------------------------------

it('accepts a JSON boolean and nothing else', function () {
    expect(Input::flag(true, 'is_active'))->toBeTrue()
        ->and(Input::flag(false, 'is_active'))->toBeFalse();
});

it('refuses every non-boolean flag, never coercing it', function (mixed $submitted) {
    $refused = notificationsRefusalOf(fn () => Input::flag($submitted, 'is_active'));

    expect($refused->reason)->toBe(NotificationRefusal::Validation)
        ->and($refused->field)->toBe('is_active');
})->with([
    'the string true' => ['true'],
    'the string false' => ['false'],
    'one' => [1],
    'zero' => [0],
    'null' => [null],
    'a list' => [[true]],
]);

// ---- id ---------------------------------------------------------------------

it('folds a ULID to upper case and refuses anything that is not one', function () {
    expect(Input::id('01jabcdefghjkmnpqrstvwxyz0', 'recipient_id'))->toBe('01JABCDEFGHJKMNPQRSTVWXYZ0');

    foreach (['', 'abc', "01JABCDEFGHJKMNPQRSTVWXYZ0\n", '01JABCDEFGHJKMNPQRSTVWXYZ00', 12, null] as $bad) {
        $refused = notificationsRefusalOf(fn () => Input::id($bad, 'recipient_id'));

        expect($refused->reason)->toBe(NotificationRefusal::Validation)
            ->and($refused->field)->toBe('recipient_id');
    }
});

// ---- string (AC-14) ---------------------------------------------------------

it('keeps a string byte for byte: it is never trimmed or truncated', function () {
    expect(Input::string(' Shop ', 1, 50, 'from_address'))->toBe(' Shop ')
        ->and(Input::string('é', 1, 1, 'f'))->toBe('é');
});

it('counts characters, not bytes, at both ends of the range', function () {
    expect(Input::string(str_repeat('é', 50), 1, 50, 'f'))->toBe(str_repeat('é', 50));

    $refused = notificationsRefusalOf(fn () => Input::string(str_repeat('é', 51), 1, 50, 'f'));

    expect($refused->reason)->toBe(NotificationRefusal::Validation)
        ->and($refused->field)->toBe('f');
});

it('refuses a string outside its range, with a control character, or that is not UTF-8', function (mixed $submitted) {
    expect(fn () => Input::string($submitted, 1, 50, 'f'))->toThrow(NotificationRefused::class);
})->with([
    'empty' => [''],
    'fifty-one characters' => [str_repeat('a', 51)],
    'a bell' => ["A\x07"],
    'a newline' => ["Shop\n"],
    'a carriage return' => ["Shop\r"],
    'a tab' => ["Sh\top"],
    'a NUL' => ["Sh\0op"],
    'invalid UTF-8' => ["Sh\xC3\x28"],
    'an integer' => [5],
    'null' => [null],
]);

it('allows an empty string where the minimum is zero', function () {
    expect(Input::string('', 0, 5, 'f'))->toBe('');
});

// ---- integer (AC-15) --------------------------------------------------------

it('accepts a whole number inside its range', function (int $value) {
    expect(Input::integer($value, 1, 1000000, 'daily_limit'))->toBe($value);
})->with([
    'the minimum' => [1],
    'the maximum' => [1000000],
    'between' => [500],
]);

it('refuses every number that is not a whole number in range', function (mixed $submitted) {
    $refused = notificationsRefusalOf(fn () => Input::integer($submitted, 1, 1000000, 'daily_limit'));

    expect($refused->reason)->toBe(NotificationRefusal::Validation)
        ->and($refused->field)->toBe('daily_limit');
})->with([
    'zero' => [0],
    'negative' => [-1],
    'a fraction' => [1.5],
    'a whole float' => [5.0],
    'a numeric string' => ['5'],
    'over the maximum' => [1000001],
    'a boolean' => [true],
    'null' => [null],
]);

// ---- Fields::only -----------------------------------------------------------

it('lets a body through when every key is allowed', function () {
    Fields::only(['a' => 1, 'b' => 2], ['a', 'b', 'c']);

    expect(true)->toBeTrue();
});

it('names every offending key together, in the order the body gave them', function () {
    $refused = notificationsRefusalOf(fn () => Fields::only(['a' => 1, 'z' => 2, 'y' => 3], ['a']));

    expect($refused->reason)->toBe(NotificationRefusal::Validation)
        ->and($refused->context)->toBe(['fields' => ['z', 'y']])
        ->and($refused->getMessage())->toContain('z, y');
});

it('refuses with a given reason when the whole set is immutable', function () {
    $refused = notificationsRefusalOf(
        fn () => Fields::only(['key' => 'x', 'body' => 'y', 'nope' => 1], ['body'], reason: NotificationRefusal::NotUpdatableHere),
    );

    expect($refused->reason)->toBe(NotificationRefusal::NotUpdatableHere)
        ->and($refused->context)->toBe(['fields' => ['key', 'nope']]);
});

it('upgrades the refusal to not_updatable_here when a not-updatable key is among the offenders', function () {
    $alone = notificationsRefusalOf(fn () => Fields::only(['is_active' => true], ['a'], notUpdatable: ['is_active']));
    $mixed = notificationsRefusalOf(fn () => Fields::only(['id' => 1, 'is_active' => true], ['a'], notUpdatable: ['is_active']));
    $without = notificationsRefusalOf(fn () => Fields::only(['id' => 1], ['a'], notUpdatable: ['is_active']));

    expect($alone->reason)->toBe(NotificationRefusal::NotUpdatableHere)
        ->and($mixed->reason)->toBe(NotificationRefusal::NotUpdatableHere)
        ->and($mixed->context)->toBe(['fields' => ['id', 'is_active']])
        ->and($without->reason)->toBe(NotificationRefusal::Validation);
});
