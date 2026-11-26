<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Notifications\DeliveryStatus;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRequest;
use Flexipos\Contracts\Notifications\NotificationSender;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Drivers\DriverRegistry;
use Flexipos\Notifications\Features\AttemptDelivery\AttemptDelivery;
use Flexipos\Notifications\Features\AttemptDelivery\AttemptDeliveryHandler;
use Flexipos\Notifications\Features\AttemptDelivery\AttemptOutcome;
use Flexipos\Notifications\Features\RetryDelivery\RetryDelivery;
use Flexipos\Notifications\Features\RetryDelivery\RetryDeliveryHandler;
use Flexipos\Notifications\Tests\Support\NotificationsRefusals;
use Flexipos\Notifications\Tests\Support\NotificationsSeed;
use Flexipos\Notifications\Tests\Support\SpyLogger;
use Psr\Log\LoggerInterface;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-040 QA - defects and gaps found by mutation and probing
|--------------------------------------------------------------------------
|
| - RULING-1 (AC-56): an in-app request that omits `priority` and a retry of
|   it that names the default `normal` are the same stored outcome. The spec
|   says the payload hash is over a canonical normalised form (an omitted
|   locale against `en` is normalised); the shipped code hashes the raw
|   `priority`, so the retry is refused as a conflict. Whether that is a
|   defect or a reading of "every request field" is a lead ruling; the test
|   pins what the code does today.
| - The attempt for sms, whatsapp and push: a mutant that swapped the channel
|   of the config lookup or of the driver lookup survived the developer suite,
|   which attempts e-mail only.
| - Item (f): a retried delivery whose address snapshot was missing fails
|   again by design; pinned so a later change is a conscious one.
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/notifications-fixture.php';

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

function qaGapAttempt(int $id): AttemptOutcome
{
    return app(AttemptDeliveryHandler::class)->handle(new AttemptDelivery($id));
}

/**
 * @return array<string, mixed>
 */
function qaGapDelivery(int $id): array
{
    return (array) NotificationsSeed::connection()->table('deliveries')->where('id', $id)->first();
}

/**
 * @return array<string, mixed>
 */
function qaGapConfig(string $id): array
{
    return (array) NotificationsSeed::connection()->table('channel_configs')->where('id', $id)->first();
}

it('RULING-1: an in-app replay that names the default priority is refused as a conflict, the hash covers the raw field (AC-56, characterisation)', function () {
    NotificationsSeed::template('alert.note', 'in_app', 'en');
    $employee = NotificationsSeed::employee('rcpt');

    /** @var NotificationSender $sender */
    $sender = app(NotificationSender::class);

    $request = fn (?string $priority): NotificationRequest => new NotificationRequest(
        'alert.note', 'in_app', null, 'employee', $employee, 'system', ['name' => 'Ann'], 'qa-prio-1', null, $priority, null, null,
    );

    $first = $sender->request($request(null));
    $refused = NotificationsRefusals::capture(fn () => $sender->request($request('normal')));

    // An omitted locale and `en` ARE one request (the developer tests it); an omitted priority and
    // `normal` store the same outcome but are NOT one request. Pinned, not endorsed: the lead
    // rules whether PayloadHash should normalise the default priority as it does the locale.
    expect($refused->reason)->toBe(NotificationRefusal::IdempotencyKeyConflict)
        ->and($refused->context)->toBe(['delivery_id' => $first->deliveryId])
        ->and(NotificationsSeed::connection()->table('deliveries')->count())->toBe(1);
});

it('attempts an sms, whatsapp or push delivery through that channel\'s own config and driver, never the e-mail one (AC-7, AC-24, AC-73)', function (string $channel) {
    $own = NotificationsSeed::config($channel, 'log', ['is_active' => true, 'daily_limit' => 10]);
    $mail = NotificationsSeed::config('email', 'null', ['is_active' => true]);
    $customer = NotificationsSeed::customer('Jane', ['email' => 'jane@example.test', 'phone' => '+15550100']);

    $id = NotificationsSeed::delivery([
        'channel' => $channel, 'recipient' => '+15550100', 'subject' => null, 'recipient_id' => $customer,
    ]);

    $spy = new SpyLogger;
    app()->instance(LoggerInterface::class, $spy);
    app()->forgetInstance(DriverRegistry::class);
    app()->forgetInstance(AttemptDeliveryHandler::class);

    expect(qaGapAttempt($id))->toBe(AttemptOutcome::Sent);

    $row = qaGapDelivery($id);
    $lines = array_values(array_filter($spy->records, static fn (array $record): bool => $record['message'] === 'notification.log_driver.sent'));

    // exactly one line, written by the driver built for THIS channel
    expect($lines)->toHaveCount(1)
        ->and($lines[0]['context']['channel'])->toBe($channel)
        ->and($row['status'])->toBe('sent')
        ->and($row['provider'])->toBe('log')
        // the log driver answers `log:<id>`, the null driver `null:<id>`
        ->and($row['provider_ref'])->toBe('log:'.$id)
        ->and(qaGapConfig($own)['sent_today'])->toBe(1)
        ->and(qaGapConfig($mail)['sent_today'])->toBe(0);
})->with(['sms', 'whatsapp', 'push']);

it('fails an sms delivery whose own channel has no active config even when e-mail has one (AC-24)', function () {
    NotificationsSeed::config('email', 'log', ['is_active' => true]);
    NotificationsSeed::config('sms', 'log', ['is_active' => false]);
    $customer = NotificationsSeed::customer('Jane', ['phone' => '+15550100']);

    $id = NotificationsSeed::delivery(['channel' => 'sms', 'recipient' => '+15550100', 'subject' => null, 'recipient_id' => $customer]);

    expect(qaGapAttempt($id))->toBe(AttemptOutcome::Failed)
        ->and(qaGapDelivery($id))->toMatchArray(['status' => 'failed', 'error_code' => 'channel_not_configured', 'attempts' => 0]);
});

it('keeps a retried address_missing delivery failing: the snapshot is not re-read (item f, by design, AC-67 and AC-79)', function () {
    NotificationsSeed::config('email', 'log', ['is_active' => true]);
    NotificationsSeed::template('order.receipt', 'email', 'en');
    $customer = NotificationsSeed::customer('Jane', ['email' => null]);
    $admin = NotificationsSeed::admin();

    /** @var NotificationSender $sender */
    $sender = app(NotificationSender::class);
    $receipt = $sender->request(new NotificationRequest('order.receipt', 'email', null, 'customer', $customer, 'transactional', ['name' => 'Jo'], 'qa-addr-1', null, null, null, null));

    expect($receipt->status)->toBe(DeliveryStatus::Failed)
        ->and($receipt->errorCode)->toBe('recipient_address_missing');

    // The shop now records the address, and an admin retries.
    NotificationsSeed::connection()->table('customers')->where('id', $customer)->update(['email' => 'jane@example.test']);

    app(RetryDeliveryHandler::class)->handle(new RetryDelivery($receipt->deliveryId, $admin));

    expect(qaGapDelivery($receipt->deliveryId))->toMatchArray(['status' => 'queued', 'attempts' => 0, 'recipient' => null])
        ->and(NotificationsSeed::connection()->table('outbox_events')->count())->toBe(1);

    expect(qaGapAttempt($receipt->deliveryId))->toBe(AttemptOutcome::Failed)
        ->and(qaGapDelivery($receipt->deliveryId))->toMatchArray(['status' => 'failed', 'error_code' => 'recipient_address_missing', 'attempts' => 0]);
});
