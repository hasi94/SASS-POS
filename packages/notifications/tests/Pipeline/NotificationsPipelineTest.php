<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Pipeline;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Events\EventActor;
use Flexipos\Contracts\Events\EventEnvelope;
use Flexipos\Contracts\Notifications\DeliveryStatus;
use Flexipos\Contracts\Notifications\NotificationRequest;
use Flexipos\Contracts\Notifications\NotificationSender;
use Flexipos\Eventbus\Bus\InMemoryEventBus;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Pipeline\DeliveryRequestedConsumer;
use Flexipos\Notifications\Tests\Support\NotificationsSeed;
use Flexipos\Notifications\Tests\Support\SpyLogger;
use Illuminate\Support\Facades\Artisan;
use Psr\Log\LoggerInterface;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-040 plan step 16 - the pipeline end to end, on the in-memory bus
| (AC-2, AC-58)
|--------------------------------------------------------------------------
|
| Request, `eventbus:relay`, `eventbus:consume --group=notifications --once`,
| the `PluginPipelineTest` shape. AC-2's runtime half: the whole pipeline runs
| with every outbound request refused and the mail layer faked, and nothing is
| sent. A whole-suite offline run is not claimed (T-040 D-49).
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/notifications-fixture.php';

beforeEach(function () {
    AccessTenantFixture::boot();
    notificationsEnterTenant();

    app()->instance(RunnerClock::class, RunnerClock::fixedAt('2026-11-10 10:00:00.000'));
});

afterEach(function () {
    if (tenancy()->current()->hasTenant()) {
        tenancy()->leave();
    }

    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * Relay the outbox, then run the notifications consumer once, outside any
 * tenant scope the way the bus's own commands run.
 */
function pipelineDrain(): void
{
    tenancy()->leave();

    expect(Artisan::call('eventbus:relay', ['--once' => true, '--tenant' => ['tenant-a']]))->toBe(0)
        ->and(Artisan::call('eventbus:consume', ['--group' => ['notifications'], '--once' => true]))->toBe(0);

    notificationsEnterTenant();
}

/**
 * @param  array<string, mixed>  $payload
 */
function pipelineEnvelope(array $payload, string $type = 'notification.delivery_requested'): EventEnvelope
{
    return new EventEnvelope(NotificationsSeed::ulid(), 'tenant-a', $type, 1, 'delivery', NotificationsSeed::ulid(), null, $payload, '2026-11-10 10:00:00.000', null, null, EventActor::system());
}

it('sends a message end to end with every outbound request refused and the mail layer faked (AC-2)', function () {
    \Http::preventStrayRequests();
    \Mail::fake();

    $customer = NotificationsSeed::customer('Jane Doe', ['email' => 'jane@example.test']);
    NotificationsSeed::config('email', 'log', ['is_active' => true]);
    NotificationsSeed::template('order.receipt', 'email', 'en');

    $receipt = app(NotificationSender::class)->request(new NotificationRequest('order.receipt', 'email', null, 'customer', $customer, 'transactional', ['name' => 'Jane'], 'pipe-1', null, null, null, null));

    expect($receipt->status)->toBe(DeliveryStatus::Queued);

    pipelineDrain();

    $row = (array) NotificationsSeed::connection()->table('deliveries')->where('id', $receipt->deliveryId)->first();

    expect($row)->toMatchArray(['status' => 'sent', 'provider' => 'log', 'attempts' => 1, 'provider_ref' => 'log:'.$receipt->deliveryId])
        ->and(NotificationsSeed::connection()->table('channel_configs')->value('sent_today'))->toBe(1);

    \Mail::assertNothingSent();
});

it('delivers an in-app notification end to end (AC-83)', function () {
    $employee = NotificationsSeed::employee('rcpt');
    NotificationsSeed::template('alert.note', 'in_app', 'en');

    $receipt = app(NotificationSender::class)->request(new NotificationRequest('alert.note', 'in_app', null, 'employee', $employee, 'system', ['name' => 'Ann'], 'pipe-2', null, 'high', ['sku' => 'A1'], '/stock/A1'));

    pipelineDrain();

    expect(NotificationsSeed::connection()->table('deliveries')->where('id', $receipt->deliveryId)->value('status'))->toBe('delivered')
        ->and((array) NotificationsSeed::connection()->table('notifications')->first())->toMatchArray([
            'recipient_employee_id' => $employee,
            'type' => 'alert.note',
            'title' => 'Hello Ann',
            'priority' => 'high',
            'action_url' => '/stock/A1',
            'delivery_id' => $receipt->deliveryId,
        ]);
});

it('acknowledges a redelivered event for a delivery that is already sent, changing nothing (AC-58)', function () {
    $customer = NotificationsSeed::customer('Jane Doe', ['email' => 'jane@example.test']);
    NotificationsSeed::config('email', 'log', ['is_active' => true]);
    NotificationsSeed::template('order.receipt', 'email', 'en');

    $receipt = app(NotificationSender::class)->request(new NotificationRequest('order.receipt', 'email', null, 'customer', $customer, 'transactional', ['name' => 'Jane'], 'pipe-3', null, null, null, null));

    pipelineDrain();

    $after = (array) NotificationsSeed::connection()->table('deliveries')->where('id', $receipt->deliveryId)->first();

    // The same event again, as a crash between acting and acknowledging would present it.
    app(DeliveryRequestedConsumer::class)->handle(pipelineEnvelope(['delivery_id' => $receipt->deliveryId]));
    pipelineDrain();

    expect((array) NotificationsSeed::connection()->table('deliveries')->where('id', $receipt->deliveryId)->first())->toBe($after)
        ->and(NotificationsSeed::connection()->table('channel_configs')->value('sent_today'))->toBe(1);

    tenancy()->leave();
    $bus = app(InMemoryEventBus::class);
    expect($bus->pending((string) config('eventbus.stream'), 'notifications', 10))->toBe([]);
});

it('does nothing for a delivery that is not yet due (AC-58)', function () {
    $id = NotificationsSeed::delivery(['next_attempt_at' => '2026-11-10 11:00:00.000']);
    $before = (array) NotificationsSeed::connection()->table('deliveries')->where('id', $id)->first();

    app(DeliveryRequestedConsumer::class)->handle(pipelineEnvelope(['delivery_id' => $id]));

    expect((array) NotificationsSeed::connection()->table('deliveries')->where('id', $id)->first())->toBe($before);
});

it('logs and acknowledges an event for a delivery that no longer exists, without throwing (AC-58)', function () {
    $spy = new SpyLogger;
    app()->instance(LoggerInterface::class, $spy);

    app(DeliveryRequestedConsumer::class)->handle(pipelineEnvelope(['delivery_id' => 424242]));

    expect($spy->records)->toHaveCount(1)
        ->and($spy->records[0]['level'])->toBe('info')
        ->and($spy->records[0]['context'])->toBe(['delivery_id' => 424242]);
});

it('logs and acknowledges a payload whose delivery id is not a whole number, without throwing (AC-58)', function (array $payload) {
    $spy = new SpyLogger;
    app()->instance(LoggerInterface::class, $spy);

    app(DeliveryRequestedConsumer::class)->handle(pipelineEnvelope($payload));

    expect($spy->records)->toHaveCount(1)
        ->and($spy->records[0]['level'])->toBe('warning')
        ->and(NotificationsSeed::connection()->table('deliveries')->count())->toBe(0);
})->with([
    'a string' => [['delivery_id' => '12']],
    'a float' => [['delivery_id' => 1.5]],
    'zero' => [['delivery_id' => 0]],
    'negative' => [['delivery_id' => -4]],
    'missing' => [['other' => 1]],
    'null' => [['delivery_id' => null]],
    'an array' => [['delivery_id' => [1]]],
]);

it('declares the group and the one event type it consumes (AC-58)', function () {
    $consumer = app(DeliveryRequestedConsumer::class);

    expect($consumer->group())->toBe('notifications')
        ->and($consumer->eventTypes())->toBe(['notification.delivery_requested']);
});
