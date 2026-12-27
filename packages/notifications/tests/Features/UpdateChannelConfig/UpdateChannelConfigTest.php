<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Features\UpdateChannelConfig;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Channels\CredentialVault;
use Flexipos\Notifications\Features\UpdateChannelConfig\UpdateChannelConfig;
use Flexipos\Notifications\Features\UpdateChannelConfig\UpdateChannelConfigHandler;
use Flexipos\Notifications\Tests\Support\NotificationsRefusals;
use Flexipos\Notifications\Tests\Support\NotificationsSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-040 plan step 11 - updating a channel config
| (AC-14 to AC-16, AC-18 to AC-22, AC-103, AC-112, AC-118)
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/notifications-fixture.php';

const NOTIFICATIONS_UPDATE_SENTINEL = 'SANDBOX-T040-NOT-A-SECRET-update';
const NOTIFICATIONS_UPDATE_SENTINEL_2 = 'SANDBOX-T040-NOT-A-SECRET-second';

beforeEach(function () {
    AccessTenantFixture::boot();
    notificationsEnterTenant();

    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => []]);
    app()->forgetInstance('encrypter');
    app()->instance(RunnerClock::class, RunnerClock::fixedAt('2026-11-10 11:00:00.000'));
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
function updateChannelConfig(string $id, array $fields, ?string $actorId): void
{
    /** @var UpdateChannelConfigHandler $handler */
    $handler = app(UpdateChannelConfigHandler::class);

    $handler->handle(new UpdateChannelConfig($id, $fields, $actorId));
}

function notificationsSealedSentinel(string $value = NOTIFICATIONS_UPDATE_SENTINEL): string
{
    return app(CredentialVault::class)->seal(['sandbox_token' => $value]);
}

it('changes only the named fields, keeps the rest, and writes one audit row, compared whole (AC-22, AC-103)', function () {
    $actor = NotificationsSeed::admin();
    $id = NotificationsSeed::config('email', 'log', ['from_address' => 'old@example.com', 'daily_limit' => 10]);
    $before = NotificationsSeed::row('channel_configs', $id);

    updateChannelConfig($id, ['from_address' => 'new@example.com', 'settings' => ['region' => 'eu']], $actor);

    $row = NotificationsSeed::row('channel_configs', $id);

    expect($row)->toMatchArray([
        'from_address' => 'new@example.com',
        'daily_limit' => 10,
        'channel' => 'email',
        'provider' => 'log',
        'created_at' => $before['created_at'],
        'updated_at' => '2026-11-10 11:00:00.000',
    ])->and(json_decode((string) $row['settings'], true))->toBe(['region' => 'eu']);

    $audit = NotificationsSeed::onlyAuditRow();

    expect($audit)->toMatchArray([
        'module' => 'notifications',
        'actor_id' => $actor,
        'action' => 'notifications_channel_updated',
        'subject_type' => 'channel_config',
        'subject_id' => $id,
    ])->and($audit['before']['from_address'])->toBe('old@example.com')
        ->and($audit['after']['from_address'])->toBe('new@example.com')
        ->and($audit['after']['settings'])->toBe(['region' => 'eu'])
        ->and($audit['changed_fields'])->toContain('from_address')
        ->and($audit['after'])->not->toHaveKey('credentials');
});

it('clears a field set to an explicit null, and leaves an omitted one alone (AC-22)', function () {
    $id = NotificationsSeed::config('email', 'log', ['from_address' => 'old@example.com', 'daily_limit' => 10]);

    updateChannelConfig($id, ['daily_limit' => null], NotificationsSeed::admin());

    expect(NotificationsSeed::row('channel_configs', $id))->toMatchArray(['daily_limit' => null, 'from_address' => 'old@example.com']);
});

it('validates the sender address against the stored channel, not a supplied one (AC-14)', function () {
    $actor = NotificationsSeed::admin();
    $email = NotificationsSeed::config('email', 'log');
    $sms = NotificationsSeed::config('sms', 'log');

    NotificationsRefusals::expect(NotificationRefusal::Validation, fn () => updateChannelConfig($email, ['from_address' => 'ShopName'], $actor));

    updateChannelConfig($sms, ['from_address' => 'ShopName'], $actor);

    expect(NotificationsSeed::row('channel_configs', $sms)['from_address'])->toBe('ShopName');
});

it('refuses every immutable or unknown key, naming all of them together (AC-22)', function () {
    $id = NotificationsSeed::config('email', 'log');

    $refused = NotificationsRefusals::expect(NotificationRefusal::Validation, fn () => updateChannelConfig($id, [
        'id' => 'x', 'channel' => 'sms', 'provider' => 'null', 'sent_today' => 5, 'sent_today_date' => '2026-01-01',
        'credentials_updated_at' => 'x', 'created_at' => 'x', 'updated_at' => 'x', 'bogus' => 1,
    ], NotificationsSeed::admin()));

    expect($refused->context['fields'])->toBe(['id', 'channel', 'provider', 'sent_today', 'sent_today_date', 'credentials_updated_at', 'created_at', 'updated_at', 'bogus'])
        ->and(NotificationsSeed::audit())->toBe([]);
});

it('refuses an update naming is_active as not_updatable_here, still naming every offender (AC-118)', function () {
    $id = NotificationsSeed::config('email', 'log');

    $refused = NotificationsRefusals::expect(NotificationRefusal::NotUpdatableHere, fn () => updateChannelConfig($id, ['is_active' => true, 'bogus' => 1], NotificationsSeed::admin()));

    expect($refused->context['fields'])->toBe(['is_active', 'bogus'])
        ->and((int) NotificationsSeed::row('channel_configs', $id)['is_active'])->toBe(0);
});

it('refuses an empty body and a missing config, writing nothing (AC-22, AC-23)', function () {
    $actor = NotificationsSeed::admin();
    $id = NotificationsSeed::config('email', 'log');

    NotificationsRefusals::expect(NotificationRefusal::Validation, fn () => updateChannelConfig($id, [], $actor));
    NotificationsRefusals::expect(NotificationRefusal::ConfigNotFound, fn () => updateChannelConfig(NotificationsSeed::ulid(), ['daily_limit' => 5], $actor));
    NotificationsRefusals::expect(NotificationRefusal::Validation, fn () => updateChannelConfig('not-an-id', ['daily_limit' => 5], $actor));

    expect(NotificationsSeed::audit())->toBe([]);
});

it('replaces credentials whole, sets credentials_updated_at and writes the credentials row with presence only (AC-22, AC-103)', function () {
    $actor = NotificationsSeed::admin();
    $id = NotificationsSeed::config('email', 'log', [
        'credentials' => notificationsSealedSentinel(),
        'credentials_updated_at' => '2026-11-01 08:00:00.000',
    ]);
    $oldCiphertext = NotificationsSeed::row('channel_configs', $id)['credentials'];

    updateChannelConfig($id, ['credentials' => ['sandbox_token' => NOTIFICATIONS_UPDATE_SENTINEL_2]], $actor);

    $row = NotificationsSeed::row('channel_configs', $id);

    expect($row['credentials'])->not->toBe($oldCiphertext)
        ->and($row['credentials'])->not->toContain(NOTIFICATIONS_UPDATE_SENTINEL_2)
        ->and($row['credentials_updated_at'])->toBe('2026-11-10 11:00:00.000')
        ->and(app(CredentialVault::class)->open((string) $row['credentials'])->get('sandbox_token'))->toBe(NOTIFICATIONS_UPDATE_SENTINEL_2);

    $audit = NotificationsSeed::onlyAuditRow();

    expect($audit)->toMatchArray([
        'action' => 'notifications_channel_credentials_changed',
        'subject_type' => 'channel_config',
        'subject_id' => $id,
        'before' => ['has_credentials' => true, 'credentials_updated_at' => '2026-11-01 08:00:00.000'],
        'after' => ['has_credentials' => true, 'credentials_updated_at' => '2026-11-10 11:00:00.000'],
    ])->and(json_encode($audit))->not->toContain(NOTIFICATIONS_UPDATE_SENTINEL_2)
        ->and(json_encode($audit))->not->toContain(NOTIFICATIONS_UPDATE_SENTINEL)
        ->and(json_encode($audit))->not->toContain((string) $row['credentials'])
        ->and(json_encode($audit))->not->toContain((string) $oldCiphertext);
});

it('leaves credentials unchanged when the body omits them (AC-22)', function () {
    $id = NotificationsSeed::config('email', 'log', ['credentials' => notificationsSealedSentinel(), 'credentials_updated_at' => '2026-11-01 08:00:00.000']);
    $before = NotificationsSeed::row('channel_configs', $id);

    updateChannelConfig($id, ['daily_limit' => 7], NotificationsSeed::admin());

    $after = NotificationsSeed::row('channel_configs', $id);

    expect($after['credentials'])->toBe($before['credentials'])
        ->and($after['credentials_updated_at'])->toBe('2026-11-01 08:00:00.000')
        ->and(NotificationsSeed::onlyAuditRow()['action'])->toBe('notifications_channel_updated');
});

it('clears credentials on an explicit null, with the credentials row showing the absence (AC-22)', function () {
    $id = NotificationsSeed::config('email', 'log', ['credentials' => notificationsSealedSentinel(), 'credentials_updated_at' => '2026-11-01 08:00:00.000']);

    updateChannelConfig($id, ['credentials' => null], NotificationsSeed::admin());

    expect(NotificationsSeed::row('channel_configs', $id))->toMatchArray(['credentials' => null, 'credentials_updated_at' => '2026-11-10 11:00:00.000'])
        ->and(NotificationsSeed::onlyAuditRow())->toMatchArray([
            'action' => 'notifications_channel_credentials_changed',
            'before' => ['has_credentials' => true, 'credentials_updated_at' => '2026-11-01 08:00:00.000'],
            'after' => ['has_credentials' => false, 'credentials_updated_at' => '2026-11-10 11:00:00.000'],
        ]);
});

it('refuses empty credentials, an undeclared field and credentials for a driver that takes none (AC-18, AC-22)', function (string $provider, mixed $credentials, NotificationRefusal $reason) {
    $id = NotificationsSeed::config('email', $provider);

    NotificationsRefusals::expect($reason, fn () => updateChannelConfig($id, ['credentials' => $credentials], NotificationsSeed::admin()));

    expect(NotificationsSeed::row('channel_configs', $id)['credentials'])->toBeNull()
        ->and(NotificationsSeed::audit())->toBe([]);
})->with([
    'an empty object' => ['log', [], NotificationRefusal::Validation],
    'an undeclared field' => ['log', ['api_key' => 'x'], NotificationRefusal::CredentialFieldUnknown],
    'the null driver' => ['null', ['sandbox_token' => 'x'], NotificationRefusal::CredentialsNotSupported],
    'an empty value' => ['log', ['sandbox_token' => ''], NotificationRefusal::Validation],
]);

it('writes two audit rows when one body changes fields and credentials, credentials without a value (AC-103)', function () {
    $actor = NotificationsSeed::admin();
    $id = NotificationsSeed::config('email', 'log');

    updateChannelConfig($id, ['daily_limit' => 99, 'credentials' => ['sandbox_token' => NOTIFICATIONS_UPDATE_SENTINEL]], $actor);

    $rows = NotificationsSeed::auditRows();

    expect(array_column($rows, 'action'))->toBe(['notifications_channel_updated', 'notifications_channel_credentials_changed'])
        ->and($rows[1]['before'])->toBe(['has_credentials' => false, 'credentials_updated_at' => null])
        ->and($rows[1]['after'])->toBe(['has_credentials' => true, 'credentials_updated_at' => '2026-11-10 11:00:00.000'])
        ->and(json_encode($rows))->not->toContain(NOTIFICATIONS_UPDATE_SENTINEL);
});

it('refuses credentials with no key configured, writing nothing, while the same update without them succeeds (AC-112)', function () {
    $actor = NotificationsSeed::admin();
    $id = NotificationsSeed::config('email', 'log');

    config(['app.key' => '']);
    app()->forgetInstance('encrypter');

    NotificationsRefusals::expect(NotificationRefusal::EncryptionUnavailable, fn () => updateChannelConfig($id, ['daily_limit' => 5, 'credentials' => ['sandbox_token' => NOTIFICATIONS_UPDATE_SENTINEL]], $actor));

    expect(NotificationsSeed::row('channel_configs', $id))->toMatchArray(['daily_limit' => null, 'credentials' => null, 'updated_at' => NotificationsSeed::NOW])
        ->and(NotificationsSeed::audit())->toBe([]);

    updateChannelConfig($id, ['daily_limit' => 5], $actor);

    expect(NotificationsSeed::row('channel_configs', $id)['daily_limit'])->toBe(5);

    // Clearing needs no key: nothing is encrypted.
    updateChannelConfig($id, ['credentials' => null], $actor);

    expect(NotificationsSeed::row('channel_configs', $id)['credentials'])->toBeNull();
});

it('may change an active config without deactivating it', function () {
    $id = NotificationsSeed::config('email', 'log', ['is_active' => true]);

    updateChannelConfig($id, ['daily_limit' => 3], NotificationsSeed::admin());

    expect(NotificationsSeed::row('channel_configs', $id))->toMatchArray(['daily_limit' => 3, 'is_active' => 1, 'active_channel' => 'email']);
});
