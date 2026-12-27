<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Features\ListMyNotifications;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Notifications\Features\ListMyNotifications\ListMyNotifications;
use Flexipos\Notifications\Features\ListMyNotifications\ListMyNotificationsHandler;
use Flexipos\Notifications\Features\ListMyNotifications\ListMyNotificationsResult;
use Flexipos\Notifications\Registry\NotificationsPermissions;
use Flexipos\Notifications\Tests\Support\NotificationsRefusals;
use Flexipos\Notifications\Tests\Support\NotificationsSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-040b plan step 22 - listing one's own inbox (B1)
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/notifications-fixture.php';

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

function listMine(?string $actor, mixed $unread = null, mixed $limit = null, mixed $cursor = null): ListMyNotificationsResult
{
    /** @var ListMyNotificationsHandler $handler */
    $handler = app(ListMyNotificationsHandler::class);

    return $handler->handle(new ListMyNotifications($unread, $limit, $cursor, $actor));
}

/**
 * @return list<string>
 */
function inboxIds(ListMyNotificationsResult $result): array
{
    return array_map(static fn (array $row): string => (string) $row['id'], $result->items);
}

function inboxReader(string $code = 'reader'): string
{
    return NotificationsSeed::actor($code, NotificationsPermissions::INBOX_READ);
}

it('returns only the actor\'s own notifications, newest first (B1)', function () {
    $me = inboxReader();
    $other = NotificationsSeed::employee('someone-else');

    $old = NotificationsSeed::notification($me, ['created_at' => '2026-11-10 08:00:00.000']);
    $new = NotificationsSeed::notification($me, ['created_at' => '2026-11-10 10:00:00.000']);
    NotificationsSeed::notification($other, ['created_at' => '2026-11-10 09:00:00.000']);

    expect(inboxIds(listMine($me)))->toBe([$new, $old]);
});

it('breaks a tie on created_at by id descending, and walks every page by cursor without a gap or a repeat (B1)', function () {
    $me = inboxReader();
    $ids = [];

    for ($i = 0; $i < 7; $i++) {
        $ids[] = NotificationsSeed::notification($me, ['created_at' => '2026-11-10 09:00:00.000']);
    }

    rsort($ids);

    $seen = [];
    $cursor = null;
    $pages = 0;

    do {
        $page = listMine($me, null, 3, $cursor);
        $seen = [...$seen, ...inboxIds($page)];
        $cursor = $page->nextCursor;
        $pages++;
    } while ($cursor !== null && $pages < 10);

    expect($seen)->toBe($ids)
        ->and($pages)->toBe(3);
});

it('pages across different created_at values in order (B1)', function () {
    $me = inboxReader();
    $a = NotificationsSeed::notification($me, ['created_at' => '2026-11-10 09:00:00.001']);
    $b = NotificationsSeed::notification($me, ['created_at' => '2026-11-10 09:00:00.002']);
    $c = NotificationsSeed::notification($me, ['created_at' => '2026-11-10 09:00:00.003']);

    $first = listMine($me, null, 2);
    $second = listMine($me, null, 2, $first->nextCursor);

    expect(inboxIds($first))->toBe([$c, $b])
        ->and(inboxIds($second))->toBe([$a])
        ->and($second->nextCursor)->toBeNull();
});

it('pages 25 by default and takes 1 to 100, refusing 0, 101 and a string (B1)', function () {
    $me = inboxReader();

    for ($i = 0; $i < 30; $i++) {
        NotificationsSeed::notification($me);
    }

    expect(listMine($me)->items)->toHaveCount(25)
        ->and(listMine($me, null, 1)->items)->toHaveCount(1)
        ->and(listMine($me, null, 100)->items)->toHaveCount(30);

    foreach ([0, 101, -1, '5', 2.5, true] as $bad) {
        NotificationsRefusals::expect(NotificationRefusal::PageSizeInvalid, fn () => listMine($me, null, $bad));
    }
});

it('filters by unread, and reports the unread total of the whole inbox whatever the filter and the page (B1)', function () {
    $me = inboxReader();

    $unreadA = NotificationsSeed::notification($me, ['created_at' => '2026-11-10 09:00:00.001']);
    $unreadB = NotificationsSeed::notification($me, ['created_at' => '2026-11-10 09:00:00.002']);
    $read = NotificationsSeed::notification($me, ['created_at' => '2026-11-10 09:00:00.003', 'read_at' => '2026-11-10 09:30:00.000']);
    NotificationsSeed::notification(NotificationsSeed::employee('stranger'));

    $all = listMine($me);
    $unread = listMine($me, true);
    $onlyRead = listMine($me, false);
    $paged = listMine($me, true, 1);

    expect(inboxIds($all))->toBe([$read, $unreadB, $unreadA])
        ->and(inboxIds($unread))->toBe([$unreadB, $unreadA])
        ->and(inboxIds($onlyRead))->toBe([$read])
        ->and($all->unreadTotal)->toBe(2)
        ->and($unread->unreadTotal)->toBe(2)
        ->and($onlyRead->unreadTotal)->toBe(2)
        ->and($paged->unreadTotal)->toBe(2)
        ->and($paged->items)->toHaveCount(1);
});

it('reports zero and an empty page for an empty inbox (B1)', function () {
    $result = listMine(inboxReader());

    expect($result->items)->toBe([])
        ->and($result->nextCursor)->toBeNull()
        ->and($result->unreadTotal)->toBe(0);
});

it('refuses an unread filter that is not a boolean, naming it (B1)', function (mixed $bad) {
    $refused = NotificationsRefusals::capture(fn () => listMine(inboxReader(), $bad));

    expect($refused->reason)->toBe(NotificationRefusal::Validation)
        ->and($refused->field)->toBe('unread');
})->with([
    'a string' => ['true'],
    'an integer' => [1],
    'zero' => [0],
    'an empty string' => [''],
    'a list' => [[true]],
]);

it('refuses a cursor it did not produce as cursor_invalid (B1)', function (mixed $cursor) {
    $me = inboxReader();
    NotificationsSeed::notification($me);

    NotificationsRefusals::expect(NotificationRefusal::CursorInvalid, fn () => listMine($me, null, null, $cursor));
})->with([
    'garbage' => ['not a cursor!'],
    'empty' => [''],
    'an integer' => [12],
    'one part' => [rtrim(strtr(base64_encode('["2026-11-10 09:00:00.000"]'), '+/', '-_'), '=')],
    'a loose date' => [rtrim(strtr(base64_encode('["2026-11-10","01ARZ3NDEKTSV4RRFFQ69G5FAV"]'), '+/', '-_'), '=')],
    'an id that is not a ulid' => [rtrim(strtr(base64_encode('["2026-11-10 09:00:00.000","12"]'), '+/', '-_'), '=')],
]);

it('projects each notification to the documented shape and nothing else (B1, C-11)', function () {
    $me = inboxReader();
    $id = NotificationsSeed::notification($me, [
        'type' => 'order.ready',
        'title' => 'Ready',
        'body' => 'Come and get it.',
        'data' => json_encode(['order' => 7]),
        'priority' => 'high',
        'action_url' => '/orders/7',
        'delivery_id' => NotificationsSeed::delivery(['channel' => 'in_app']),
    ]);

    $row = listMine($me)->items[0];

    expect(array_keys($row))->toBe(['id', 'type', 'title', 'body', 'data', 'priority', 'action_url', 'read_at', 'created_at'])
        ->and($row['id'])->toBe($id)
        ->and($row['type'])->toBe('order.ready')
        ->and($row['data'])->toBe(['order' => 7])
        ->and($row['priority'])->toBe('high')
        ->and($row['action_url'])->toBe('/orders/7')
        ->and($row['read_at'])->toBeNull();
});

it('keeps an empty data an object and a null data null (C-11)', function () {
    $me = inboxReader();
    NotificationsSeed::notification($me, ['created_at' => '2026-11-10 09:00:00.002', 'data' => '{}']);
    NotificationsSeed::notification($me, ['created_at' => '2026-11-10 09:00:00.001', 'data' => null]);

    $items = listMine($me)->items;

    expect($items[0]['data'])->toBeInstanceOf(\stdClass::class)
        ->and(json_encode($items[0]['data']))->toBe('{}')
        ->and($items[1]['data'])->toBeNull();
});

it('refuses a caller without inbox.read, a null actor and every other key, before any read (AC-104)', function () {
    $reader = inboxReader();
    NotificationsSeed::notification($reader);

    $others = array_values(array_diff(NotificationsPermissions::KEYS, [NotificationsPermissions::INBOX_READ]));

    foreach ([NotificationsSeed::nobody(), NotificationsSeed::actor('others', ...$others), null] as $actor) {
        $refused = NotificationsRefusals::expect(NotificationRefusal::NotPermitted, fn () => listMine($actor));

        expect($refused->context)->toBe(['permission' => NotificationsPermissions::INBOX_READ]);
    }
});
