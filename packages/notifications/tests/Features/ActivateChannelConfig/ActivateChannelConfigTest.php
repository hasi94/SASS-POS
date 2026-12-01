<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Features\ActivateChannelConfig;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Channels\ChannelConfigRows;
use Flexipos\Notifications\Features\ActivateChannelConfig\ActivateChannelConfig;
use Flexipos\Notifications\Features\ActivateChannelConfig\ActivateChannelConfigHandler;
use Flexipos\Notifications\Support\TenantConnection;
use Flexipos\Notifications\Tests\Support\NotificationsRefusals;
use Flexipos\Notifications\Tests\Support\NotificationsSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-040 plan step 11 - activating a channel config (AC-17, AC-103, AC-118)
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/notifications-fixture.php';

beforeEach(function () {
    AccessTenantFixture::boot();
    notificationsEnterTenant();

    app()->instance(RunnerClock::class, RunnerClock::fixedAt('2026-11-10 12:00:00.000'));
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

function activateChannelConfig(string $id, ?string $actorId): void
{
    /** @var ActivateChannelConfigHandler $handler */
    $handler = app(ActivateChannelConfigHandler::class);

    $handler->handle(new ActivateChannelConfig($id, $actorId));
}

it('activates an inactive config and writes one audit row, compared whole (AC-17, AC-103)', function () {
    $actor = NotificationsSeed::admin();
    $id = NotificationsSeed::config('email', 'log');

    activateChannelConfig($id, $actor);

    expect(NotificationsSeed::row('channel_configs', $id))->toMatchArray([
        'is_active' => 1,
        'active_channel' => 'email',
        'updated_at' => '2026-11-10 12:00:00.000',
    ]);

    $audit = NotificationsSeed::onlyAuditRow();

    expect($audit)->toMatchArray([
        'module' => 'notifications',
        'actor_id' => $actor,
        'action' => 'notifications_channel_activated',
        'subject_type' => 'channel_config',
        'subject_id' => $id,
    ])->and($audit['before']['is_active'])->toBeFalse()
        ->and($audit['after']['is_active'])->toBeTrue()
        ->and($audit['changed_fields'])->toContain('is_active')
        ->and($audit['after'])->not->toHaveKey('credentials');
});

it('refuses a second active config for one channel, naming the holder, and changes nothing (AC-17)', function () {
    $actor = NotificationsSeed::admin();
    $holder = NotificationsSeed::config('email', 'log', ['is_active' => true]);
    $other = NotificationsSeed::config('email', 'null');

    $refused = NotificationsRefusals::expect(NotificationRefusal::ChannelAlreadyActive, fn () => activateChannelConfig($other, $actor));

    expect($refused->context)->toBe(['holder' => $holder])
        ->and((int) NotificationsSeed::row('channel_configs', $other)['is_active'])->toBe(0)
        ->and(NotificationsSeed::audit())->toBe([]);

    // The control: deactivating the holder first lets the other one in.
    NotificationsSeed::connection()->table('channel_configs')->where('id', $holder)->update(['is_active' => false]);
    activateChannelConfig($other, $actor);

    expect((int) NotificationsSeed::row('channel_configs', $other)['is_active'])->toBe(1);
});

it('lets two channels each have an active config (AC-17)', function () {
    $actor = NotificationsSeed::admin();
    NotificationsSeed::config('email', 'log', ['is_active' => true]);
    $sms = NotificationsSeed::config('sms', 'log');

    activateChannelConfig($sms, $actor);

    expect((int) NotificationsSeed::row('channel_configs', $sms)['is_active'])->toBe(1);
});

it('refuses the backstop case: a holder the pre-check missed is caught by the index and re-read under a lock (AC-17)', function () {
    $actor = NotificationsSeed::admin();
    $holder = NotificationsSeed::config('email', 'log', ['is_active' => true]);
    $other = NotificationsSeed::config('email', 'null');

    app()->instance(ChannelConfigRows::class, new class(app(TenantConnection::class)) extends ChannelConfigRows
    {
        public function activeHolderForUpdate(string $channel, ?string $exceptId = null): ?object
        {
            static $calls = 0;

            return $calls++ === 0 ? null : parent::activeHolderForUpdate($channel, $exceptId);
        }
    });

    $refused = NotificationsRefusals::expect(NotificationRefusal::ChannelAlreadyActive, fn () => activateChannelConfig($other, $actor));

    expect($refused->context)->toBe(['holder' => $holder])
        ->and((int) NotificationsSeed::row('channel_configs', $other)['is_active'])->toBe(0)
        ->and(NotificationsSeed::audit())->toBe([]);
});

it('refuses an already active config and a missing one, writing nothing (AC-118)', function () {
    $actor = NotificationsSeed::admin();
    $active = NotificationsSeed::config('email', 'log', ['is_active' => true]);

    NotificationsRefusals::expect(NotificationRefusal::AlreadyActive, fn () => activateChannelConfig($active, $actor));
    NotificationsRefusals::expect(NotificationRefusal::ConfigNotFound, fn () => activateChannelConfig(NotificationsSeed::ulid(), $actor));
    NotificationsRefusals::expect(NotificationRefusal::Validation, fn () => activateChannelConfig('nope', $actor));

    expect(NotificationsSeed::audit())->toBe([]);
});
