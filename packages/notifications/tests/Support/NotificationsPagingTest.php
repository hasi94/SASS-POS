<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Support;

use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Notifications\Support\Cursor;
use Flexipos\Notifications\Support\NotificationsSettings;
use Flexipos\Notifications\Support\PageSize;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-040 plan step 11 - paging helpers (AC-37, AC-69, AC-91)
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

it('round-trips a cursor of one or more parts, whatever characters they hold', function (array $parts) {
    $cursor = Cursor::encode($parts);

    expect($cursor)->toMatch('/\A[A-Za-z0-9_-]+\z/')
        ->and(Cursor::decode($cursor, count($parts)))->toBe($parts);
})->with([
    'one part' => [['01HZZZZZZZZZZZZZZZZZZZZZZZ']],
    'three parts' => [['order.receipt', 'email', 'en-GB']],
    'awkward characters' => [['a/b+c=', 'ünï', '100%_\\']],
    'a number as text' => [['42']],
]);

it('treats no cursor as the first page', function () {
    expect(Cursor::decode(null, 2))->toBeNull();
});

it('refuses a cursor that is not one this class produced, as cursor_invalid (AC-91)', function (mixed $bad, int $parts) {
    $refused = NotificationsRefusals::capture(fn () => Cursor::decode($bad, $parts));

    expect($refused->reason)->toBe(NotificationRefusal::CursorInvalid)
        ->and($refused->field)->toBe('cursor');
})->with([
    'not a string' => [5, 1],
    'an empty string' => ['', 1],
    'not base64' => ['!!!', 1],
    'base64 of text that is not json' => [rtrim(strtr(base64_encode('not json'), '+/', '-_'), '='), 1],
    'json that is not a list' => [rtrim(strtr(base64_encode('{"a":"b"}'), '+/', '-_'), '='), 1],
    'json of the wrong length' => [rtrim(strtr(base64_encode('["a","b"]'), '+/', '-_'), '='), 1],
    'json holding a non-string part' => [rtrim(strtr(base64_encode('[5]'), '+/', '-_'), '='), 1],
    'a part that is empty' => [rtrim(strtr(base64_encode('[""]'), '+/', '-_'), '='), 1],
    'standard base64 with padding' => [base64_encode('["a"]'), 1],
    'too long' => [str_repeat('A', 2000), 1],
]);

it('reads the default page size and refuses, never clamps, anything outside 1 to the maximum (AC-37)', function () {
    $settings = app(NotificationsSettings::class);

    expect(PageSize::resolve(null, $settings))->toBe(25)
        ->and(PageSize::resolve(1, $settings))->toBe(1)
        ->and(PageSize::resolve(100, $settings))->toBe(100);

    foreach ([0, 101, -1, '5', 5.0, 5.5, true, [], 'x'] as $bad) {
        $refused = NotificationsRefusals::capture(fn () => PageSize::resolve($bad, $settings));

        expect($refused->reason)->toBe(NotificationRefusal::PageSizeInvalid)
            ->and($refused->field)->toBe('limit');
    }
});

it('follows the configured maximum, not a literal', function () {
    config()->set('notifications.max_page_size', 40);

    $settings = app(NotificationsSettings::class);

    expect(PageSize::resolve(40, $settings))->toBe(40);
    NotificationsRefusals::expect(NotificationRefusal::PageSizeInvalid, fn () => PageSize::resolve(41, $settings));
});
