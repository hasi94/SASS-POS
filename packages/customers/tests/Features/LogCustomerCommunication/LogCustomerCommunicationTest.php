<?php

declare(strict_types=1);

namespace Flexipos\Customers\Tests\Features\LogCustomerCommunication;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Notifications\DeliveryLinkRefusal;
use Flexipos\Contracts\Notifications\DeliveryLinkRefused;
use Flexipos\Customers\Exceptions\CustomersRefusal;
use Flexipos\Customers\Features\LogCustomerCommunication\LogCustomerCommunication;
use Flexipos\Customers\Features\LogCustomerCommunication\LogCustomerCommunicationHandler;
use Flexipos\Customers\Features\LogCustomerCommunication\LogCustomerCommunicationResult;
use Flexipos\Customers\Tests\Support\CustomersRefusals;
use Flexipos\Customers\Tests\Support\CustomersSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-028 plan step 14 - logging a customer communication (AC-35)
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/customers-fixture.php';

beforeEach(function () {
    AccessTenantFixture::boot();
    customersEnterTenant();

    app()->instance(RunnerClock::class, RunnerClock::fixedAt('2026-11-10 18:00:00.000'));
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function logCommunicationInput(array $overrides = []): array
{
    return array_merge(['channel' => 'call', 'direction' => 'out'], $overrides);
}

/**
 * @param  array<string, mixed>  $fields
 */
function logCustomerCommunication(array $fields, ?string $actorId = null): LogCustomerCommunicationResult
{
    /** @var LogCustomerCommunicationHandler $handler */
    $handler = app(LogCustomerCommunicationHandler::class);

    return $handler->handle(new LogCustomerCommunication($fields, $actorId));
}

it('logs a communication, defaulting occurred_at to now, with one audit row', function () {
    $customerId = CustomersSeed::customer('Jane');

    $result = logCustomerCommunication(logCommunicationInput(['customer_id' => $customerId]));

    $row = (array) CustomersSeed::connection()->table('customer_communications')->where('id', $result->communicationId)->first();

    expect($row['channel'])->toBe('call')
        ->and($row['direction'])->toBe('out')
        ->and($row['occurred_at'])->toBe('2026-11-10 18:00:00.000');

    expect(CustomersSeed::onlyAuditRow())->toMatchArray([
        'module' => 'customers',
        'action' => 'customer_communication_logged',
        'subject_type' => 'customer_communication',
        'subject_id' => $result->communicationId,
        'before' => null,
    ]);
});

it('keeps a supplied occurred_at exactly', function () {
    $customerId = CustomersSeed::customer('Jane');

    $result = logCustomerCommunication(logCommunicationInput(['customer_id' => $customerId, 'occurred_at' => '2026-01-01 00:00:00.000']));

    $row = (array) CustomersSeed::connection()->table('customer_communications')->where('id', $result->communicationId)->first();
    expect($row['occurred_at'])->toBe('2026-01-01 00:00:00.000');
});

it('refuses each bad enum', function () {
    $customerId = CustomersSeed::customer('Jane');

    CustomersRefusals::expect(CustomersRefusal::Validation, fn () => logCustomerCommunication(logCommunicationInput(['customer_id' => $customerId, 'channel' => 'fax'])));
    CustomersRefusals::expect(CustomersRefusal::Validation, fn () => logCustomerCommunication(logCommunicationInput(['customer_id' => $customerId, 'direction' => 'sideways'])));
});

it('refuses an unknown employee', function () {
    $customerId = CustomersSeed::customer('Jane');

    CustomersRefusals::expect(CustomersRefusal::NotFound, fn () => logCustomerCommunication(logCommunicationInput(['customer_id' => $customerId, 'employee_id' => (string) Str::ulid()])));
});

/*
|--------------------------------------------------------------------------
| T-040b step 26 - the owed delivery link (B9, B10, B15; C-19, C-22)
|--------------------------------------------------------------------------
|
| Deliveries are seeded by raw insert under their own helper: this package may
| not name a notification class in src, and its tests read `deliveries` only to
| prove the link, through the published `DeliveryLinks` contract.
*/

/**
 * @param  array<string, mixed>  $overrides
 */
function logCommunicationDelivery(string $customerId, array $overrides = []): int
{
    static $sequence = 0;
    $sequence++;

    return (int) CustomersSeed::connection()->table('deliveries')->insertGetId(array_merge([
        'ref' => strtoupper((string) Str::ulid()),
        'channel' => 'email',
        'template_key' => 'order.receipt',
        'locale' => 'en',
        'category' => 'transactional',
        'recipient_type' => 'customer',
        'recipient_id' => $customerId,
        'recipient' => 'jane@example.test',
        'status' => 'sent',
        'attempts' => 1,
        'idempotency_key' => 'log-comm-'.$sequence,
        'idempotency_key_hash' => hash('sha256', 'log-comm-'.$sequence),
        'payload_hash' => str_repeat('a', 64),
        'created_at' => CustomersSeed::NOW,
        'updated_at' => CustomersSeed::NOW,
    ], $overrides));
}

it('B9: links a delivery to the communication and the audit row carries delivery_id', function () {
    $customerId = CustomersSeed::customer('Jane');
    $deliveryId = logCommunicationDelivery($customerId);

    $result = logCustomerCommunication(logCommunicationInput(['customer_id' => $customerId, 'channel' => 'email', 'delivery_id' => $deliveryId]));

    $row = (array) CustomersSeed::connection()->table('customer_communications')->where('id', $result->communicationId)->first();

    expect((int) $row['delivery_id'])->toBe($deliveryId);

    $audit = CustomersSeed::onlyAuditRow();

    expect($audit['after'])->toHaveKey('delivery_id')
        ->and((int) $audit['after']['delivery_id'])->toBe($deliveryId);
});

it('B9: no delivery_id, or an explicit null, stores null (the field was not supplied)', function () {
    $customerId = CustomersSeed::customer('Jane');

    $plain = logCustomerCommunication(logCommunicationInput(['customer_id' => $customerId]));
    $null = logCustomerCommunication(logCommunicationInput(['customer_id' => $customerId, 'delivery_id' => null]));

    foreach ([$plain, $null] as $result) {
        expect(CustomersSeed::connection()->table('customer_communications')->where('id', $result->communicationId)->value('delivery_id'))->toBeNull();
    }
});

it('B10: two communications can name one delivery, and a failed delivery can be linked (Q-4: no status rule)', function () {
    $customerId = CustomersSeed::customer('Jane');
    $deliveryId = logCommunicationDelivery($customerId, ['status' => 'failed', 'recipient' => null, 'error_code' => 'consent_missing']);

    $first = logCustomerCommunication(logCommunicationInput(['customer_id' => $customerId, 'channel' => 'email', 'delivery_id' => $deliveryId]));
    $second = logCustomerCommunication(logCommunicationInput(['customer_id' => $customerId, 'channel' => 'email', 'delivery_id' => $deliveryId]));

    expect($first->communicationId)->not->toBe($second->communicationId)
        ->and(CustomersSeed::connection()->table('customer_communications')->where('delivery_id', $deliveryId)->count())->toBe(2);
});

it('B9: the three link refusals surface unwrapped, naming delivery_id, and nothing is inserted', function (string $case, DeliveryLinkRefusal $reason) {
    $customerId = CustomersSeed::customer('Jane');
    $other = CustomersSeed::customer('Other');

    $deliveryId = $case === 'missing'
        ? 987654
        : ($case === 'customer' ? logCommunicationDelivery($other) : logCommunicationDelivery($customerId, ['channel' => 'sms']));

    $before = CustomersSeed::connection()->table('customer_communications')->count();
    $refused = null;

    try {
        logCustomerCommunication(logCommunicationInput(['customer_id' => $customerId, 'channel' => 'email', 'delivery_id' => $deliveryId]));
    } catch (DeliveryLinkRefused $caught) {
        $refused = $caught;
    }

    expect($refused)->not->toBeNull()
        ->and($refused?->reason)->toBe($reason)
        ->and($refused?->field)->toBe('delivery_id')
        ->and($refused?->getMessage())->not->toContain('jane@example.test')
        ->and(CustomersSeed::connection()->table('customer_communications')->count())->toBe($before)
        ->and(CustomersSeed::audit())->toBe([]);
})->with([
    'no such delivery' => ['missing', DeliveryLinkRefusal::DeliveryNotFound],
    'another customers delivery' => ['customer', DeliveryLinkRefusal::DeliveryCustomerMismatch],
    'another channel' => ['channel', DeliveryLinkRefusal::DeliveryChannelMismatch],
]);

it('B9: an inbound communication carrying a delivery id is refused delivery_requires_outbound, naming delivery_id (C-22)', function () {
    $customerId = CustomersSeed::customer('Jane');
    $deliveryId = logCommunicationDelivery($customerId);

    $refused = CustomersRefusals::expect(
        CustomersRefusal::DeliveryRequiresOutbound,
        fn () => logCustomerCommunication(logCommunicationInput(['customer_id' => $customerId, 'channel' => 'email', 'direction' => 'in', 'delivery_id' => $deliveryId])),
    );

    expect($refused->getMessage())->toContain('delivery_id')
        ->and(CustomersSeed::connection()->table('customer_communications')->count())->toBe(0);
});

it('B9: a string, a float, a boolean, zero, a negative and a list are refused by customers\' own validation, naming the field', function (mixed $value) {
    $customerId = CustomersSeed::customer('Jane');

    $refused = CustomersRefusals::expect(
        CustomersRefusal::Validation,
        fn () => logCustomerCommunication(logCommunicationInput(['customer_id' => $customerId, 'channel' => 'email', 'delivery_id' => $value])),
    );

    expect($refused->getMessage())->toContain('delivery_id')
        ->and(CustomersSeed::connection()->table('customer_communications')->count())->toBe(0);
})->with([
    'numeric string' => ['5'],
    'float' => [5.5],
    'boolean' => [true],
    'zero' => [0],
    'negative' => [-3],
    'list' => [[1]],
]);

it('B9: the customer and the employee are checked before the link, so an unknown one is not_found, not a link refusal', function () {
    $customerId = CustomersSeed::customer('Jane');

    CustomersRefusals::expect(CustomersRefusal::NotFound, fn () => logCustomerCommunication(logCommunicationInput([
        'customer_id' => (string) Str::ulid(), 'channel' => 'email', 'delivery_id' => 987654,
    ])));

    CustomersRefusals::expect(CustomersRefusal::NotFound, fn () => logCustomerCommunication(logCommunicationInput([
        'customer_id' => $customerId, 'channel' => 'email', 'delivery_id' => 987654, 'employee_id' => (string) Str::ulid(),
    ])));
});
