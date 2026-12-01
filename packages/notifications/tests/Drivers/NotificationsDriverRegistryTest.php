<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Drivers;

use Flexipos\Contracts\Notifications\Channel;
use Flexipos\Contracts\Notifications\ChannelDriver;
use Flexipos\Contracts\Notifications\DeclaresChannelDrivers;
use Flexipos\Notifications\Drivers\DriverRegistry;
use Flexipos\Notifications\Drivers\LogDriver;
use Flexipos\Notifications\Drivers\NullDriver;
use Flexipos\Notifications\NotificationsServiceProvider;
use Flexipos\Notifications\Tests\Support\FixtureDriverProvider;
use Flexipos\Notifications\Tests\Support\FixtureEmailLogDriver;
use LogicException;
use stdClass;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-040 plan step 10 - the driver registry (AC-4, AC-7)
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

function notificationsRegistry(): DriverRegistry
{
    /** @var DriverRegistry $registry */
    $registry = app(DriverRegistry::class);

    return $registry;
}

it('is declared by the notifications provider, which implements the sweep contract (AC-4)', function () {
    expect(app()->getProviders(DeclaresChannelDrivers::class))->not->toBe([])
        ->and(app()->getProvider(NotificationsServiceProvider::class))->toBeInstanceOf(DeclaresChannelDrivers::class);
});

it('resolves a driver by channel and provider, for the log and null pair on every outbound channel (AC-7)', function (Channel $channel) {
    $log = notificationsRegistry()->resolve($channel, 'log');
    $null = notificationsRegistry()->resolve($channel, 'null');

    expect($log)->toBeInstanceOf(LogDriver::class)
        ->and($log?->channel())->toBe($channel)
        ->and($null)->toBeInstanceOf(NullDriver::class)
        ->and($null?->channel())->toBe($channel);
})->with([
    'email' => [Channel::Email],
    'sms' => [Channel::Sms],
    'whatsapp' => [Channel::Whatsapp],
    'push' => [Channel::Push],
]);

it('holds exactly eight drivers and no other (AC-4: no real provider ships)', function () {
    $pairs = array_map(
        static fn (ChannelDriver $driver): string => $driver->channel()->value.'/'.$driver->provider(),
        notificationsRegistry()->all(),
    );
    sort($pairs);

    expect($pairs)->toBe([
        'email/log', 'email/null', 'push/log', 'push/null', 'sms/log', 'sms/null', 'whatsapp/log', 'whatsapp/null',
    ]);
});

it('returns none for an unregistered pair, for in_app and for webhook (AC-7, AC-11)', function (Channel $channel, string $provider) {
    expect(notificationsRegistry()->resolve($channel, $provider))->toBeNull();
})->with([
    'an unknown provider' => [Channel::Email, 'acme_mail'],
    'a provider in the wrong case' => [Channel::Email, 'LOG'],
    'in_app has no driver' => [Channel::InApp, 'log'],
    'webhook has no driver' => [Channel::Webhook, 'null'],
    'an empty provider' => [Channel::Sms, ''],
]);

it('throws at sweep time when two drivers claim one channel and provider (AC-7)', function () {
    FixtureDriverProvider::declaring(app(), [FixtureEmailLogDriver::class]);

    expect(fn () => notificationsRegistry()->all())
        ->toThrow(LogicException::class, 'email')
        ->and(fn () => notificationsRegistry()->resolve(Channel::Email, 'log'))
        ->toThrow(LogicException::class);
});

it('throws at sweep time when a declared class is not a channel driver (AC-7)', function () {
    FixtureDriverProvider::declaring(app(), [stdClass::class]);

    expect(fn () => notificationsRegistry()->all())->toThrow(LogicException::class, stdClass::class);
});
