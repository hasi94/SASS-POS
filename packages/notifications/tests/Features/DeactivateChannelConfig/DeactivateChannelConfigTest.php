<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Features\DeactivateChannelConfig;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Features\DeactivateChannelConfig\DeactivateChannelConfig;
use Flexipos\Notifications\Features\DeactivateChannelConfig\DeactivateChannelConfigHandler;
use Flexipos\Notifications\Tests\Support\NotificationsRefusals;
use Flexipos\Notifications\Tests\Support\NotificationsSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-040 plan step 11 - deactivating a channel config (AC-24, AC-103, AC-118)
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/notifications-fixture.php';

beforeEach(function () {
    AccessTenantFixture::boot();
    notificationsEnterTenant();

    app()->instance(RunnerClock::class, RunnerClock::fixedAt('2026-11-10 12:30:00.000'));
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

function deactivateChannelConfig(string $id, ?string $actorId): void
{
    /** @var DeactivateChannelConfigHandler $handler */
    $handler = app(DeactivateChannelConfigHandler::class);

    $handler->handle(new DeactivateChannelConfig($id, $actorId));
}

it('deactivates an active config, frees the channel marker and writes one audit row (AC-103)', function () {
    $actor = NotificationsSeed::admin();
    $id = NotificationsSeed::config('email', 'log', ['is_active' => true]);

    deactivateChannelConfig($id, $actor);

    expect(NotificationsSeed::row('channel_configs', $id))->toMatchArray([
        'is_active' => 0,
        'active_channel' => null,
        'updated_at' => '2026-11-10 12:30:00.000',
    ]);

    $audit = NotificationsSeed::onlyAuditRow();

    expect($audit)->toMatchArray([
        'module' => 'notifications',
        'actor_id' => $actor,
        'action' => 'notifications_channel_deactivated',
        'subject_type' => 'channel_config',
        'subject_id' => $id,
    ])->and($audit['before']['is_active'])->toBeTrue()
        ->and($audit['after']['is_active'])->toBeFalse();
});

it('does not touch a delivery queued for the channel: the attempt will find no config (AC-24)', function () {
    $id = NotificationsSeed::config('email', 'log', ['is_active' => true]);

    deactivateChannelConfig($id, NotificationsSeed::admin());

    expect(NotificationsSeed::connection()->table('deliveries')->count())->toBe(0);
});

it('refuses an already inactive config and a missing one, writing nothing (AC-118)', function () {
    $actor = NotificationsSeed::admin();
    $inactive = NotificationsSeed::config('email', 'log');

    NotificationsRefusals::expect(NotificationRefusal::AlreadyInactive, fn () => deactivateChannelConfig($inactive, $actor));
    NotificationsRefusals::expect(NotificationRefusal::ConfigNotFound, fn () => deactivateChannelConfig(NotificationsSeed::ulid(), $actor));
    NotificationsRefusals::expect(NotificationRefusal::Validation, fn () => deactivateChannelConfig('nope', $actor));

    expect(NotificationsSeed::audit())->toBe([]);
});
