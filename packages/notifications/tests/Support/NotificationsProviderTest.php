<?php

namespace Flexipos\Notifications\Tests\Support;

use Flexipos\Access\Registry\PermissionRegistry;
use Flexipos\Contracts\Access\PermissionDeclaration;
use Flexipos\Contracts\Notifications\NotificationSender;
use Flexipos\Eventbus\Support\ConsumerRegistry;
use Flexipos\Notifications\NotificationsServiceProvider;
use Flexipos\Notifications\Pipeline\DatabaseNotificationSender;
use Flexipos\Notifications\Pipeline\DeliveryRequestedConsumer;
use Flexipos\Notifications\Registry\NotificationsPermissions;
use Flexipos\Notifications\Support\NotificationsSettings;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use LogicException;
use Tests\TestCase;

uses(TestCase::class);

/*
|--------------------------------------------------------------------------
| The package is wired into the host, and its numbers are range-checked
| (T-040 plan step 1; AC-116's configuration range, the AC-110 wiring)
|--------------------------------------------------------------------------
*/

function notificationsSettingsWith(string $key, mixed $value): NotificationsSettings
{
    config()->set('notifications.'.$key, $value);

    return app(NotificationsSettings::class);
}

it('loads the notifications provider', function () {
    expect(app()->getLoadedProviders())->toHaveKey(NotificationsServiceProvider::class);
});

it('boots the notifications provider after the sales provider, last in the list', function () {
    $providers = require base_path('bootstrap/providers.php');

    expect(end($providers))->toBe(NotificationsServiceProvider::class);
});

it('runs the application in UTC, which every stored due time assumes (S-6)', function () {
    // `next_attempt_at`, `dispatched_at` and the daily-limit date are written and compared
    // as UTC wall-clock text: a different application timezone would shift them silently.
    expect(config('app.timezone'))->toBe('UTC')
        ->and(date_default_timezone_get())->toBe('UTC');
});

it('ships every number at the documented default and inside its own range', function () {
    $shipped = [
        'max_attempts' => 5,
        'backoff_base_seconds' => 60,
        'backoff_cap_seconds' => 3600,
        'dispatch_batch' => 100,
        'redispatch_after_seconds' => 300,
        'retention_days' => 90,
        'purge_batch' => 500,
        'page_size' => 25,
        'max_page_size' => 100,
    ];

    expect(config('notifications'))->toBe($shipped)
        ->and(app(NotificationsSettings::class)->all())->toBe($shipped)
        ->and(array_keys(NotificationsSettings::RANGES))->toBe(array_keys($shipped));
});

it('accepts each key at both ends of its range', function (string $key) {
    [$min, $max] = NotificationsSettings::RANGES[$key];

    // The two cross-key rules need a consistent partner, so test through int().
    expect(notificationsSettingsWith($key, $min)->int($key))->toBe($min)
        ->and(notificationsSettingsWith($key, $max)->int($key))->toBe($max);
})->with(array_map(static fn (string $key): array => [$key], array_keys(NotificationsSettings::RANGES)));

it('refuses each key one below its minimum and one above its maximum, naming the key', function (string $key) {
    [$min, $max] = NotificationsSettings::RANGES[$key];

    foreach ([$min - 1, $max + 1] as $bad) {
        $message = null;

        try {
            notificationsSettingsWith($key, $bad)->int($key);
        } catch (LogicException $exception) {
            $message = $exception->getMessage();
        }

        expect($message)->toContain('[notifications.'.$key.']')
            ->and($message)->toContain("from {$min} to {$max}");
    }
})->with(array_map(static fn (string $key): array => [$key], array_keys(NotificationsSettings::RANGES)));

it('refuses redispatch_after_seconds at 0 and at 86,401 (AC-116)', function () {
    expect(fn () => notificationsSettingsWith('redispatch_after_seconds', 0)->int('redispatch_after_seconds'))
        ->toThrow(LogicException::class, '[notifications.redispatch_after_seconds]')
        ->and(fn () => notificationsSettingsWith('redispatch_after_seconds', 86401)->int('redispatch_after_seconds'))
        ->toThrow(LogicException::class, '[notifications.redispatch_after_seconds]');
});

it('refuses a value that is not a whole number, and a missing key, naming the key', function () {
    expect(fn () => notificationsSettingsWith('dispatch_batch', 'many')->int('dispatch_batch'))
        ->toThrow(LogicException::class, '[notifications.dispatch_batch]')
        ->and(fn () => notificationsSettingsWith('dispatch_batch', 12.5)->int('dispatch_batch'))
        ->toThrow(LogicException::class, '[notifications.dispatch_batch]')
        ->and(fn () => notificationsSettingsWith('dispatch_batch', null)->int('dispatch_batch'))
        ->toThrow(LogicException::class, '[notifications.dispatch_batch]')
        ->and(fn () => notificationsSettingsWith('dispatch_batch', true)->int('dispatch_batch'))
        ->toThrow(LogicException::class, '[notifications.dispatch_batch]');
});

it('reads a whole number held as a string, the way an environment value arrives', function () {
    expect(notificationsSettingsWith('dispatch_batch', '250')->int('dispatch_batch'))->toBe(250);
});

it('refuses a key that is not a notifications setting', function () {
    expect(fn () => app(NotificationsSettings::class)->int('provider'))
        ->toThrow(LogicException::class, '[notifications.provider]');
});

it('refuses a back-off cap below its base and a largest page below the default page', function () {
    config()->set('notifications.backoff_base_seconds', 600);
    config()->set('notifications.backoff_cap_seconds', 599);

    expect(fn () => app(NotificationsSettings::class)->all())
        ->toThrow(LogicException::class, '[notifications.backoff_cap_seconds]');

    config()->set('notifications.backoff_cap_seconds', 600);

    expect(app(NotificationsSettings::class)->all()['backoff_cap_seconds'])->toBe(600);

    config()->set('notifications.page_size', 50);
    config()->set('notifications.max_page_size', 49);

    expect(fn () => app(NotificationsSettings::class)->all())
        ->toThrow(LogicException::class, '[notifications.max_page_size]');
});

it('declares exactly the ten permission keys, none branch-scoped, all in the notifications module (AC-104)', function () {
    $declarations = NotificationsPermissions::declarations();
    $keys = array_map(static fn (PermissionDeclaration $d): string => $d->key, $declarations);

    expect($keys)->toBe([
        'notifications.channels.view',
        'notifications.channels.manage',
        'notifications.templates.view',
        'notifications.templates.manage',
        'notifications.deliveries.view',
        'notifications.deliveries.view_content',
        'notifications.deliveries.retry',
        'notifications.consents.view',
        'notifications.consents.manage',
        'notifications.inbox.read',
    ])->and(NotificationsPermissions::KEYS)->toBe($keys);

    foreach ($declarations as $declaration) {
        expect($declaration->module)->toBe('notifications')
            ->and($declaration->isBranchScoped)->toBeFalse();
    }
});

it('is found by the permission registry sweep through the booted provider', function () {
    /** @var PermissionRegistry $registry */
    $registry = app(PermissionRegistry::class);

    $keys = NotificationsPermissions::KEYS;
    sort($keys);

    expect($registry->providerNames())->toContain(NotificationsServiceProvider::class)
        ->and($registry->keysByProvider()[NotificationsServiceProvider::class])->toBe($keys);
});

it('declares exactly the thirteen audit actions T-040 and T-040b own, under the notifications module, each once (AC-103)', function () {
    $provider = array_values(app()->getProviders(NotificationsServiceProvider::class))[0] ?? null;

    if (! $provider instanceof NotificationsServiceProvider) {
        throw new LogicException('The notifications provider is not registered.');
    }

    $actions = $provider->auditActions();

    expect(array_keys($actions))->toBe(['notifications'])
        ->and($actions['notifications'])->toBe([
            'notifications_channel_created',
            'notifications_channel_updated',
            'notifications_channel_credentials_changed',
            'notifications_channel_activated',
            'notifications_channel_deactivated',
            'notifications_channel_deleted',
            'notifications_template_created',
            'notifications_template_updated',
            'notifications_template_activated',
            'notifications_template_deactivated',
            'notifications_consent_recorded',
            'notifications_delivery_retried',
            'notifications_deliveries_purged',
        ])
        ->and(array_unique($actions['notifications']))->toHaveCount(13);
});

it('binds the published send contract and declares the notifications consumer group (AC-49, AC-58)', function () {
    $registry = app(ConsumerRegistry::class);

    expect(app(NotificationSender::class))->toBeInstanceOf(DatabaseNotificationSender::class)
        ->and($registry->groups())->toContain('notifications')
        ->and($registry->resolve('notifications'))->toBeInstanceOf(DeliveryRequestedConsumer::class);
});

it('registers the dispatch command for the console (AC-59)', function () {
    expect(array_keys(Artisan::all()))->toContain('notifications:dispatch-due');
});

it('registers the retention purge command for the console and schedules it daily, never overlapping (B4, C-7)', function () {
    $events = array_values(array_filter(
        app(Schedule::class)->events(),
        static fn ($event): bool => str_contains((string) $event->command, 'notifications:purge-deliveries'),
    ));

    expect(array_keys(Artisan::all()))->toContain('notifications:purge-deliveries')
        ->and($events)->toHaveCount(1)
        ->and($events[0]->expression)->toBe('0 0 * * *')
        ->and($events[0]->withoutOverlapping)->toBeTrue()
        ->and($events[0]->expiresAt)->toBe(60);
});
