<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Drivers;

use Flexipos\Contracts\Notifications\Channel;
use Flexipos\Contracts\Notifications\DriverCredentials;
use Flexipos\Contracts\Notifications\OutboundMessage;
use Flexipos\Contracts\Notifications\SendOutcome;
use Flexipos\Notifications\Drivers\NullDriver;
use Flexipos\Notifications\Tests\Support\SpyLogger;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-040 plan step 10 - the null driver (AC-6, AC-9, AC-18)
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

it('writes nothing anywhere and returns accepted with the reference null:<delivery id> (AC-9)', function () {
    $logger = new SpyLogger;
    app()->instance('log', $logger);
    app()->instance(LoggerInterface::class, $logger);

    $statements = [];
    DB::listen(static function ($query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    ob_start();
    $result = (new NullDriver(Channel::Email))->send(
        new OutboundMessage('7', 'order.receipt', 'jane@example.com', 'Subject', 'Body', null),
        new DriverCredentials([]),
    );
    $printed = ob_get_clean();

    expect($result->outcome)->toBe(SendOutcome::Accepted)
        ->and($result->providerRef)->toBe('null:7')
        ->and($result->errorCode)->toBeNull()
        ->and($logger->records)->toBe([])
        ->and($statements)->toBe([])
        ->and($printed)->toBe('');
});

it('serves the channel it was built for under the provider null and declares no credential (AC-6, AC-18, D-58)', function (Channel $channel) {
    $driver = new NullDriver($channel);

    expect($driver->channel())->toBe($channel)
        ->and($driver->provider())->toBe('null')
        ->and($driver->credentialFields())->toBe([]);
})->with([
    'email' => [Channel::Email],
    'sms' => [Channel::Sms],
    'whatsapp' => [Channel::Whatsapp],
    'push' => [Channel::Push],
]);

it('is built once per outbound channel, and for no other (AC-7)', function () {
    $drivers = NullDriver::forEachChannel(app());

    expect(array_map(static fn (NullDriver $d): string => $d->channel()->value, $drivers))->toBe(['email', 'sms', 'whatsapp', 'push']);
});
