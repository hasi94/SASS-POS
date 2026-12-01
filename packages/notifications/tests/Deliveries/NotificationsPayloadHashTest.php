<?php

namespace Flexipos\Notifications\Tests\Deliveries;

use Flexipos\Contracts\Notifications\NotificationRequest;
use Flexipos\Notifications\Deliveries\PayloadHash;

/*
|--------------------------------------------------------------------------
| The idempotency hashes (T-040 plan step 8; AC-56, D-39, D-43)
|--------------------------------------------------------------------------
|
| Pure. The payload hash covers every request field except the key and the
| source event, in a canonical form, so "same effective inputs" is a string
| comparison.
*/

const NOTIFICATIONS_HASH_ULID = '01JABCDEFGHJKMNPQRSTVWXYZ0';

/**
 * @param  array<string, mixed>  $overrides
 */
function notificationsHashRequest(array $overrides = []): NotificationRequest
{
    $fields = array_merge([
        'templateKey' => 'order.receipt',
        'channel' => 'in_app',
        'locale' => 'en',
        'recipientType' => 'employee',
        'recipientId' => NOTIFICATIONS_HASH_ULID,
        'category' => 'system',
        'variables' => ['name' => 'Ada', 'total' => 12],
        'idempotencyKey' => 'key-1',
        'sourceEventId' => null,
        'priority' => 'high',
        'data' => ['b' => 2, 'a' => 1],
        'actionUrl' => '/orders/1',
    ], $overrides);

    return new NotificationRequest(...$fields);
}

it('is 64 lower-case hex characters', function () {
    expect(PayloadHash::of(notificationsHashRequest()))->toMatch('/\A[0-9a-f]{64}\z/');
});

it('ignores the order of keys in variables and data, at any depth of the map', function () {
    $a = notificationsHashRequest(['variables' => ['name' => 'Ada', 'total' => 12], 'data' => ['a' => 1, 'b' => 2]]);
    $b = notificationsHashRequest(['variables' => ['total' => 12, 'name' => 'Ada'], 'data' => ['b' => 2, 'a' => 1]]);

    expect(PayloadHash::of($a))->toBe(PayloadHash::of($b));
});

it('keeps the order of a list, because it is meaningful', function () {
    $a = notificationsHashRequest(['data' => ['tags' => ['x', 'y']]]);
    $b = notificationsHashRequest(['data' => ['tags' => ['y', 'x']]]);

    expect(PayloadHash::of($a))->not->toBe(PayloadHash::of($b));
});

it('does not change when only the idempotency key or the source event changes', function () {
    $base = PayloadHash::of(notificationsHashRequest());

    expect(PayloadHash::of(notificationsHashRequest(['idempotencyKey' => 'another-key'])))->toBe($base)
        ->and(PayloadHash::of(notificationsHashRequest(['sourceEventId' => NOTIFICATIONS_HASH_ULID])))->toBe($base);
});

it('changes when any other request field changes', function (string $field, mixed $changed) {
    $base = PayloadHash::of(notificationsHashRequest());

    expect(PayloadHash::of(notificationsHashRequest([$field => $changed])))->not->toBe($base);
})->with([
    'template key' => ['templateKey', 'order.refund'],
    'channel' => ['channel', 'email'],
    'locale' => ['locale', 'si'],
    'recipient type' => ['recipientType', 'customer'],
    'recipient id' => ['recipientId', '01JABCDEFGHJKMNPQRSTVWXYZ1'],
    'category' => ['category', 'marketing'],
    'variables value' => ['variables', ['name' => 'Bob', 'total' => 12]],
    'variables key' => ['variables', ['nme' => 'Ada', 'total' => 12]],
    'variables type, an integer against its string' => ['variables', ['name' => 'Ada', 'total' => '12']],
    'priority' => ['priority', 'low'],
    'priority absent' => ['priority', null],
    'data value' => ['data', ['b' => 2, 'a' => 3]],
    'data absent' => ['data', null],
    'action url' => ['actionUrl', '/orders/2'],
    'action url absent' => ['actionUrl', null],
]);

it('reads an omitted locale as the default locale, so omitting it and saying en are the same request', function () {
    expect(PayloadHash::of(notificationsHashRequest(['locale' => null])))->toBe(PayloadHash::of(notificationsHashRequest(['locale' => 'en'])))
        ->and(PayloadHash::of(notificationsHashRequest(['locale' => null])))->not->toBe(PayloadHash::of(notificationsHashRequest(['locale' => 'si'])));
});

it('reads an omitted in-app priority as the default, so omitting it and saying normal are the same request (AC-56, RULING-1)', function () {
    expect(PayloadHash::of(notificationsHashRequest(['priority' => null])))->toBe(PayloadHash::of(notificationsHashRequest(['priority' => 'normal'])))
        ->and(PayloadHash::of(notificationsHashRequest(['priority' => null])))->not->toBe(PayloadHash::of(notificationsHashRequest(['priority' => 'high'])));
});

it('leaves an omitted priority omitted on a channel that takes none', function () {
    $omitted = ['channel' => 'email', 'recipientType' => 'customer', 'priority' => null, 'data' => null, 'actionUrl' => null];

    expect(PayloadHash::of(notificationsHashRequest($omitted)))->not->toBe(PayloadHash::of(notificationsHashRequest(['priority' => 'normal'] + $omitted)));
});

it('tells an empty data object from no data at all', function () {
    expect(PayloadHash::of(notificationsHashRequest(['data' => []])))->not->toBe(PayloadHash::of(notificationsHashRequest(['data' => null])));
});

it('does not read two different fields as one when their values are swapped', function () {
    $a = notificationsHashRequest(['templateKey' => 'a', 'category' => 'system']);
    $b = notificationsHashRequest(['templateKey' => 'system', 'category' => 'a']);

    expect(PayloadHash::of($a))->not->toBe(PayloadHash::of($b));
});

it('keeps non-ASCII and slashes readable and stable', function () {
    $a = notificationsHashRequest(['variables' => ['name' => 'Zoë/你好']]);

    expect(PayloadHash::of($a))->toBe(PayloadHash::of(notificationsHashRequest(['variables' => ['name' => 'Zoë/你好']])));
});

// ---- the key digest (AC-56, D-39) -------------------------------------------

it('digests the key by its bytes, so a and A are different keys', function () {
    expect(PayloadHash::keyDigest('a'))->not->toBe(PayloadHash::keyDigest('A'))
        ->and(PayloadHash::keyDigest('key'))->toBe(hash('sha256', 'key'))
        ->and(PayloadHash::keyDigest('key'))->toMatch('/\A[0-9a-f]{64}\z/')
        ->and(PayloadHash::keyDigest('key '))->not->toBe(PayloadHash::keyDigest('key'));
});

// ---- the key itself (AC-56) -------------------------------------------------

it('accepts a key of 1 to 100 printable ASCII characters', function (string $key) {
    expect(PayloadHash::validKey($key))->toBeTrue();
})->with([
    'one character' => ['k'],
    'a hundred characters' => [str_repeat('k', 100)],
    'punctuation and spaces inside' => ['order #1 / retry-2_x.y'],
    'case is kept' => ['Key'],
]);

it('refuses a key that is empty, too long, or holds a control or non-ASCII byte', function (mixed $key) {
    expect(PayloadHash::validKey($key))->toBeFalse();
})->with([
    'empty' => [''],
    'a hundred and one characters' => [str_repeat('k', 101)],
    'a newline' => ["key\n"],
    'a tab' => ["ke\ty"],
    'a NUL' => ["ke\0y"],
    'DEL' => ["ke\x7Fy"],
    'non-ASCII' => ['clé'],
    'a no-break space' => ["a\u{00A0}b"],
    'an integer' => [5],
    'null' => [null],
]);
