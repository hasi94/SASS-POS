<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Features\GetChannelConfig;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Notifications\Channels\CredentialVault;
use Flexipos\Notifications\Features\GetChannelConfig\GetChannelConfig;
use Flexipos\Notifications\Features\GetChannelConfig\GetChannelConfigHandler;
use Flexipos\Notifications\Tests\Support\NotificationsRefusals;
use Flexipos\Notifications\Tests\Support\NotificationsSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-040 plan step 11 - reading one channel config (AC-20, AC-104)
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/notifications-fixture.php';

const NOTIFICATIONS_GET_SENTINEL = 'SANDBOX-T040-NOT-A-SECRET-get';

beforeEach(function () {
    AccessTenantFixture::boot();
    notificationsEnterTenant();

    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => []]);
    app()->forgetInstance('encrypter');
});

afterEach(function () {
    AccessTenantFixture::forget();
    app()->forgetInstance('encrypter');
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * @return array<string, mixed>
 */
function getChannelConfig(string $id, ?string $actorId): array
{
    /** @var GetChannelConfigHandler $handler */
    $handler = app(GetChannelConfigHandler::class);

    return $handler->handle(new GetChannelConfig($id, $actorId));
}

it('returns the one projection: presence of credentials, never the value or the ciphertext (AC-20)', function () {
    $viewer = NotificationsSeed::actor('viewer', 'notifications.channels.view');
    $sealed = app(CredentialVault::class)->seal(['sandbox_token' => NOTIFICATIONS_GET_SENTINEL]);
    $id = NotificationsSeed::config('email', 'log', [
        'credentials' => $sealed,
        'credentials_updated_at' => '2026-11-01 08:00:00.000',
        'from_address' => 'shop@example.com',
        'settings' => json_encode(['region' => 'eu']),
        'daily_limit' => 100,
        'sent_today' => 4,
        'sent_today_date' => '2026-11-10',
        'is_active' => true,
    ]);

    $view = getChannelConfig($id, $viewer);

    expect($view)->toBe([
        'id' => $id,
        'created_at' => NotificationsSeed::NOW,
        'updated_at' => NotificationsSeed::NOW,
        'channel' => 'email',
        'provider' => 'log',
        'from_address' => 'shop@example.com',
        'settings' => ['region' => 'eu'],
        'is_active' => true,
        'daily_limit' => 100,
        'sent_today' => 4,
        'sent_today_date' => '2026-11-10',
        'has_credentials' => true,
        'credentials_updated_at' => '2026-11-01 08:00:00.000',
    ])->and(json_encode($view))->not->toContain(NOTIFICATIONS_GET_SENTINEL)
        ->and(json_encode($view))->not->toContain($sealed);
});

it('says has_credentials false for a config with none', function () {
    $id = NotificationsSeed::config('sms', 'null');

    $view = getChannelConfig($id, NotificationsSeed::actor('viewer', 'notifications.channels.view'));

    expect($view['has_credentials'])->toBeFalse()
        ->and($view['credentials_updated_at'])->toBeNull()
        ->and($view['settings'])->toBeNull();
});

it('refuses a missing config and a malformed id (AC-23)', function () {
    $viewer = NotificationsSeed::actor('viewer', 'notifications.channels.view');

    NotificationsRefusals::expect(NotificationRefusal::ConfigNotFound, fn () => getChannelConfig(NotificationsSeed::ulid(), $viewer));
    NotificationsRefusals::expect(NotificationRefusal::Validation, fn () => getChannelConfig('nope', $viewer));
});
