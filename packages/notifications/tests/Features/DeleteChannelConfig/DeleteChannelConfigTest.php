<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Features\DeleteChannelConfig;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Notifications\Channels\CredentialVault;
use Flexipos\Notifications\Features\DeleteChannelConfig\DeleteChannelConfig;
use Flexipos\Notifications\Features\DeleteChannelConfig\DeleteChannelConfigHandler;
use Flexipos\Notifications\Tests\Support\NotificationsRefusals;
use Flexipos\Notifications\Tests\Support\NotificationsSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-040 plan step 11 - deleting a channel config (AC-23, AC-103)
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/notifications-fixture.php';

const NOTIFICATIONS_DELETE_SENTINEL = 'SANDBOX-T040-NOT-A-SECRET-delete';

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

function deleteChannelConfig(string $id, ?string $actorId): void
{
    /** @var DeleteChannelConfigHandler $handler */
    $handler = app(DeleteChannelConfigHandler::class);

    $handler->handle(new DeleteChannelConfig($id, $actorId));
}

it('removes an inactive config whole, ciphertext included, with one audit row that carries no secret (AC-23, AC-103)', function () {
    $actor = NotificationsSeed::admin();
    $ciphertext = app(CredentialVault::class)->seal(['sandbox_token' => NOTIFICATIONS_DELETE_SENTINEL]);
    $id = NotificationsSeed::config('email', 'log', ['credentials' => $ciphertext, 'credentials_updated_at' => '2026-11-01 08:00:00.000']);

    deleteChannelConfig($id, $actor);

    expect(NotificationsSeed::row('channel_configs', $id))->toBeNull()
        ->and(NotificationsSeed::connection()->table('channel_configs')->count())->toBe(0);

    $audit = NotificationsSeed::onlyAuditRow();

    expect($audit)->toMatchArray([
        'module' => 'notifications',
        'actor_id' => $actor,
        'action' => 'notifications_channel_deleted',
        'subject_type' => 'channel_config',
        'subject_id' => $id,
        'after' => null,
    ])->and($audit['before']['has_credentials'])->toBeTrue()
        ->and($audit['before'])->not->toHaveKey('credentials')
        ->and(json_encode($audit))->not->toContain($ciphertext)
        ->and(json_encode($audit))->not->toContain(NOTIFICATIONS_DELETE_SENTINEL);
});

it('refuses to delete an active config, changing nothing (AC-23)', function () {
    $id = NotificationsSeed::config('email', 'log', ['is_active' => true]);

    $refused = NotificationsRefusals::expect(NotificationRefusal::ConfigActive, fn () => deleteChannelConfig($id, NotificationsSeed::admin()));

    expect($refused->field)->toBe('config_id')
        ->and(NotificationsSeed::row('channel_configs', $id))->not->toBeNull()
        ->and(NotificationsSeed::audit())->toBe([]);
});

it('refuses a second delete as config_not_found (AC-23)', function () {
    $actor = NotificationsSeed::admin();
    $id = NotificationsSeed::config('email', 'log');

    deleteChannelConfig($id, $actor);

    NotificationsRefusals::expect(NotificationRefusal::ConfigNotFound, fn () => deleteChannelConfig($id, $actor));
    NotificationsRefusals::expect(NotificationRefusal::Validation, fn () => deleteChannelConfig('nope', $actor));

    expect(NotificationsSeed::audit())->toHaveCount(1);
});

it('leaves the other configs alone', function () {
    $keep = NotificationsSeed::config('sms', 'log');
    $drop = NotificationsSeed::config('email', 'log');

    deleteChannelConfig($drop, NotificationsSeed::admin());

    expect(array_keys(NotificationsSeed::snapshot('channel_configs')))->toBe([$keep]);
});
