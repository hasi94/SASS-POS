<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Features\ListChannelConfigs;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Notifications\Channels\CredentialVault;
use Flexipos\Notifications\Features\ListChannelConfigs\ListChannelConfigs;
use Flexipos\Notifications\Features\ListChannelConfigs\ListChannelConfigsHandler;
use Flexipos\Notifications\Support\Page;
use Flexipos\Notifications\Tests\Support\NotificationsRefusals;
use Flexipos\Notifications\Tests\Support\NotificationsSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-040 plan step 11 - listing channel configs (AC-20, AC-25, AC-104)
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/notifications-fixture.php';

const NOTIFICATIONS_LIST_SENTINEL = 'SANDBOX-T040-NOT-A-SECRET-list';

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
 * @param  array<string, mixed>  $filters
 */
function listChannelConfigs(?string $actorId, array $filters = [], mixed $limit = null, mixed $cursor = null): Page
{
    /** @var ListChannelConfigsHandler $handler */
    $handler = app(ListChannelConfigsHandler::class);

    return $handler->handle(new ListChannelConfigs($filters, $limit, $cursor, $actorId));
}

it('lists configs ordered by channel then provider, with the one projection and never a credential (AC-20)', function () {
    $viewer = NotificationsSeed::actor('viewer', 'notifications.channels.view');
    $sealed = app(CredentialVault::class)->seal(['sandbox_token' => NOTIFICATIONS_LIST_SENTINEL]);

    $smsNull = NotificationsSeed::config('sms', 'null');
    $emailLog = NotificationsSeed::config('email', 'log', ['credentials' => $sealed, 'credentials_updated_at' => '2026-11-01 08:00:00.000', 'is_active' => true]);
    $emailNull = NotificationsSeed::config('email', 'null');

    $page = listChannelConfigs($viewer);

    expect(array_column($page->rows, 'id'))->toBe([$emailLog, $emailNull, $smsNull])
        ->and($page->nextCursor)->toBeNull()
        ->and(array_keys($page->rows[0]))->toBe([
            'id', 'created_at', 'updated_at', 'channel', 'provider', 'from_address', 'settings', 'is_active',
            'daily_limit', 'sent_today', 'sent_today_date', 'has_credentials', 'credentials_updated_at',
        ])
        ->and($page->rows[0]['has_credentials'])->toBeTrue()
        ->and($page->rows[0]['credentials_updated_at'])->toBe('2026-11-01 08:00:00.000')
        ->and($page->rows[1]['has_credentials'])->toBeFalse()
        ->and(json_encode($page->rows))->not->toContain(NOTIFICATIONS_LIST_SENTINEL)
        ->and(json_encode($page->rows))->not->toContain($sealed);
});

it('filters by channel and by is_active, and refuses a filter value it would have to coerce (AC-13)', function () {
    $viewer = NotificationsSeed::actor('viewer', 'notifications.channels.view');
    NotificationsSeed::config('email', 'log', ['is_active' => true]);
    NotificationsSeed::config('email', 'null');
    NotificationsSeed::config('sms', 'log');

    expect(listChannelConfigs($viewer, ['channel' => 'email'])->rows)->toHaveCount(2)
        ->and(listChannelConfigs($viewer, ['is_active' => true])->rows)->toHaveCount(1)
        ->and(listChannelConfigs($viewer, ['is_active' => false])->rows)->toHaveCount(2)
        ->and(listChannelConfigs($viewer, ['channel' => 'email', 'is_active' => false])->rows)->toHaveCount(1);

    foreach ([['channel' => 'Email'], ['channel' => 'fax'], ['is_active' => 'true'], ['is_active' => 1], ['bogus' => 'x']] as $bad) {
        NotificationsRefusals::expect(NotificationRefusal::Validation, fn () => listChannelConfigs($viewer, $bad), json_encode($bad));
    }
});

it('pages by an opaque cursor, refusing a page size it would have to clamp (AC-37)', function () {
    $viewer = NotificationsSeed::actor('viewer', 'notifications.channels.view');
    $ids = [
        NotificationsSeed::config('email', 'log'),
        NotificationsSeed::config('email', 'null'),
        NotificationsSeed::config('push', 'log'),
        NotificationsSeed::config('sms', 'log'),
        NotificationsSeed::config('whatsapp', 'null'),
    ];

    $first = listChannelConfigs($viewer, [], 2);
    $second = listChannelConfigs($viewer, [], 2, $first->nextCursor);
    $third = listChannelConfigs($viewer, [], 2, $second->nextCursor);

    expect(array_column($first->rows, 'id'))->toBe([$ids[0], $ids[1]])
        ->and($first->nextCursor)->not->toBeNull()
        ->and(array_column($second->rows, 'id'))->toBe([$ids[2], $ids[3]])
        ->and(array_column($third->rows, 'id'))->toBe([$ids[4]])
        ->and($third->nextCursor)->toBeNull();

    foreach ([0, 101, '5', -1] as $bad) {
        NotificationsRefusals::expect(NotificationRefusal::PageSizeInvalid, fn () => listChannelConfigs($viewer, [], $bad));
    }

    NotificationsRefusals::expect(NotificationRefusal::CursorInvalid, fn () => listChannelConfigs($viewer, [], 2, 'garbage!'));
});

it('returns an empty page, not a refusal, when there is nothing (AC-111)', function () {
    $page = listChannelConfigs(NotificationsSeed::actor('viewer', 'notifications.channels.view'));

    expect($page->rows)->toBe([])
        ->and($page->nextCursor)->toBeNull();
});

it('lists only its own tenant, and a credential sealed in A is absent from every column of B (AC-25)', function () {
    $viewerA = NotificationsSeed::actor('viewer', 'notifications.channels.view');
    $sealed = app(CredentialVault::class)->seal(['sandbox_token' => NOTIFICATIONS_LIST_SENTINEL]);
    $inA = NotificationsSeed::config('email', 'log', ['credentials' => $sealed, 'credentials_updated_at' => '2026-11-01 08:00:00.000']);

    expect(array_column(listChannelConfigs($viewerA)->rows, 'id'))->toBe([$inA]);

    AccessTenantFixture::switchTo('tenant-b');

    $viewerB = NotificationsSeed::actor('viewer-b', 'notifications.channels.view');
    $inB = NotificationsSeed::config('sms', 'null');

    $everyColumnOfB = json_encode(NotificationsSeed::connection()->table('channel_configs')->get()->all());

    expect(array_column(listChannelConfigs($viewerB)->rows, 'id'))->toBe([$inB])
        ->and($everyColumnOfB)->not->toContain($sealed)
        ->and($everyColumnOfB)->not->toContain($inA)
        ->and(json_encode(listChannelConfigs($viewerB)->rows))->not->toContain($inA);

    AccessTenantFixture::switchTo('tenant-a');

    expect(array_column(listChannelConfigs($viewerA)->rows, 'id'))->toBe([$inA]);
});
