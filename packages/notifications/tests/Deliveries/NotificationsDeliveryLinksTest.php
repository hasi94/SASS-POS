<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Deliveries;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Notifications\DeliveryLinkRefusal;
use Flexipos\Contracts\Notifications\DeliveryLinkRefused;
use Flexipos\Contracts\Notifications\DeliveryLinks;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Deliveries\DatabaseDeliveryLinks;
use Flexipos\Notifications\Deliveries\DeliveryRows;
use Flexipos\Notifications\Features\AttemptDelivery\AttemptDelivery;
use Flexipos\Notifications\Features\AttemptDelivery\AttemptDeliveryHandler;
use Flexipos\Notifications\Features\AttemptDelivery\AttemptOutcome;
use Flexipos\Notifications\Support\TenantConnection;
use Flexipos\Notifications\Tests\Support\NotificationsSeed;
use Flexipos\Notifications\Tests\Support\RecordingDeliveryRows;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use LogicException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-040b plan step 26 - DeliveryLinks and its database answer (B14, B12;
| C-21)
|--------------------------------------------------------------------------
|
| The link check is called inside a transaction, as customers calls it. The
| shared lock itself is a clause the SQLite stand-in drops, so it is proved
| twice: by a rows double that records which read the check used, and by the
| statement the same read compiles to under the engine's grammar (executed on
| no engine).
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

function linksTarget(): DatabaseDeliveryLinks
{
    return new DatabaseDeliveryLinks(app(TenantConnection::class), app(DeliveryRows::class));
}

/**
 * Run the check inside a transaction, the way its caller does.
 */
function linksCheck(int $deliveryId, string $customerId, string $channel, ?DeliveryLinks $links = null): void
{
    $links ??= linksTarget();

    NotificationsSeed::connection()->transaction(
        static fn () => $links->assertLinkable($deliveryId, $customerId, $channel),
    );
}

function linksRefusal(int $deliveryId, string $customerId, string $channel): ?DeliveryLinkRefused
{
    try {
        linksCheck($deliveryId, $customerId, $channel);
    } catch (DeliveryLinkRefused $refused) {
        return $refused;
    }

    return null;
}

it('is bound to the database answer by the provider', function () {
    expect(app(DeliveryLinks::class))->toBeInstanceOf(DatabaseDeliveryLinks::class);
});

it('B14: outside a transaction it throws LogicException and reads nothing', function () {
    $customer = NotificationsSeed::customer();
    $id = NotificationsSeed::delivery(['recipient_id' => $customer]);

    $spy = new RecordingDeliveryRows(app(TenantConnection::class));

    expect(fn () => (new DatabaseDeliveryLinks(app(TenantConnection::class), $spy))->assertLinkable($id, $customer, 'email'))
        ->toThrow(LogicException::class)
        ->and($spy->calls)->toBe([]);
});

it('B14: inside a transaction it reads the delivery through the shared-lock read, and no other', function () {
    $customer = NotificationsSeed::customer();
    $id = NotificationsSeed::delivery(['recipient_id' => $customer]);

    $spy = new RecordingDeliveryRows(app(TenantConnection::class));

    linksCheck($id, $customer, 'email', new DatabaseDeliveryLinks(app(TenantConnection::class), $spy));

    expect($spy->calls)->toBe(['forShare:'.$id]);
});

it('B14: the shared-lock read compiles to LOCK IN SHARE MODE under the engine grammar', function () {
    $id = NotificationsSeed::delivery();
    $connection = NotificationsSeed::connection();
    $original = $connection->getQueryGrammar();
    $connection->setQueryGrammar(new MySqlGrammar($connection));

    try {
        $log = $connection->pretend(fn () => app(DeliveryRows::class)->forShare($id));
    } finally {
        $connection->setQueryGrammar($original);
    }

    expect(array_column($log, 'query'))->toHaveCount(1)
        ->and(array_column($log, 'query')[0])->toContain('from `deliveries`')->toContain('lock in share mode');
});

it('B14: a delivery to this customer on the matching channel passes, for each of the three channels', function (string $channel) {
    $customer = NotificationsSeed::customer();
    $id = NotificationsSeed::delivery(['recipient_id' => $customer, 'channel' => $channel]);

    expect(linksRefusal($id, $customer, $channel))->toBeNull();
})->with(['email', 'sms', 'whatsapp']);

it('B14: it answers delivery_not_found for an id nothing holds, naming delivery_id', function () {
    $refused = linksRefusal(987654, NotificationsSeed::customer(), 'email');

    expect($refused)->not->toBeNull()
        ->and($refused?->reason)->toBe(DeliveryLinkRefusal::DeliveryNotFound)
        ->and($refused?->field)->toBe('delivery_id');
});

it('B14: it answers delivery_customer_mismatch for another customer, for an employee recipient with the same id, and for a lower-case id of another customer', function () {
    $customer = NotificationsSeed::customer('Jane');
    $other = NotificationsSeed::customer('Other');

    $toOther = NotificationsSeed::delivery(['recipient_id' => $other]);
    $toEmployee = NotificationsSeed::delivery(['recipient_type' => 'employee', 'recipient_id' => $customer]);

    foreach ([$toOther, $toEmployee] as $id) {
        $refused = linksRefusal($id, $customer, 'email');

        expect($refused?->reason)->toBe(DeliveryLinkRefusal::DeliveryCustomerMismatch)
            ->and($refused?->field)->toBe('delivery_id');
    }

    // The same customer in any letter case still passes.
    expect(linksRefusal(NotificationsSeed::delivery(['recipient_id' => $customer]), strtolower($customer), 'email'))->toBeNull();
});

it('B14: it answers delivery_channel_mismatch for every pair outside the map', function (string $deliveryChannel, string $communicationChannel) {
    $customer = NotificationsSeed::customer();
    $id = NotificationsSeed::delivery(['recipient_id' => $customer, 'channel' => $deliveryChannel]);

    $refused = linksRefusal($id, $customer, $communicationChannel);

    expect($refused?->reason)->toBe(DeliveryLinkRefusal::DeliveryChannelMismatch)
        ->and($refused?->field)->toBe('delivery_id');
})->with([
    'email delivery, sms communication' => ['email', 'sms'],
    'sms delivery, email communication' => ['sms', 'email'],
    'whatsapp delivery, sms communication' => ['whatsapp', 'sms'],
    'email delivery, call communication' => ['email', 'call'],
    'email delivery, visit communication' => ['email', 'visit'],
    'email delivery, campaign communication' => ['email', 'campaign'],
    'push delivery, email communication' => ['push', 'email'],
    'in_app delivery, email communication' => ['in_app', 'email'],
    'webhook delivery, email communication' => ['webhook', 'email'],
]);

it('Q-4: no status rule applies, so a failed, suppressed or empty-recipient delivery is linkable', function (string $status) {
    $customer = NotificationsSeed::customer();
    $id = NotificationsSeed::delivery(['recipient_id' => $customer, 'status' => $status, 'recipient' => null]);

    expect(linksRefusal($id, $customer, 'email'))->toBeNull();
})->with(['queued', 'sent', 'delivered', 'failed', 'bounced', 'suppressed']);

it('B14: the customer check comes before the channel check', function () {
    $customer = NotificationsSeed::customer();
    $other = NotificationsSeed::customer('Other');
    $id = NotificationsSeed::delivery(['recipient_id' => $other, 'channel' => 'sms']);

    expect(linksRefusal($id, $customer, 'email')?->reason)->toBe(DeliveryLinkRefusal::DeliveryCustomerMismatch);
});

it('B12: a sent customer delivery writes no customer communication', function () {
    NotificationsSeed::config('email', 'log', ['is_active' => true, 'credentials' => null, 'from_address' => null]);
    $customer = NotificationsSeed::customer('Jane Doe', ['email' => 'jane@example.test']);
    $id = NotificationsSeed::delivery(['recipient_id' => $customer]);

    app()->instance(RunnerClock::class, RunnerClock::fixedAt('2026-11-10 10:00:00.000'));

    /** @var AttemptDeliveryHandler $handler */
    $handler = app(AttemptDeliveryHandler::class);

    expect($handler->handle(new AttemptDelivery($id)))->toBe(AttemptOutcome::Sent)
        ->and(NotificationsSeed::connection()->table('customer_communications')->count())->toBe(0);
});
