<?php

use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Kernel\Api\ErrorCatalogue;
use Flexipos\Notifications\Registry\NotificationsErrorCodes;

/*
|--------------------------------------------------------------------------
| T-040b step 27 - every refusal reason is a declared error code (B13; C-23)
|--------------------------------------------------------------------------
|
| `NotificationsErrorCodes` builds the declarations from
| `NotificationRefusal::cases()` through a `match` with no default arm, so a
| reason cannot ship undeclared. This file is the other half: the live
| catalogue, with every provider booted, holds each reason exactly once, under
| `notifications.<reason>`, with a 4xx or 5xx status, a non-empty message, and
| the status the rule of C-23 gives.
*/

it('declares every reason exactly once under notifications.<reason>, with a 4xx or 5xx status and a message', function () {
    /** @var ErrorCatalogue $catalogue */
    $catalogue = app(ErrorCatalogue::class);

    $declared = array_values(array_filter(
        array_map(static fn ($entry): string => $entry->code, $catalogue->all()),
        static fn (string $code): bool => str_starts_with($code, 'notifications.'),
    ));

    expect($declared)->toHaveCount(count(NotificationRefusal::cases()))
        ->and(array_unique($declared))->toHaveCount(count($declared));

    foreach (NotificationRefusal::cases() as $reason) {
        $code = 'notifications.'.$reason->value;

        expect($catalogue->has($code))->toBeTrue($code)
            ->and($catalogue->moduleOf($code))->toBe('notifications')
            ->and($catalogue->resolve($code)->status)->toBeGreaterThanOrEqual(400)->toBeLessThan(600)
            ->and($catalogue->resolve($code)->message)->not->toBe('');
    }
});

it('gives the fix-round and inbox reasons their statuses: delivery_corrupt 409, recipient_address_invalid 422, not_found 404', function () {
    /** @var ErrorCatalogue $catalogue */
    $catalogue = app(ErrorCatalogue::class);

    expect($catalogue->resolve('notifications.delivery_corrupt')->status)->toBe(409)
        ->and($catalogue->resolve('notifications.recipient_address_invalid')->status)->toBe(422)
        ->and($catalogue->resolve('notifications.not_found')->status)->toBe(404);
});

it('applies the status rule to every reason', function () {
    foreach (NotificationRefusal::cases() as $reason) {
        $status = NotificationsErrorCodes::statusFor($reason);
        $value = $reason->value;

        $expected = match (true) {
            $value === 'not_permitted' => 403,
            $value === 'not_found', str_ends_with($value, '_not_found') => 404,
            $value === 'encryption_unavailable' => 503,
            $value === 'credentials_undecryptable' => 500,
            str_ends_with($value, '_exists'), str_starts_with($value, 'already_'),
            in_array($value, ['channel_already_active', 'config_active', 'invalid_transition', 'delivery_expired', 'idempotency_key_conflict', 'delivery_corrupt'], true) => 409,
            default => 422,
        };

        expect($status)->toBe($expected, $value);
    }
});

it('derives the message from the reason, never from an exception', function () {
    expect(NotificationsErrorCodes::messageFor(NotificationRefusal::DeliveryCorrupt))->toBe('Delivery corrupt.')
        ->and(NotificationsErrorCodes::messageFor(NotificationRefusal::NotFound))->toBe('Not found.');
});
