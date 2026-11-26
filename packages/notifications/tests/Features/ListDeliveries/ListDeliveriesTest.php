<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Features\ListDeliveries;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Notifications\Features\ListDeliveries\ListDeliveries;
use Flexipos\Notifications\Features\ListDeliveries\ListDeliveriesHandler;
use Flexipos\Notifications\Registry\NotificationsPermissions;
use Flexipos\Notifications\Support\Page;
use Flexipos\Notifications\Tests\Support\NotificationsRefusals;
use Flexipos\Notifications\Tests\Support\NotificationsSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-040 plan step 17 - listing deliveries (AC-91, AC-92, AC-104)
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

/**
 * @param  array<array-key, mixed>  $filters
 */
function listDeliveries(?string $actor, array $filters = [], mixed $limit = null, mixed $cursor = null): Page
{
    /** @var ListDeliveriesHandler $handler */
    $handler = app(ListDeliveriesHandler::class);

    return $handler->handle(new ListDeliveries($filters, $limit, $cursor, $actor));
}

/**
 * @return list<int>
 */
function listedIds(Page $page): array
{
    return array_map(static fn (array $row): int => (int) $row['id'], $page->rows);
}

function listViewer(): string
{
    return NotificationsSeed::actor('viewer-'.bin2hex(random_bytes(3)), NotificationsPermissions::DELIVERIES_VIEW);
}

it('lists newest first by id, 25 to a page by default, and walks every page by cursor (AC-91)', function () {
    $ids = [];

    for ($i = 0; $i < 30; $i++) {
        $ids[] = NotificationsSeed::delivery();
    }

    $first = listDeliveries(listViewer());

    expect($first->rows)->toHaveCount(25)
        ->and(listedIds($first))->toBe(array_slice(array_reverse($ids), 0, 25))
        ->and($first->nextCursor)->not->toBeNull();

    $second = listDeliveries(listViewer(), [], null, $first->nextCursor);

    expect(listedIds($second))->toBe(array_slice(array_reverse($ids), 25))
        ->and($second->nextCursor)->toBeNull();
});

it('takes a page size of 1 to 100 and refuses anything else, never clamping (AC-91)', function () {
    for ($i = 0; $i < 3; $i++) {
        NotificationsSeed::delivery();
    }

    expect(listDeliveries(listViewer(), [], 1)->rows)->toHaveCount(1)
        ->and(listDeliveries(listViewer(), [], 100)->rows)->toHaveCount(3);

    foreach ([0, 101, -1, '5', 2.5, true] as $bad) {
        NotificationsRefusals::expect(NotificationRefusal::PageSizeInvalid, fn () => listDeliveries(listViewer(), [], $bad));
    }
});

it('refuses a cursor it did not produce as cursor_invalid (AC-91)', function (mixed $cursor) {
    NotificationsSeed::delivery();

    NotificationsRefusals::expect(NotificationRefusal::CursorInvalid, fn () => listDeliveries(listViewer(), [], null, $cursor));
})->with([
    'garbage' => ['not a cursor!'],
    'empty' => [''],
    'an integer' => [12],
    'wrong part count' => [rtrim(strtr(base64_encode('["1","2"]'), '+/', '-_'), '=')],
    'not a number' => [rtrim(strtr(base64_encode('["abc"]'), '+/', '-_'), '=')],
    'zero' => [rtrim(strtr(base64_encode('["0"]'), '+/', '-_'), '=')],
    'too large' => [rtrim(strtr(base64_encode('["99999999999999999999"]'), '+/', '-_'), '=')],
]);

it('filters by each of status, channel, recipient type and id, template key and category (AC-91)', function () {
    $recipient = NotificationsSeed::ulid();

    $sent = NotificationsSeed::delivery(['status' => 'sent']);
    $sms = NotificationsSeed::delivery(['channel' => 'sms']);
    $employee = NotificationsSeed::delivery(['recipient_type' => 'employee', 'channel' => 'in_app', 'category' => 'system']);
    $mine = NotificationsSeed::delivery(['recipient_id' => $recipient]);
    $other = NotificationsSeed::delivery(['template_key' => 'other.key']);
    $marketing = NotificationsSeed::delivery(['category' => 'marketing']);

    $viewer = listViewer();

    expect(listedIds(listDeliveries($viewer, ['status' => 'sent'])))->toBe([$sent])
        ->and(listedIds(listDeliveries($viewer, ['channel' => 'sms'])))->toBe([$sms])
        ->and(listedIds(listDeliveries($viewer, ['recipient_type' => 'employee'])))->toBe([$employee])
        ->and(listedIds(listDeliveries($viewer, ['recipient_id' => strtolower($recipient)])))->toBe([$mine])
        ->and(listedIds(listDeliveries($viewer, ['template_key' => 'other.key'])))->toBe([$other])
        ->and(listedIds(listDeliveries($viewer, ['category' => 'marketing'])))->toBe([$marketing])
        ->and(listedIds(listDeliveries($viewer, ['status' => 'sent', 'category' => 'transactional'])))->toBe([$sent])
        ->and(listedIds(listDeliveries($viewer, ['status' => 'bounced'])))->toBe([]);
});

it('refuses each invalid filter value, naming the filter (AC-91)', function (array $filters, string $field) {
    NotificationsSeed::delivery();

    $refused = NotificationsRefusals::capture(fn () => listDeliveries(listViewer(), $filters));

    expect($refused->reason)->toBe(NotificationRefusal::Validation)
        ->and($refused->field)->toBe($field);
})->with([
    'status cased' => [['status' => 'Sent'], 'status'],
    'status unknown' => [['status' => 'gone'], 'status'],
    'channel unknown' => [['channel' => 'pigeon'], 'channel'],
    'channel a list' => [['channel' => ['email']], 'channel'],
    'recipient type unknown' => [['recipient_type' => 'robot'], 'recipient_type'],
    'recipient id not a ulid' => [['recipient_id' => '12'], 'recipient_id'],
    'template key cased' => [['template_key' => 'Order.Receipt'], 'template_key'],
    'category unknown' => [['category' => 'urgent'], 'category'],
    'created_from loose date' => [['created_from' => '2026-1-5'], 'created_from'],
    'created_from not a date' => [['created_from' => '2026-02-30'], 'created_from'],
    'created_from with an offset' => [['created_from' => '2026-11-10T10:00:00+01:00'], 'created_from'],
    'created_from with a space' => [['created_from' => '2026-11-10 10:00:00'], 'created_from'],
    'created_from an integer' => [['created_from' => 20261110], 'created_from'],
    'created_to not a date' => [['created_to' => 'tomorrow'], 'created_to'],
    'created_to before created_from' => [['created_from' => '2026-11-10', 'created_to' => '2026-11-09'], 'created_to'],
]);

it('refuses a filter that does not exist, naming every offender (AC-91)', function () {
    $refused = NotificationsRefusals::capture(fn () => listDeliveries(listViewer(), ['status' => 'sent', 'color' => 'red', 'recipient' => 'x']));

    expect($refused->reason)->toBe(NotificationRefusal::Validation)
        ->and($refused->context)->toBe(['fields' => ['color', 'recipient']]);
});

it('filters by created_from and created_to, as dates and as UTC date-times (AC-91)', function () {
    $early = NotificationsSeed::delivery(['created_at' => '2026-11-09 23:59:59.999']);
    $midnight = NotificationsSeed::delivery(['created_at' => '2026-11-10 00:00:00.000']);
    $noon = NotificationsSeed::delivery(['created_at' => '2026-11-10 12:00:00.000']);
    $late = NotificationsSeed::delivery(['created_at' => '2026-11-10 23:59:59.999']);
    $next = NotificationsSeed::delivery(['created_at' => '2026-11-11 00:00:00.000']);

    $viewer = listViewer();

    // A date is the whole UTC day, both ends inclusive.
    expect(listedIds(listDeliveries($viewer, ['created_from' => '2026-11-10', 'created_to' => '2026-11-10'])))->toBe([$late, $noon, $midnight])
        ->and(listedIds(listDeliveries($viewer, ['created_from' => '2026-11-10'])))->toBe([$next, $late, $noon, $midnight])
        ->and(listedIds(listDeliveries($viewer, ['created_to' => '2026-11-09'])))->toBe([$early])
        // A UTC date-time is exact, from inclusive and to inclusive.
        ->and(listedIds(listDeliveries($viewer, ['created_from' => '2026-11-10T12:00:00Z', 'created_to' => '2026-11-10T12:00:00Z'])))->toBe([$noon])
        ->and(listedIds(listDeliveries($viewer, ['created_from' => '2026-11-10T00:00:00.000Z', 'created_to' => '2026-11-10T23:59:59.999Z'])))->toBe([$late, $noon, $midnight]);
});

it('omits the subject, the body and the in-app fields and masks the recipient without view_content, and shows them with it (AC-92)', function () {
    $email = NotificationsSeed::delivery(['recipient' => 'jane@example.test', 'in_app' => null]);
    $phone = NotificationsSeed::delivery(['channel' => 'sms', 'recipient' => '+15550123']);
    $none = NotificationsSeed::delivery(['channel' => 'in_app', 'recipient_type' => 'employee', 'category' => 'system', 'recipient' => null, 'in_app' => json_encode(['priority' => 'low', 'data' => ['k' => 'v'], 'action_url' => '/x'])]);

    $plain = listDeliveries(listViewer());

    $byId = [];

    foreach ($plain->rows as $row) {
        $byId[$row['id']] = $row;
    }

    expect($byId[$email]['recipient'])->toBe('j***@example.test')
        ->and($byId[$phone]['recipient'])->toBe('***23')
        ->and($byId[$none]['recipient'])->toBeNull();

    foreach ($byId as $row) {
        expect(array_intersect_key($row, array_flip(['subject', 'body', 'in_app'])))->toBe([]);
    }

    expect(json_encode($plain->rows, JSON_THROW_ON_ERROR))->not->toContain('jane@example.test');
    expect(json_encode($plain->rows, JSON_THROW_ON_ERROR))->not->toContain('Dear Jane');

    $full = NotificationsSeed::actor('full', NotificationsPermissions::DELIVERIES_VIEW, NotificationsPermissions::DELIVERIES_VIEW_CONTENT);

    $withContent = [];

    foreach (listDeliveries($full)->rows as $row) {
        $withContent[$row['id']] = $row;
    }

    expect($withContent[$email])->toMatchArray(['recipient' => 'jane@example.test', 'subject' => 'Hello Jane', 'body' => 'Dear Jane, thank you.', 'in_app' => null])
        ->and($withContent[$none]['in_app'])->toBe(['priority' => 'low', 'data' => ['k' => 'v'], 'action_url' => '/x']);
});

it('never exposes the idempotency key, its digest or the payload hash (AC-20 spirit, AC-92)', function () {
    NotificationsSeed::delivery(['idempotency_key' => 'SENTINEL-KEY-1']);

    $full = NotificationsSeed::actor('full', NotificationsPermissions::DELIVERIES_VIEW, NotificationsPermissions::DELIVERIES_VIEW_CONTENT);
    $row = listDeliveries($full)->rows[0];

    expect(array_intersect_key($row, array_flip(['idempotency_key', 'idempotency_key_hash', 'payload_hash'])))->toBe([])
        ->and(json_encode($row, JSON_THROW_ON_ERROR))->not->toContain('SENTINEL-KEY-1');
});

it('returns the documented metadata for a delivery, typed (AC-91)', function () {
    $id = NotificationsSeed::delivery(['attempts' => 2, 'provider' => 'log', 'error_code' => 'driver_error', 'error' => 'timed out']);
    $ref = (string) NotificationsSeed::connection()->table('deliveries')->where('id', $id)->value('ref');

    $row = listDeliveries(listViewer())->rows[0];

    expect($row)->toBe([
        'id' => $id,
        'ref' => $ref,
        'channel' => 'email',
        'template_key' => 'order.receipt',
        'locale' => 'en',
        'category' => 'transactional',
        'recipient_type' => 'customer',
        'recipient_id' => $row['recipient_id'],
        'recipient' => 'j***@example.test',
        'provider' => 'log',
        'status' => 'queued',
        'provider_ref' => null,
        'error_code' => 'driver_error',
        'error' => 'timed out',
        'attempts' => 2,
        'source_event_id' => null,
        'next_attempt_at' => NotificationsSeed::NOW,
        'last_attempt_at' => null,
        'dispatched_at' => NotificationsSeed::NOW,
        'sent_at' => null,
        'delivered_at' => null,
        'created_at' => NotificationsSeed::NOW,
        'updated_at' => NotificationsSeed::NOW,
    ]);
});

it('lists only the entered tenant\'s deliveries (tenant scoping)', function () {
    $mine = NotificationsSeed::delivery();
    $viewer = listViewer();

    expect(listedIds(listDeliveries($viewer)))->toBe([$mine]);

    AccessTenantFixture::switchTo('tenant-b');

    $otherViewer = listViewer();

    expect(listDeliveries($otherViewer)->rows)->toBe([]);
});

it('refuses a caller without deliveries.view before reading anything (AC-104)', function () {
    NotificationsSeed::delivery();

    foreach ([null, NotificationsSeed::nobody(), NotificationsSeed::actor('retrier', NotificationsPermissions::DELIVERIES_RETRY), NotificationsSeed::actor('content-only', NotificationsPermissions::DELIVERIES_VIEW_CONTENT)] as $actor) {
        NotificationsRefusals::expect(NotificationRefusal::NotPermitted, fn () => listDeliveries($actor));
    }
});
