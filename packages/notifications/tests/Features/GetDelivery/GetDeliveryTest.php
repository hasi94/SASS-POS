<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Features\GetDelivery;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Notifications\Features\GetDelivery\GetDelivery;
use Flexipos\Notifications\Features\GetDelivery\GetDeliveryHandler;
use Flexipos\Notifications\Registry\NotificationsPermissions;
use Flexipos\Notifications\Tests\Support\NotificationsRefusals;
use Flexipos\Notifications\Tests\Support\NotificationsSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-040 plan step 17 - one delivery (AC-92, AC-104)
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
 * @return array<string, mixed>
 */
function getDelivery(?string $actor, mixed $id): array
{
    /** @var GetDeliveryHandler $handler */
    $handler = app(GetDeliveryHandler::class);

    return $handler->handle(new GetDelivery($id, $actor));
}

it('returns the metadata with a masked recipient and no content for a holder of deliveries.view alone (AC-92)', function () {
    $id = NotificationsSeed::delivery(['recipient' => 'jane@example.test']);
    $viewer = NotificationsSeed::actor('viewer', NotificationsPermissions::DELIVERIES_VIEW);

    $row = getDelivery($viewer, $id);

    expect($row)->toMatchArray(['id' => $id, 'status' => 'queued', 'recipient' => 'j***@example.test'])
        ->and(array_intersect_key($row, array_flip(['subject', 'body', 'in_app'])))->toBe([]);

    expect(json_encode($row, JSON_THROW_ON_ERROR))->not->toContain('jane@example.test');
    expect(json_encode($row, JSON_THROW_ON_ERROR))->not->toContain('Dear Jane');
});

it('keeps a null recipient null when masked (AC-92)', function () {
    $id = NotificationsSeed::delivery(['channel' => 'in_app', 'recipient_type' => 'employee', 'category' => 'system', 'recipient' => null]);

    expect(getDelivery(NotificationsSeed::actor('viewer', NotificationsPermissions::DELIVERIES_VIEW), $id)['recipient'])->toBeNull();
});

it('returns the full address, subject, body and in-app fields with deliveries.view_content as well (AC-92)', function () {
    $id = NotificationsSeed::delivery(['recipient' => 'jane@example.test', 'in_app' => '{"priority":"high","data":{},"action_url":null}']);
    $reader = NotificationsSeed::actor('reader', NotificationsPermissions::DELIVERIES_VIEW, NotificationsPermissions::DELIVERIES_VIEW_CONTENT);

    expect(getDelivery($reader, $id))->toMatchArray([
        'recipient' => 'jane@example.test',
        'subject' => 'Hello Jane',
        'body' => 'Dear Jane, thank you.',
        'in_app' => ['priority' => 'high', 'data' => [], 'action_url' => null],
    ]);
});

it('does not let view_content alone read a delivery: it is a shaping decision, not a gate (AC-92, AC-104)', function () {
    $id = NotificationsSeed::delivery();

    NotificationsRefusals::expect(NotificationRefusal::NotPermitted, fn () => getDelivery(NotificationsSeed::actor('content-only', NotificationsPermissions::DELIVERIES_VIEW_CONTENT), $id));
});

it('refuses an unknown id as delivery_not_found (AC-92)', function () {
    $viewer = NotificationsSeed::actor('viewer', NotificationsPermissions::DELIVERIES_VIEW);

    NotificationsRefusals::expect(NotificationRefusal::DeliveryNotFound, fn () => getDelivery($viewer, 999999));
});

it('refuses an id that is not a positive whole number, naming the field (AC-92)', function (mixed $id) {
    $viewer = NotificationsSeed::actor('viewer', NotificationsPermissions::DELIVERIES_VIEW);

    $refused = NotificationsRefusals::expect(NotificationRefusal::Validation, fn () => getDelivery($viewer, $id));

    expect($refused->field)->toBe('delivery_id');
})->with(['text' => ['abc'], 'zero' => [0], 'negative' => [-3], 'a float' => [1.5], 'a numeric string' => ['12'], 'null' => [null], 'a bool' => [true]]);

it('refuses a caller without deliveries.view before it looks for the delivery, so a missing one is not revealed (AC-104)', function () {
    $id = NotificationsSeed::delivery();
    $nobody = NotificationsSeed::nobody();

    foreach ([$id, 999999] as $target) {
        $refused = NotificationsRefusals::expect(NotificationRefusal::NotPermitted, fn () => getDelivery($nobody, $target));

        expect($refused->context)->toBe(['permission' => 'notifications.deliveries.view']);
    }

    NotificationsRefusals::expect(NotificationRefusal::NotPermitted, fn () => getDelivery(null, $id));
});

it('does not find another tenant\'s delivery (tenant scoping)', function () {
    $id = NotificationsSeed::delivery();

    AccessTenantFixture::switchTo('tenant-b');

    $viewer = NotificationsSeed::actor('viewer-b', NotificationsPermissions::DELIVERIES_VIEW);

    NotificationsRefusals::expect(NotificationRefusal::DeliveryNotFound, fn () => getDelivery($viewer, $id));
});
