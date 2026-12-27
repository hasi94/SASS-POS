<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Drivers;

use Flexipos\Contracts\Notifications\Channel;
use Flexipos\Contracts\Notifications\CredentialField;
use Flexipos\Contracts\Notifications\DriverCredentials;
use Flexipos\Contracts\Notifications\OutboundMessage;
use Flexipos\Contracts\Notifications\SendOutcome;
use Flexipos\Notifications\Drivers\LogDriver;
use Flexipos\Notifications\Tests\Support\SpyLogger;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-040 plan step 10 - the log driver (AC-6, AC-8, AC-18)
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

const NOTIFICATIONS_LOG_SENTINEL = 'SANDBOX-T040-NOT-A-SECRET-log';

function notificationsOutbound(string $address = 'jane.doe@example.com', ?string $subject = 'A private subject', string $body = 'A private body'): OutboundMessage
{
    return new OutboundMessage('42', 'order.receipt', $address, $subject, $body, 'shop@example.com');
}

it('writes exactly one structured line with five context keys and a masked recipient (AC-8)', function () {
    $logger = new SpyLogger;
    $driver = new LogDriver(Channel::Email, $logger);

    $driver->send(notificationsOutbound(), new DriverCredentials(['sandbox_token' => NOTIFICATIONS_LOG_SENTINEL]));

    expect($logger->records)->toHaveCount(1);

    $context = $logger->records[0]['context'];

    expect(array_keys($context))->toBe(['delivery_id', 'channel', 'provider', 'template_key', 'recipient'])
        ->and($context)->toBe([
            'delivery_id' => '42',
            'channel' => 'email',
            'provider' => 'log',
            'template_key' => 'order.receipt',
            'recipient' => 'j***@example.com',
        ])
        ->and($logger->records[0]['level'])->toBe('info');
});

it('never logs the subject, the body, the sender, the credentials or the unmasked address (AC-8, AC-20)', function () {
    $logger = new SpyLogger;

    (new LogDriver(Channel::Email, $logger))->send(
        notificationsOutbound(),
        new DriverCredentials(['sandbox_token' => NOTIFICATIONS_LOG_SENTINEL]),
    );

    $dump = $logger->dump();

    foreach (['A private subject', 'A private body', NOTIFICATIONS_LOG_SENTINEL, 'jane.doe@example.com', 'jane.doe', 'shop@example.com'] as $secret) {
        expect($dump)->not->toContain($secret);
    }
});

it('masks a phone number to three stars and its last two digits (AC-8)', function () {
    $logger = new SpyLogger;

    (new LogDriver(Channel::Sms, $logger))->send(notificationsOutbound('+94 77 123 4567', null), new DriverCredentials([]));

    expect($logger->records[0]['context']['recipient'])->toBe('***67')
        ->and($logger->dump())->not->toContain('1234567')
        ->and($logger->records[0]['context']['channel'])->toBe('sms');
});

it('returns accepted with the reference log:<delivery id> and no error (AC-8)', function () {
    $result = (new LogDriver(Channel::Email, new SpyLogger))->send(notificationsOutbound(), new DriverCredentials([]));

    expect($result->outcome)->toBe(SendOutcome::Accepted)
        ->and($result->providerRef)->toBe('log:42')
        ->and($result->errorCode)->toBeNull()
        ->and($result->errorMessage)->toBeNull();
});

it('serves the channel and provider it was built for and declares exactly one optional sandbox_token (AC-6, AC-18)', function (Channel $channel) {
    $driver = new LogDriver($channel, new SpyLogger);

    expect($driver->channel())->toBe($channel)
        ->and($driver->provider())->toBe('log')
        ->and($driver->credentialFields())->toEqual([new CredentialField('sandbox_token', false)]);
})->with([
    'email' => [Channel::Email],
    'sms' => [Channel::Sms],
    'whatsapp' => [Channel::Whatsapp],
    'push' => [Channel::Push],
]);

it('is built once per outbound channel, and for no other (AC-7, D-58)', function () {
    $drivers = LogDriver::forEachChannel(app());

    expect(array_map(static fn (LogDriver $d): string => $d->channel()->value, $drivers))->toBe(['email', 'sms', 'whatsapp', 'push']);
});
