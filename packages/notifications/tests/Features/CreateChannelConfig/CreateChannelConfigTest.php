<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Features\CreateChannelConfig;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Channels\ChannelConfigRows;
use Flexipos\Notifications\Features\CreateChannelConfig\CreateChannelConfig;
use Flexipos\Notifications\Features\CreateChannelConfig\CreateChannelConfigHandler;
use Flexipos\Notifications\Features\CreateChannelConfig\CreateChannelConfigResult;
use Flexipos\Notifications\Support\TenantConnection;
use Flexipos\Notifications\Tests\Support\NotificationsRefusals;
use Flexipos\Notifications\Tests\Support\NotificationsSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-040 plan step 11 - creating a channel config
| (AC-3, AC-5, AC-12 to AC-19, AC-103, AC-112, AC-113)
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/notifications-fixture.php';

const NOTIFICATIONS_CREATE_SENTINEL = 'SANDBOX-T040-NOT-A-SECRET-create';

beforeEach(function () {
    AccessTenantFixture::boot();
    notificationsEnterTenant();

    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => []]);
    app()->forgetInstance('encrypter');
    app()->instance(RunnerClock::class, RunnerClock::fixedAt('2026-11-10 10:00:00.000'));
});

afterEach(function () {
    AccessTenantFixture::forget();
    app()->forgetInstance('encrypter');
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * @param  array<string, mixed>  $fields
 */
function createChannelConfig(array $fields, ?string $actorId): CreateChannelConfigResult
{
    /** @var CreateChannelConfigHandler $handler */
    $handler = app(CreateChannelConfigHandler::class);

    return $handler->handle(new CreateChannelConfig($fields, $actorId));
}

it('creates an inactive config with every default and one audit row, compared whole (AC-12, AC-103)', function () {
    $actor = NotificationsSeed::admin();

    $result = createChannelConfig(['channel' => 'email', 'provider' => 'log'], $actor);

    expect($result->configId)->toMatch('/\A[0-9A-Z]{26}\z/')
        ->and(NotificationsSeed::row('channel_configs', $result->configId))->toMatchArray([
            'id' => $result->configId,
            'channel' => 'email',
            'provider' => 'log',
            'credentials' => null,
            'credentials_updated_at' => null,
            'settings' => null,
            'from_address' => null,
            'is_active' => 0,
            'daily_limit' => null,
            'sent_today' => 0,
            'sent_today_date' => null,
            'created_at' => '2026-11-10 10:00:00.000',
            'updated_at' => '2026-11-10 10:00:00.000',
            'active_channel' => null,
        ]);

    expect(NotificationsSeed::onlyAuditRow())->toMatchArray([
        'module' => 'notifications',
        'actor_id' => $actor,
        'action' => 'notifications_channel_created',
        'subject_type' => 'channel_config',
        'subject_id' => $result->configId,
        'before' => null,
        'after' => [
            'id' => $result->configId,
            'created_at' => '2026-11-10 10:00:00.000',
            'updated_at' => '2026-11-10 10:00:00.000',
            'channel' => 'email',
            'provider' => 'log',
            'from_address' => null,
            'settings' => null,
            'is_active' => false,
            'daily_limit' => null,
            'sent_today' => 0,
            'sent_today_date' => null,
            'has_credentials' => false,
            'credentials_updated_at' => null,
        ],
    ]);
});

it('stores the optional fields as given, and activates on create when asked (AC-12, AC-14 to AC-16)', function () {
    $actor = NotificationsSeed::admin();

    $id = createChannelConfig([
        'channel' => 'email',
        'provider' => 'log',
        'from_address' => 'shop@example.com',
        'settings' => ['region' => 'eu', 'retries' => 3, 'dry_run' => true],
        'is_active' => true,
        'daily_limit' => 500,
    ], $actor)->configId;

    $row = NotificationsSeed::row('channel_configs', $id);

    expect($row)->toMatchArray([
        'from_address' => 'shop@example.com',
        'is_active' => 1,
        'daily_limit' => 500,
        'active_channel' => 'email',
    ])->and(json_decode((string) $row['settings'], true))->toBe(['region' => 'eu', 'retries' => 3, 'dry_run' => true]);
});

it('stores an empty settings object as an object, not a list', function () {
    $id = createChannelConfig(['channel' => 'sms', 'provider' => 'null', 'settings' => []], NotificationsSeed::admin())->configId;

    expect(NotificationsSeed::row('channel_configs', $id)['settings'])->toBe('{}');
});

it('refuses a second config for the same channel and provider, naming the first, writing nothing (AC-12)', function () {
    $actor = NotificationsSeed::admin();
    $first = NotificationsSeed::config('email', 'log');

    $refused = NotificationsRefusals::expect(NotificationRefusal::ChannelConfigExists, fn () => createChannelConfig(['channel' => 'email', 'provider' => 'log'], $actor));

    expect($refused->context)->toBe(['holder' => $first])
        ->and(NotificationsSeed::connection()->table('channel_configs')->count())->toBe(1)
        ->and(NotificationsSeed::audit())->toBe([]);
});

it('allows the same provider on another channel, and another provider on the same channel (AC-12)', function () {
    $actor = NotificationsSeed::admin();
    NotificationsSeed::config('email', 'log');

    createChannelConfig(['channel' => 'sms', 'provider' => 'log'], $actor);
    createChannelConfig(['channel' => 'email', 'provider' => 'null'], $actor);

    expect(NotificationsSeed::connection()->table('channel_configs')->count())->toBe(3);
});

it('refuses in_app, webhook and an unavailable provider, writing nothing (AC-3, AC-5, AC-113)', function (array $fields, NotificationRefusal $reason) {
    NotificationsRefusals::expect($reason, fn () => createChannelConfig($fields, NotificationsSeed::admin()));

    expect(NotificationsSeed::connection()->table('channel_configs')->count())->toBe(0)
        ->and(NotificationsSeed::audit())->toBe([]);
})->with([
    'in_app' => [['channel' => 'in_app', 'provider' => 'log'], NotificationRefusal::ChannelNotConfigurable],
    'webhook' => [['channel' => 'webhook', 'provider' => 'log'], NotificationRefusal::ChannelNotSupported],
    'a real provider' => [['channel' => 'email', 'provider' => 'smtp'], NotificationRefusal::ProviderNotAvailable],
    'a provider in the wrong case' => [['channel' => 'email', 'provider' => 'LOG'], NotificationRefusal::ProviderNotAvailable],
    'an unknown key' => [['channel' => 'email', 'provider' => 'log', 'api_key' => 'x'], NotificationRefusal::Validation],
    'a daily limit of zero' => [['channel' => 'email', 'provider' => 'log', 'daily_limit' => 0], NotificationRefusal::Validation],
    'a secret in settings' => [['channel' => 'email', 'provider' => 'log', 'settings' => ['api_key' => 'x']], NotificationRefusal::SecretInSettings],
]);

it('refuses to create an active config while another is active for the channel, naming the holder (AC-17)', function () {
    $actor = NotificationsSeed::admin();
    $holder = NotificationsSeed::config('email', 'log', ['is_active' => true]);

    $refused = NotificationsRefusals::expect(NotificationRefusal::ChannelAlreadyActive, fn () => createChannelConfig(['channel' => 'email', 'provider' => 'null', 'is_active' => true], $actor));

    expect($refused->context)->toBe(['holder' => $holder])
        ->and(NotificationsSeed::connection()->table('channel_configs')->count())->toBe(1);

    // The control: the same body inactive is fine, and another channel's active config does not count.
    createChannelConfig(['channel' => 'email', 'provider' => 'null'], $actor);
    createChannelConfig(['channel' => 'sms', 'provider' => 'log', 'is_active' => true], $actor);

    expect(NotificationsSeed::connection()->table('channel_configs')->count())->toBe(3);
});

it('maps the unique-index backstop to channel_config_exists and re-reads the holder under a lock (AC-12)', function () {
    $actor = NotificationsSeed::admin();
    $holder = NotificationsSeed::config('email', 'log');

    // A pre-check blind to the row: the insert reaches the index.
    app()->instance(ChannelConfigRows::class, new class(app(TenantConnection::class)) extends ChannelConfigRows
    {
        public function byPairForUpdate(string $channel, string $provider): ?object
        {
            static $calls = 0;

            return $calls++ === 0 ? null : parent::byPairForUpdate($channel, $provider);
        }
    });

    $refused = NotificationsRefusals::expect(NotificationRefusal::ChannelConfigExists, fn () => createChannelConfig(['channel' => 'email', 'provider' => 'log'], $actor));

    expect($refused->context)->toBe(['holder' => $holder])
        ->and(NotificationsSeed::connection()->table('channel_configs')->count())->toBe(1)
        ->and(NotificationsSeed::audit())->toBe([]);
});

it('maps the active-channel index backstop to channel_already_active and re-reads the holder (AC-17)', function () {
    $actor = NotificationsSeed::admin();
    $holder = NotificationsSeed::config('email', 'log', ['is_active' => true]);

    app()->instance(ChannelConfigRows::class, new class(app(TenantConnection::class)) extends ChannelConfigRows
    {
        public function activeHolderForUpdate(string $channel, ?string $exceptId = null): ?object
        {
            static $calls = 0;

            return $calls++ === 0 ? null : parent::activeHolderForUpdate($channel, $exceptId);
        }
    });

    $refused = NotificationsRefusals::expect(NotificationRefusal::ChannelAlreadyActive, fn () => createChannelConfig(['channel' => 'email', 'provider' => 'null', 'is_active' => true], $actor));

    expect($refused->context)->toBe(['holder' => $holder])
        ->and(NotificationsSeed::connection()->table('channel_configs')->count())->toBe(1)
        ->and(NotificationsSeed::audit())->toBe([]);
});

it('stores credentials as ciphertext only, and shows only has_credentials and credentials_updated_at (AC-19, AC-20)', function () {
    $actor = NotificationsSeed::admin();

    $id = createChannelConfig([
        'channel' => 'email',
        'provider' => 'log',
        'credentials' => ['sandbox_token' => NOTIFICATIONS_CREATE_SENTINEL],
    ], $actor)->configId;

    $row = NotificationsSeed::row('channel_configs', $id);
    $audit = NotificationsSeed::onlyAuditRow();

    expect($row['credentials'])->not->toBeNull()
        ->and($row['credentials'])->not->toContain(NOTIFICATIONS_CREATE_SENTINEL)
        ->and($row['credentials_updated_at'])->toBe('2026-11-10 10:00:00.000')
        ->and(json_encode($row))->not->toContain(NOTIFICATIONS_CREATE_SENTINEL)
        ->and($audit['after']['has_credentials'])->toBeTrue()
        ->and($audit['after']['credentials_updated_at'])->toBe('2026-11-10 10:00:00.000')
        ->and($audit['after'])->not->toHaveKey('credentials')
        ->and(json_encode($audit))->not->toContain(NOTIFICATIONS_CREATE_SENTINEL)
        ->and(json_encode($audit))->not->toContain((string) $row['credentials']);
});

it('refuses credentials the driver does not declare, or that a driver takes none of, writing nothing (AC-18)', function (array $fields, NotificationRefusal $reason) {
    NotificationsRefusals::expect($reason, fn () => createChannelConfig($fields, NotificationsSeed::admin()));

    expect(NotificationsSeed::connection()->table('channel_configs')->count())->toBe(0)
        ->and(NotificationsSeed::audit())->toBe([]);
})->with([
    'an undeclared field' => [['channel' => 'email', 'provider' => 'log', 'credentials' => ['api_key' => 'x']], NotificationRefusal::CredentialFieldUnknown],
    'the null driver takes none' => [['channel' => 'email', 'provider' => 'null', 'credentials' => ['sandbox_token' => 'x']], NotificationRefusal::CredentialsNotSupported],
    'an empty object' => [['channel' => 'email', 'provider' => 'log', 'credentials' => []], NotificationRefusal::Validation],
    'a non-string value' => [['channel' => 'email', 'provider' => 'log', 'credentials' => ['sandbox_token' => 5]], NotificationRefusal::Validation],
]);

it('refuses a create naming credentials when no encryption key is configured, writing nothing, and accepts the same create without them (AC-112)', function () {
    $actor = NotificationsSeed::admin();

    config(['app.key' => '']);
    app()->forgetInstance('encrypter');

    $refused = NotificationsRefusals::expect(NotificationRefusal::EncryptionUnavailable, fn () => createChannelConfig([
        'channel' => 'email',
        'provider' => 'log',
        'credentials' => ['sandbox_token' => NOTIFICATIONS_CREATE_SENTINEL],
    ], $actor));

    expect($refused->getMessage())->not->toContain(NOTIFICATIONS_CREATE_SENTINEL)
        ->and(NotificationsSeed::connection()->table('channel_configs')->count())->toBe(0)
        ->and(NotificationsSeed::audit())->toBe([]);

    createChannelConfig(['channel' => 'email', 'provider' => 'log'], $actor);

    expect(NotificationsSeed::connection()->table('channel_configs')->count())->toBe(1);
});

it('writes no audit row when the insert is refused after the pre-checks passed (AC-103)', function () {
    $actor = NotificationsSeed::admin();
    NotificationsSeed::config('email', 'log');

    app()->instance(ChannelConfigRows::class, new class(app(TenantConnection::class)) extends ChannelConfigRows
    {
        public function byPairForUpdate(string $channel, string $provider): ?object
        {
            return null;
        }
    });

    NotificationsRefusals::capture(fn () => createChannelConfig(['channel' => 'email', 'provider' => 'log'], $actor));

    expect(NotificationsSeed::audit())->toBe([]);
});
