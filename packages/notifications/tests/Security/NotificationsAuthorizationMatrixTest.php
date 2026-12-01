<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Security;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Notifications\Features\ActivateChannelConfig\ActivateChannelConfig;
use Flexipos\Notifications\Features\ActivateChannelConfig\ActivateChannelConfigHandler;
use Flexipos\Notifications\Features\ActivateTemplate\ActivateTemplate;
use Flexipos\Notifications\Features\ActivateTemplate\ActivateTemplateHandler;
use Flexipos\Notifications\Features\CountDeliveries\CountDeliveries;
use Flexipos\Notifications\Features\CountDeliveries\CountDeliveriesHandler;
use Flexipos\Notifications\Features\CreateChannelConfig\CreateChannelConfig;
use Flexipos\Notifications\Features\CreateChannelConfig\CreateChannelConfigHandler;
use Flexipos\Notifications\Features\CreateTemplate\CreateTemplate;
use Flexipos\Notifications\Features\CreateTemplate\CreateTemplateHandler;
use Flexipos\Notifications\Features\DeactivateChannelConfig\DeactivateChannelConfig;
use Flexipos\Notifications\Features\DeactivateChannelConfig\DeactivateChannelConfigHandler;
use Flexipos\Notifications\Features\DeactivateTemplate\DeactivateTemplate;
use Flexipos\Notifications\Features\DeactivateTemplate\DeactivateTemplateHandler;
use Flexipos\Notifications\Features\DeleteChannelConfig\DeleteChannelConfig;
use Flexipos\Notifications\Features\DeleteChannelConfig\DeleteChannelConfigHandler;
use Flexipos\Notifications\Features\GetChannelConfig\GetChannelConfig;
use Flexipos\Notifications\Features\GetChannelConfig\GetChannelConfigHandler;
use Flexipos\Notifications\Features\GetDelivery\GetDelivery;
use Flexipos\Notifications\Features\GetDelivery\GetDeliveryHandler;
use Flexipos\Notifications\Features\GetTemplate\GetTemplate;
use Flexipos\Notifications\Features\GetTemplate\GetTemplateHandler;
use Flexipos\Notifications\Features\ListChannelConfigs\ListChannelConfigs;
use Flexipos\Notifications\Features\ListChannelConfigs\ListChannelConfigsHandler;
use Flexipos\Notifications\Features\ListConsents\ListConsents;
use Flexipos\Notifications\Features\ListConsents\ListConsentsHandler;
use Flexipos\Notifications\Features\ListDeliveries\ListDeliveries;
use Flexipos\Notifications\Features\ListDeliveries\ListDeliveriesHandler;
use Flexipos\Notifications\Features\ListMyNotifications\ListMyNotifications;
use Flexipos\Notifications\Features\ListMyNotifications\ListMyNotificationsHandler;
use Flexipos\Notifications\Features\ListTemplates\ListTemplates;
use Flexipos\Notifications\Features\ListTemplates\ListTemplatesHandler;
use Flexipos\Notifications\Features\MarkAllNotificationsRead\MarkAllNotificationsRead;
use Flexipos\Notifications\Features\MarkAllNotificationsRead\MarkAllNotificationsReadHandler;
use Flexipos\Notifications\Features\MarkNotificationRead\MarkNotificationRead;
use Flexipos\Notifications\Features\MarkNotificationRead\MarkNotificationReadHandler;
use Flexipos\Notifications\Features\RecordConsent\RecordConsent;
use Flexipos\Notifications\Features\RecordConsent\RecordConsentHandler;
use Flexipos\Notifications\Features\RetryDelivery\RetryDelivery;
use Flexipos\Notifications\Features\RetryDelivery\RetryDeliveryHandler;
use Flexipos\Notifications\Features\UpdateChannelConfig\UpdateChannelConfig;
use Flexipos\Notifications\Features\UpdateChannelConfig\UpdateChannelConfigHandler;
use Flexipos\Notifications\Features\UpdateTemplate\UpdateTemplate;
use Flexipos\Notifications\Features\UpdateTemplate\UpdateTemplateHandler;
use Flexipos\Notifications\Registry\NotificationsPermissions;
use Flexipos\Notifications\Support\Authorize;
use Flexipos\Notifications\Tests\Support\NotificationsRefusals;
use Flexipos\Notifications\Tests\Support\NotificationsSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-040 plan step 9 - the AC-104 matrix
|--------------------------------------------------------------------------
|
| The first half is the key-level rules `Authorize` itself enforces: a null
| actor, a soft-deleted holder, and the keys that must stay apart. The slice
| half (appended below as each slice lands) runs every handler as a caller
| without the key and proves **no notification-table statement ran**:
| authorization is the first statement of a handler, before any read.
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/notifications-fixture.php';

beforeEach(function () {
    AccessTenantFixture::boot();
    notificationsEnterTenant();
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

function notificationsAuthorize(): Authorize
{
    /** @var Authorize $authorize */
    $authorize = app(Authorize::class);

    return $authorize;
}

it('lets the holder of a key past, for every one of the ten keys (the control)', function (string $key) {
    $holder = NotificationsSeed::actor('holder', $key);

    notificationsAuthorize()->require($holder, $key);

    expect(true)->toBeTrue();
})->with(NotificationsPermissions::KEYS);

it('refuses a caller who holds no key, naming the key and nothing finer (AC-104)', function (string $key) {
    $refused = NotificationsRefusals::expect(NotificationRefusal::NotPermitted, fn () => notificationsAuthorize()->require(NotificationsSeed::nobody(), $key));

    expect($refused->context)->toBe(['permission' => $key])
        ->and($refused->field)->toBeNull();
})->with(NotificationsPermissions::KEYS);

it('refuses a caller who holds every other key but this one', function (string $key) {
    $others = array_values(array_diff(NotificationsPermissions::KEYS, [$key]));
    $actor = NotificationsSeed::actor('others', ...$others);

    NotificationsRefusals::expect(NotificationRefusal::NotPermitted, fn () => notificationsAuthorize()->require($actor, $key));
})->with(NotificationsPermissions::KEYS);

it('refuses a null actor outright', function () {
    NotificationsRefusals::expect(NotificationRefusal::NotPermitted, fn () => notificationsAuthorize()->require(null, NotificationsPermissions::CHANNELS_VIEW));
});

it('refuses a soft-deleted holder of the key', function () {
    $ghost = NotificationsSeed::actor('ghost', NotificationsPermissions::CHANNELS_MANAGE);

    notificationsAuthorize()->require($ghost, NotificationsPermissions::CHANNELS_MANAGE);

    NotificationsSeed::connection()->table('employees')->where('id', $ghost)->update(['deleted_at' => NotificationsSeed::NOW]);

    NotificationsRefusals::expect(NotificationRefusal::NotPermitted, fn () => notificationsAuthorize()->require($ghost, NotificationsPermissions::CHANNELS_MANAGE));
});

it('keeps each view key apart from its manage key (AC-104)', function (string $view, string $manage) {
    $viewer = NotificationsSeed::actor('viewer', $view);
    $manager = NotificationsSeed::actor('manager', $manage);

    notificationsAuthorize()->require($viewer, $view);
    notificationsAuthorize()->require($manager, $manage);

    NotificationsRefusals::expect(NotificationRefusal::NotPermitted, fn () => notificationsAuthorize()->require($viewer, $manage));
    NotificationsRefusals::expect(NotificationRefusal::NotPermitted, fn () => notificationsAuthorize()->require($manager, $view));
})->with([
    'channels' => [NotificationsPermissions::CHANNELS_VIEW, NotificationsPermissions::CHANNELS_MANAGE],
    'templates' => [NotificationsPermissions::TEMPLATES_VIEW, NotificationsPermissions::TEMPLATES_MANAGE],
    'consents' => [NotificationsPermissions::CONSENTS_VIEW, NotificationsPermissions::CONSENTS_MANAGE],
]);

it('keeps deliveries.view apart from retry and from view_content (AC-92, AC-104)', function () {
    $viewer = NotificationsSeed::actor('viewer', NotificationsPermissions::DELIVERIES_VIEW);

    notificationsAuthorize()->require($viewer, NotificationsPermissions::DELIVERIES_VIEW);

    foreach ([NotificationsPermissions::DELIVERIES_RETRY, NotificationsPermissions::DELIVERIES_VIEW_CONTENT] as $key) {
        NotificationsRefusals::expect(NotificationRefusal::NotPermitted, fn () => notificationsAuthorize()->require($viewer, $key), $key);
    }

    $retrier = NotificationsSeed::actor('retrier', NotificationsPermissions::DELIVERIES_RETRY);

    NotificationsRefusals::expect(NotificationRefusal::NotPermitted, fn () => notificationsAuthorize()->require($retrier, NotificationsPermissions::DELIVERIES_VIEW));
});

/**
 * Every admin slice: the key it needs, and a call that names a real target.
 * Each later slice adds its row here (plan step 9: one dataset, grown).
 *
 * @return array<string, array{0: string, 1: callable(?string, array<string, string>): mixed}>
 */
function notificationsSlices(): array
{
    return [
        'CreateChannelConfig' => [NotificationsPermissions::CHANNELS_MANAGE, fn (?string $a) => app(CreateChannelConfigHandler::class)->handle(new CreateChannelConfig(['channel' => 'email', 'provider' => 'log'], $a))],
        'UpdateChannelConfig' => [NotificationsPermissions::CHANNELS_MANAGE, fn (?string $a, array $t) => app(UpdateChannelConfigHandler::class)->handle(new UpdateChannelConfig($t['config'], ['daily_limit' => 5], $a))],
        'ActivateChannelConfig' => [NotificationsPermissions::CHANNELS_MANAGE, fn (?string $a, array $t) => app(ActivateChannelConfigHandler::class)->handle(new ActivateChannelConfig($t['config'], $a))],
        'DeactivateChannelConfig' => [NotificationsPermissions::CHANNELS_MANAGE, fn (?string $a, array $t) => app(DeactivateChannelConfigHandler::class)->handle(new DeactivateChannelConfig($t['active_config'], $a))],
        'DeleteChannelConfig' => [NotificationsPermissions::CHANNELS_MANAGE, fn (?string $a, array $t) => app(DeleteChannelConfigHandler::class)->handle(new DeleteChannelConfig($t['config'], $a))],
        'ListChannelConfigs' => [NotificationsPermissions::CHANNELS_VIEW, fn (?string $a) => app(ListChannelConfigsHandler::class)->handle(new ListChannelConfigs([], null, null, $a))],
        'GetChannelConfig' => [NotificationsPermissions::CHANNELS_VIEW, fn (?string $a, array $t) => app(GetChannelConfigHandler::class)->handle(new GetChannelConfig($t['config'], $a))],
        'CreateTemplate' => [NotificationsPermissions::TEMPLATES_MANAGE, fn (?string $a) => app(CreateTemplateHandler::class)->handle(new CreateTemplate(['key' => 'matrix.note', 'channel' => 'sms', 'locale' => 'en', 'subject' => null, 'body' => 'Hi', 'variables' => []], $a))],
        'UpdateTemplate' => [NotificationsPermissions::TEMPLATES_MANAGE, fn (?string $a, array $t) => app(UpdateTemplateHandler::class)->handle(new UpdateTemplate($t['template'], ['body' => 'Hi {{name}}'], $a))],
        'ActivateTemplate' => [NotificationsPermissions::TEMPLATES_MANAGE, fn (?string $a, array $t) => app(ActivateTemplateHandler::class)->handle(new ActivateTemplate($t['inactive_template'], $a))],
        'DeactivateTemplate' => [NotificationsPermissions::TEMPLATES_MANAGE, fn (?string $a, array $t) => app(DeactivateTemplateHandler::class)->handle(new DeactivateTemplate($t['template'], $a))],
        'ListTemplates' => [NotificationsPermissions::TEMPLATES_VIEW, fn (?string $a) => app(ListTemplatesHandler::class)->handle(new ListTemplates([], null, null, $a))],
        'GetTemplate' => [NotificationsPermissions::TEMPLATES_VIEW, fn (?string $a, array $t) => app(GetTemplateHandler::class)->handle(new GetTemplate($t['template'], $a))],
        'RecordConsent' => [NotificationsPermissions::CONSENTS_MANAGE, fn (?string $a, array $t) => app(RecordConsentHandler::class)->handle(new RecordConsent($t['customer'], ['channel' => 'email', 'category' => 'marketing', 'status' => 'opted_in', 'source' => 'staff'], $a))],
        'ListConsents' => [NotificationsPermissions::CONSENTS_VIEW, fn (?string $a, array $t) => app(ListConsentsHandler::class)->handle(new ListConsents($t['customer'], null, null, $a))],
        'ListDeliveries' => [NotificationsPermissions::DELIVERIES_VIEW, fn (?string $a) => app(ListDeliveriesHandler::class)->handle(new ListDeliveries([], null, null, $a))],
        'GetDelivery' => [NotificationsPermissions::DELIVERIES_VIEW, fn (?string $a, array $t) => app(GetDeliveryHandler::class)->handle(new GetDelivery((int) $t['delivery'], $a))],
        'CountDeliveries' => [NotificationsPermissions::DELIVERIES_VIEW, fn (?string $a) => app(CountDeliveriesHandler::class)->handle(new CountDeliveries([], $a))],
        'RetryDelivery' => [NotificationsPermissions::DELIVERIES_RETRY, fn (?string $a, array $t) => app(RetryDeliveryHandler::class)->handle(new RetryDelivery((int) $t['failed_delivery'], $a))],
        // The inbox (T-040b): the key gates the call, and the recipient is always the actor.
        'ListMyNotifications' => [NotificationsPermissions::INBOX_READ, fn (?string $a) => app(ListMyNotificationsHandler::class)->handle(new ListMyNotifications(null, null, null, $a))],
        'MarkNotificationRead' => [NotificationsPermissions::INBOX_READ, fn (?string $a, array $t) => app(MarkNotificationReadHandler::class)->handle(new MarkNotificationRead($t['notification'], $a))],
        'MarkAllNotificationsRead' => [NotificationsPermissions::INBOX_READ, fn (?string $a) => app(MarkAllNotificationsReadHandler::class)->handle(new MarkAllNotificationsRead($a))],
    ];
}

/**
 * The real targets a slice may name: one inactive config and one active one
 * (on another channel, so they never collide).
 *
 * @return array<string, string>
 */
function notificationsTargets(): array
{
    return [
        'config' => NotificationsSeed::config('email', 'log'),
        'active_config' => NotificationsSeed::config('sms', 'log', ['is_active' => true]),
        'template' => NotificationsSeed::template('matrix.target', 'email', 'en'),
        'customer' => NotificationsSeed::customer('Matrix customer'),
        'inactive_template' => NotificationsSeed::template('matrix.off', 'email', 'en', ['is_active' => false]),
        'delivery' => (string) NotificationsSeed::delivery(),
        'failed_delivery' => (string) NotificationsSeed::delivery(['status' => 'failed', 'error_code' => 'driver_error']),
        'notification' => NotificationsSeed::notification(NotificationsSeed::employee('matrix-inbox-owner')),
    ];
}

/**
 * Run a slice and return every SQL statement it issued on the tenant
 * connection.
 *
 * @param  callable(?string, array<string, string>): mixed  $slice
 * @param  array<string, string>  $targets
 * @return array{0: ?NotificationRefused, 1: list<string>}
 */
function notificationsRunRecorded(callable $slice, ?string $actor, array $targets): array
{
    $sql = [];
    NotificationsSeed::connection()->listen(static function ($query) use (&$sql): void {
        $sql[] = $query->sql;
    });

    $refused = null;

    try {
        $slice($actor, $targets);
    } catch (NotificationRefused $caught) {
        $refused = $caught;
    }

    return [$refused, $sql];
}

function notificationsTouchesNotificationTables(string $sql): bool
{
    return preg_match('/\b(channel_configs|notification_templates|notification_consents|deliveries|notifications)\b/i', $sql) === 1;
}

it('refuses a caller without the key before any notification statement runs, for every admin slice (AC-104)', function (string $name, string $callerKind) {
    [$key, $slice] = notificationsSlices()[$name];

    $targets = notificationsTargets();

    $actor = match ($callerKind) {
        'no key' => NotificationsSeed::nobody(),
        'every other key' => NotificationsSeed::actor('others', ...array_values(array_diff(NotificationsPermissions::KEYS, [$key]))),
        'null actor' => null,
        'deleted holder' => (function () use ($key): string {
            $id = NotificationsSeed::actor('ghost', $key);
            NotificationsSeed::connection()->table('employees')->where('id', $id)->update(['deleted_at' => NotificationsSeed::NOW]);

            return $id;
        })(),
        default => throw new \InvalidArgumentException($callerKind),
    };

    [$refused, $sql] = notificationsRunRecorded($slice, $actor, $targets);

    expect($refused)->not->toBeNull()
        ->and($refused->reason)->toBe(NotificationRefusal::NotPermitted)
        ->and($refused->context)->toBe(['permission' => $key]);

    expect(array_values(array_filter($sql, notificationsTouchesNotificationTables(...))))->toBe([]);
})->with(function () {
    foreach (array_keys(notificationsSlices()) as $name) {
        foreach (['no key', 'every other key', 'null actor', 'deleted holder'] as $kind) {
            yield "{$name} / {$kind}" => [$name, $kind];
        }
    }
});

it('lets the holder of exactly the key past authorization, for every admin slice (the control)', function (string $name) {
    [$key, $slice] = notificationsSlices()[$name];

    $targets = notificationsTargets();
    $actor = NotificationsSeed::actor('holder', $key);

    [$refused, $sql] = notificationsRunRecorded($slice, $actor, $targets);

    // Whatever else happens (success, or a rule refusing the fixture), it is
    // not an authorization refusal, and the slice did reach the tables.
    expect($refused?->reason)->not->toBe(NotificationRefusal::NotPermitted)
        ->and(array_values(array_filter($sql, notificationsTouchesNotificationTables(...))))->not->toBe([]);
})->with(array_keys(notificationsSlices()));

/**
 * The slices that are deliberately **not** in the matrix above, each a system
 * path with no actor (the calling module or the console has already decided).
 * A new slice is either a row of {@see notificationsSlices()} or an entry here
 * with its reason: the test below fails on any other.
 *
 * @return array<string, string>
 */
function notificationsExcludedSlices(): array
{
    return [
        'AttemptDelivery' => 'the consumer of a queued delivery; no actor (AC-105)',
        'DispatchDueDeliveries' => 'a console sweep; no actor (AC-59)',
        'PurgeDeliveries' => 'the console retention purge; no actor, its audit row has a null actor (T-040b B4, C-12)',
        'RequestNotification' => 'the published send contract; the calling module has authorised its own action (AC-105)',
    ];
}

it('lists every slice of the package either in the matrix or as an explicit exclusion (T-040b C-12)', function () {
    $directories = array_map('basename', glob(__DIR__.'/../../src/Features/*', GLOB_ONLYDIR) ?: []);
    sort($directories);

    $accounted = array_merge(array_keys(notificationsSlices()), array_keys(notificationsExcludedSlices()));
    sort($accounted);

    expect($directories)->toBe($accounted);
});

it('gives an employee holding every notification key only their own inbox, and no key reaches another employee\'s (B1)', function () {
    $admin = NotificationsSeed::admin();
    $other = NotificationsSeed::employee('inbox-neighbour');

    $mine = NotificationsSeed::notification($admin);
    $theirs = NotificationsSeed::notification($other);

    $list = app(ListMyNotificationsHandler::class)->handle(new ListMyNotifications(null, null, null, $admin));

    expect(array_column($list->items, 'id'))->toBe([$mine]);

    NotificationsRefusals::expect(NotificationRefusal::NotFound, fn () => app(MarkNotificationReadHandler::class)->handle(new MarkNotificationRead($theirs, $admin)));

    $marked = app(MarkAllNotificationsReadHandler::class)->handle(new MarkAllNotificationsRead($admin));

    expect($marked->marked)->toBe(1)
        ->and(NotificationsSeed::row('notifications', $theirs)['read_at'])->toBeNull()
        ->and(NotificationsSeed::row('notifications', $mine)['read_at'])->not->toBeNull();
});
