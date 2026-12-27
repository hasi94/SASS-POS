<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Features\RetryDelivery;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Features\AttemptDelivery\AttemptDelivery;
use Flexipos\Notifications\Features\AttemptDelivery\AttemptDeliveryHandler;
use Flexipos\Notifications\Features\AttemptDelivery\AttemptOutcome;
use Flexipos\Notifications\Features\DispatchDueDeliveries\DispatchDueDeliveries;
use Flexipos\Notifications\Features\DispatchDueDeliveries\DispatchDueDeliveriesHandler;
use Flexipos\Notifications\Features\PurgeDeliveries\PurgeDeliveries;
use Flexipos\Notifications\Features\PurgeDeliveries\PurgeDeliveriesHandler;
use Flexipos\Notifications\Features\RetryDelivery\RetryDelivery;
use Flexipos\Notifications\Features\RetryDelivery\RetryDeliveryHandler;
use Flexipos\Notifications\Features\RetryDelivery\RetryDeliveryResult;
use Flexipos\Notifications\Registry\NotificationsPermissions;
use Flexipos\Notifications\Tests\Support\NotificationsRefusals;
use Flexipos\Notifications\Tests\Support\NotificationsSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-040 plan step 17 - the manual retry (AC-79, AC-103, AC-104, AC-116)
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/notifications-fixture.php';

beforeEach(function () {
    AccessTenantFixture::boot();
    notificationsEnterTenant();

    app()->instance(RunnerClock::class, RunnerClock::fixedAt('2026-11-10 10:00:00.000'));
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

function retryDelivery(?string $actor, mixed $id): RetryDeliveryResult
{
    /** @var RetryDeliveryHandler $handler */
    $handler = app(RetryDeliveryHandler::class);

    return $handler->handle(new RetryDelivery($id, $actor));
}

function retrier(): string
{
    return NotificationsSeed::actor('retrier-'.bin2hex(random_bytes(3)), NotificationsPermissions::DELIVERIES_RETRY);
}

/**
 * @return array<string, mixed>
 */
function retryRow(int $id): array
{
    return (array) NotificationsSeed::connection()->table('deliveries')->where('id', $id)->first();
}

/**
 * @param  array<string, mixed>  $overrides
 */
function retryFailed(array $overrides = []): int
{
    return NotificationsSeed::delivery(array_merge([
        'status' => 'failed',
        'attempts' => 5,
        'provider' => 'log',
        'error_code' => 'max_attempts_exceeded',
        'error' => 'driver_error',
        'next_attempt_at' => '2026-11-10 09:30:00.000',
        'last_attempt_at' => '2026-11-10 09:30:00.000',
        'dispatched_at' => '2026-11-10 09:00:00.000',
    ], $overrides));
}

it('moves a failed delivery back to queued from one clock value, with one event and one audit row (AC-79, AC-103)', function () {
    $id = retryFailed();
    $actor = retrier();
    $ref = (string) retryRow($id)['ref'];

    $result = retryDelivery($actor, $id);

    expect($result->deliveryId)->toBe($id)
        ->and(retryRow($id))->toMatchArray([
            'status' => 'queued',
            'attempts' => 0,
            'error_code' => null,
            'error' => null,
            'next_attempt_at' => '2026-11-10 10:00:00.000',
            'dispatched_at' => '2026-11-10 10:00:00.000',
        ]);

    $outbox = NotificationsSeed::outbox();

    expect($outbox)->toHaveCount(1)
        ->and($outbox[0]['type'])->toBe('notification.delivery_requested')
        ->and($outbox[0]['aggregate_type'])->toBe('delivery')
        ->and($outbox[0]['aggregate_id'])->toBe($ref)
        ->and($outbox[0]['payload'])->toBe(['delivery_id' => $id]);

    expect(NotificationsSeed::onlyAuditRow())->toMatchArray([
        'module' => 'notifications',
        'actor_id' => $actor,
        'action' => 'notifications_delivery_retried',
        'subject_type' => 'delivery',
        'subject_id' => $ref,
        'before' => [
            'delivery_id' => $id,
            'status' => 'failed',
            'attempts' => 5,
            'error_code' => 'max_attempts_exceeded',
            'error' => 'driver_error',
        ],
        'after' => [
            'delivery_id' => $id,
            'status' => 'queued',
            'attempts' => 0,
            'error_code' => null,
            'error' => null,
        ],
    ]);
});

it('is not re-emitted by a dispatcher run straight after the retry (AC-116, the equal-timestamp case)', function () {
    retryDelivery(retrier(), retryFailed());

    /** @var DispatchDueDeliveriesHandler $dispatcher */
    $dispatcher = app(DispatchDueDeliveriesHandler::class);

    expect($dispatcher->handle(new DispatchDueDeliveries)->requeued)->toBe(0)
        ->and(NotificationsSeed::connection()->table('outbox_events')->count())->toBe(1);
});

it('refuses to retry a delivery that is not failed, writing nothing (AC-79, AC-70)', function (string $status) {
    $id = NotificationsSeed::delivery(['status' => $status]);
    $before = retryRow($id);

    NotificationsRefusals::expect(NotificationRefusal::InvalidTransition, fn () => retryDelivery(retrier(), $id));

    expect(retryRow($id))->toBe($before)
        ->and(NotificationsSeed::connection()->table('outbox_events')->count())->toBe(0)
        ->and(NotificationsSeed::audit())->toBe([]);
})->with(['queued', 'sent', 'delivered', 'bounced', 'suppressed']);

it('decides invalid_transition before delivery_expired: only a failed delivery can be expired (AC-79)', function () {
    $id = NotificationsSeed::delivery(['status' => 'sent', 'error_code' => 'expired']);

    NotificationsRefusals::expect(NotificationRefusal::InvalidTransition, fn () => retryDelivery(retrier(), $id));
});

it('refuses to retry a delivery the retention purge expired, as delivery_expired, writing nothing (AC-79)', function () {
    $id = retryFailed(['error_code' => 'expired', 'error' => null]);
    $before = retryRow($id);

    NotificationsRefusals::expect(NotificationRefusal::DeliveryExpired, fn () => retryDelivery(retrier(), $id));

    expect(retryRow($id))->toBe($before)
        ->and(NotificationsSeed::connection()->table('outbox_events')->count())->toBe(0)
        ->and(NotificationsSeed::audit())->toBe([]);
});

it('refuses an unknown delivery as delivery_not_found, and a bad id by name (AC-79)', function () {
    NotificationsRefusals::expect(NotificationRefusal::DeliveryNotFound, fn () => retryDelivery(retrier(), 999999));

    foreach (['abc', 0, -1, 1.5, '3', null] as $bad) {
        $refused = NotificationsRefusals::expect(NotificationRefusal::Validation, fn () => retryDelivery(retrier(), $bad));

        expect($refused->field)->toBe('delivery_id');
    }
});

it('refuses a caller without deliveries.retry before reading the delivery, so nothing about it is revealed (AC-104)', function () {
    $id = retryFailed();
    $before = retryRow($id);

    foreach ([null, NotificationsSeed::nobody(), NotificationsSeed::actor('viewer', NotificationsPermissions::DELIVERIES_VIEW, NotificationsPermissions::DELIVERIES_VIEW_CONTENT)] as $actor) {
        foreach ([$id, 999999] as $target) {
            $refused = NotificationsRefusals::expect(NotificationRefusal::NotPermitted, fn () => retryDelivery($actor, $target));

            expect($refused->context)->toBe(['permission' => 'notifications.deliveries.retry']);
        }
    }

    expect(retryRow($id))->toBe($before)
        ->and(NotificationsSeed::audit())->toBe([]);
});

it('re-checks consent at the next attempt: an opt-out recorded after the failure suppresses the retried delivery (AC-79, AC-65)', function () {
    $customer = NotificationsSeed::customer('Jane Doe', ['email' => 'jane@example.test']);
    $id = retryFailed(['recipient_id' => $customer, 'next_attempt_at' => null, 'dispatched_at' => null]);

    NotificationsSeed::consent($customer, 'email', 'transactional', 'opted_out', NotificationsSeed::employee('recorder'));

    retryDelivery(retrier(), $id);

    /** @var AttemptDeliveryHandler $attempt */
    $attempt = app(AttemptDeliveryHandler::class);

    expect($attempt->handle(new AttemptDelivery($id)))->toBe(AttemptOutcome::Suppressed)
        ->and(retryRow($id))->toMatchArray(['status' => 'suppressed', 'error_code' => 'consent_opted_out', 'attempts' => 0]);
});

it('can be retried again after failing again, each retry audited (AC-79, AC-103)', function () {
    $id = retryFailed();
    $actor = retrier();

    retryDelivery($actor, $id);

    NotificationsSeed::connection()->table('deliveries')->where('id', $id)->update(['status' => 'failed', 'attempts' => 1, 'error_code' => 'mailbox_unknown', 'error' => 'gone']);

    retryDelivery($actor, $id);

    $audit = NotificationsSeed::auditRows();

    expect($audit)->toHaveCount(2)
        ->and($audit[1]['before'])->toMatchArray(['error_code' => 'mailbox_unknown', 'error' => 'gone', 'attempts' => 1])
        ->and(NotificationsSeed::connection()->table('outbox_events')->count())->toBe(2);
});

it('does not retry another tenant\'s delivery (tenant scoping)', function () {
    $id = retryFailed();

    AccessTenantFixture::switchTo('tenant-b');

    NotificationsRefusals::expect(NotificationRefusal::DeliveryNotFound, fn () => retryDelivery(NotificationsSeed::actor('retrier-b', NotificationsPermissions::DELIVERIES_RETRY), $id));
});

it('refuses to retry a row the purge expired, end to end from a stale queued delivery (T-040b B4, C-13)', function () {
    $id = NotificationsSeed::delivery(['created_at' => '2026-05-01 09:00:00.000', 'updated_at' => '2026-05-01 09:00:00.000']);

    $result = app(PurgeDeliveriesHandler::class)->handle(new PurgeDeliveries);

    expect($result->expired)->toBe(1)
        ->and(retryRow($id))->toMatchArray(['status' => 'failed', 'error_code' => 'expired']);

    $outboxBefore = NotificationsSeed::connection()->table('outbox_events')->count();

    NotificationsRefusals::expect(NotificationRefusal::DeliveryExpired, fn () => retryDelivery(retrier(), $id));

    expect(retryRow($id))->toMatchArray(['status' => 'failed', 'error_code' => 'expired'])
        ->and(NotificationsSeed::connection()->table('outbox_events')->count())->toBe($outboxBefore);
});

it('refuses a failed row whose stored channel it cannot read as delivery_corrupt, never throwing (T-040b Q-3)', function () {
    $id = retryFailed(['channel' => 'carrier_pigeon', 'error_code' => 'delivery_corrupt', 'error' => 'The stored channel cannot be read.']);
    $before = retryRow($id);

    $refused = NotificationsRefusals::expect(NotificationRefusal::DeliveryCorrupt, fn () => retryDelivery(retrier(), $id));

    expect($refused->field)->toBe('delivery_id')
        ->and(retryRow($id))->toBe($before)
        ->and(NotificationsSeed::audit())->toBe([])
        ->and(NotificationsSeed::connection()->table('outbox_events')->count())->toBe(0);
});

it('refuses a row whose stored status it cannot read as delivery_corrupt, never throwing (T-040b Q-3, lead ruling)', function () {
    $id = retryFailed(['status' => 'in_limbo']);
    $before = retryRow($id);

    $refused = NotificationsRefusals::expect(NotificationRefusal::DeliveryCorrupt, fn () => retryDelivery(retrier(), $id));

    expect($refused->field)->toBe('delivery_id')
        ->and(retryRow($id))->toBe($before)
        ->and(NotificationsSeed::audit())->toBe([])
        ->and(NotificationsSeed::connection()->table('outbox_events')->count())->toBe(0);
});

it('still retries a delivery_corrupt row whose unreadable part is the category, not the channel (T-040b Q-3)', function () {
    $id = retryFailed(['category' => 'unheard_of', 'error_code' => 'delivery_corrupt', 'error' => 'The stored category cannot be read.']);

    retryDelivery(retrier(), $id);

    expect(retryRow($id))->toMatchArray(['status' => 'queued', 'attempts' => 0, 'error_code' => null]);
});
