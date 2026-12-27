<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Features\RequestNotification;

use ArrayObject;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Notifications\DeliveryReceipt;
use Flexipos\Contracts\Notifications\DeliveryStatus;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Contracts\Notifications\NotificationRequest;
use Flexipos\Contracts\Notifications\NotificationSender;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Deliveries\DeliveryRows;
use Flexipos\Notifications\Pipeline\DatabaseNotificationSender;
use Flexipos\Notifications\Support\TenantConnection;
use Flexipos\Notifications\Tests\Support\NotificationsRefusals;
use Flexipos\Notifications\Tests\Support\NotificationsSeed;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use PDOException;
use ReflectionClass;
use Tests\TestCase;
use TypeError;

/*
|--------------------------------------------------------------------------
| T-040 plan step 14 - requesting a send (AC-24, AC-47, AC-49 to AC-57,
| AC-62 to AC-68, AC-81, AC-84, AC-85, AC-114, AC-119)
|--------------------------------------------------------------------------
|
| Every refusal writes nothing, and the receipts that are not "queued" (a
| consent refusal, a missing address) write one row and no outbox row. The
| default scenario is an e-mail to a customer on the transactional category
| through an active `log` config, so a test changes one thing at a time.
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/notifications-fixture.php';

const REQUEST_NOW = '2026-11-10 10:00:00.000';

beforeEach(function () {
    AccessTenantFixture::boot();
    notificationsEnterTenant();

    app()->instance(RunnerClock::class, RunnerClock::fixedAt(REQUEST_NOW));
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * The default scenario: a customer with an e-mail address, an active e-mail
 * config, an active e-mail template and a recorder for consents.
 *
 * @param  array<string, mixed>  $customer
 * @return array{customer: string, recorder: string, config: string, template: string}
 */
function requestWorld(array $customer = ['email' => 'jane@example.test', 'phone' => '+15550100'], bool $config = true): array
{
    return [
        'customer' => NotificationsSeed::customer('Jane Doe', $customer),
        'recorder' => NotificationsSeed::employee('recorder'),
        'config' => $config ? NotificationsSeed::config('email', 'log', ['is_active' => true]) : '',
        'template' => NotificationsSeed::template('order.receipt', 'email', 'en'),
    ];
}

/**
 * @param  array<string, mixed>  $overrides  named arguments of NotificationRequest
 */
function requestFor(string $customer, array $overrides = []): NotificationRequest
{
    return new NotificationRequest(...array_merge([
        'templateKey' => 'order.receipt',
        'channel' => 'email',
        'locale' => null,
        'recipientType' => 'customer',
        'recipientId' => $customer,
        'category' => 'transactional',
        'variables' => ['name' => 'Jane'],
        'idempotencyKey' => 'key-1',
        'sourceEventId' => null,
        'priority' => null,
        'data' => null,
        'actionUrl' => null,
    ], $overrides));
}

function requestSend(NotificationRequest $request): DeliveryReceipt
{
    /** @var NotificationSender $sender */
    $sender = app(NotificationSender::class);

    return $sender->request($request);
}

/**
 * @return array{0: int, 1: int} the delivery count and the outbox count
 */
function requestCounts(): array
{
    return [
        NotificationsSeed::connection()->table('deliveries')->count(),
        NotificationsSeed::connection()->table('outbox_events')->count(),
    ];
}

/**
 * Run a request that must be refused and prove nothing was written.
 */
function requestRefused(NotificationRefusal $reason, NotificationRequest $request, ?string $field = null): NotificationRefused
{
    $before = requestCounts();

    $refused = NotificationsRefusals::expect($reason, fn () => requestSend($request));

    expect(requestCounts())->toBe($before);

    if ($field !== null) {
        expect($refused->field)->toBe($field);
    }

    return $refused;
}

// -- AC-49, AC-50: the contract ------------------------------------------

it('resolves the published contract to the database sender (AC-49)', function () {
    expect(app(NotificationSender::class))->toBeInstanceOf(DatabaseNotificationSender::class);
});

it('takes one channel as a string: a list is not a channel (AC-50)', function () {
    // The contract is typed, so a list cannot even be constructed ...
    $arguments = ['order.receipt', ['email', 'sms'], null, 'customer', NotificationsSeed::ulid(), 'transactional', [], 'key-1', null, null, null, null];

    expect(fn () => (new ReflectionClass(NotificationRequest::class))->newInstanceArgs($arguments))
        ->toThrow(TypeError::class);

    // ... and the text a list would arrive as is refused, naming the field.
    $world = requestWorld();

    requestRefused(NotificationRefusal::Validation, requestFor($world['customer'], ['channel' => 'email,sms']), 'channel');
    requestRefused(NotificationRefusal::Validation, requestFor($world['customer'], ['channel' => '["email"]']), 'channel');
});

// -- AC-54, AC-55: one delivery and one event ----------------------------

it('writes one queued delivery and one outbox row, compared whole (AC-54)', function () {
    $world = requestWorld();

    $receipt = requestSend(requestFor($world['customer']));

    expect($receipt->status)->toBe(DeliveryStatus::Queued)
        ->and($receipt->errorCode)->toBeNull()
        ->and($receipt->replayed)->toBeFalse()
        ->and($receipt->deliveryId)->toBeGreaterThan(0);

    $row = (array) NotificationsSeed::connection()->table('deliveries')->where('id', $receipt->deliveryId)->first();

    expect($row['ref'])->toMatch('/\A[0-9A-Z]{26}\z/')
        ->and($row['payload_hash'])->toMatch('/\A[0-9a-f]{64}\z/');

    expect(array_diff_key($row, ['ref' => 1, 'payload_hash' => 1]))->toBe([
        'id' => $receipt->deliveryId,
        'channel' => 'email',
        'template_key' => 'order.receipt',
        'locale' => 'en',
        'category' => 'transactional',
        'recipient_type' => 'customer',
        'recipient_id' => $world['customer'],
        'recipient' => 'jane@example.test',
        'subject' => 'Hello Jane',
        'body' => 'Dear Jane, thank you.',
        'in_app' => null,
        'provider' => null,
        'status' => 'queued',
        'provider_ref' => null,
        'error_code' => null,
        'error' => null,
        'attempts' => 0,
        'idempotency_key' => 'key-1',
        'idempotency_key_hash' => hash('sha256', 'key-1'),
        'source_event_id' => null,
        'next_attempt_at' => REQUEST_NOW,
        'last_attempt_at' => null,
        'dispatched_at' => REQUEST_NOW,
        'sent_at' => null,
        'delivered_at' => null,
        'created_at' => REQUEST_NOW,
        'updated_at' => REQUEST_NOW,
    ]);

    $outbox = NotificationsSeed::outbox();

    expect($outbox)->toHaveCount(1)
        ->and($outbox[0]['type'])->toBe('notification.delivery_requested')
        ->and($outbox[0]['version'])->toBe(1)
        ->and($outbox[0]['aggregate_type'])->toBe('delivery')
        ->and($outbox[0]['aggregate_id'])->toBe($row['ref'])
        ->and($outbox[0]['payload'])->toBe(['delivery_id' => $receipt->deliveryId])
        ->and(json_decode((string) $outbox[0]['actor'], true))->toBe(['type' => 'system', 'id' => null, 'name' => null]);
});

it('leaves neither a delivery nor an outbox row when the caller rolls its transaction back (AC-54)', function () {
    $world = requestWorld();
    $connection = NotificationsSeed::connection();

    $connection->beginTransaction();
    $receipt = requestSend(requestFor($world['customer']));

    expect($receipt->deliveryId)->toBeGreaterThan(0)
        ->and(requestCounts())->toBe([1, 1]);

    $connection->rollBack();

    expect(requestCounts())->toBe([0, 0]);
});

it('keeps the outbox row free of every address, subject, body and variable value (AC-55)', function () {
    $world = requestWorld(['email' => 'sentinel-address@example.test', 'phone' => null]);
    NotificationsSeed::connection()->table('notification_templates')->where('id', $world['template'])->update([
        'subject' => 'Subject {{name}} SENTINEL-SUBJECT',
        'body' => 'Body {{name}} SENTINEL-BODY',
    ]);

    requestSend(requestFor($world['customer'], ['variables' => ['name' => 'SENTINEL-VARIABLE']]));

    $dump = json_encode(NotificationsSeed::connection()->table('outbox_events')->get()->all(), JSON_THROW_ON_ERROR);

    foreach (['sentinel-address', 'SENTINEL-SUBJECT', 'SENTINEL-BODY', 'SENTINEL-VARIABLE', 'example.test'] as $needle) {
        expect($dump)->not->toContain($needle);
    }

    expect(NotificationsSeed::outbox()[0]['payload'])->toHaveCount(1)->toHaveKey('delivery_id');
});

// -- AC-56, AC-57: idempotency -------------------------------------------

it('answers a replay with the same delivery and writes nothing more (AC-56)', function () {
    $world = requestWorld();

    $first = requestSend(requestFor($world['customer']));
    $again = requestSend(requestFor($world['customer']));

    expect($again->deliveryId)->toBe($first->deliveryId)
        ->and($again->status)->toBe(DeliveryStatus::Queued)
        ->and($again->replayed)->toBeTrue()
        ->and($first->replayed)->toBeFalse()
        ->and(requestCounts())->toBe([1, 1]);
});

it('refuses idempotency_key_conflict when the same key carries different inputs (AC-56)', function (array $changed) {
    $world = requestWorld();
    NotificationsSeed::template('alert.note', 'in_app', 'en');
    $employee = NotificationsSeed::employee('rcpt');

    $base = ['templateKey' => 'alert.note', 'channel' => 'in_app', 'recipientType' => 'employee', 'recipientId' => $employee, 'category' => 'system', 'variables' => ['name' => 'Ann'], 'priority' => 'low', 'data' => ['a' => 1], 'actionUrl' => '/x'];

    $first = requestSend(requestFor($world['customer'], $base));

    $refused = requestRefused(NotificationRefusal::IdempotencyKeyConflict, requestFor($world['customer'], array_merge($base, $changed)));

    expect($refused->context)->toBe(['delivery_id' => $first->deliveryId]);
})->with([
    'variables' => [['variables' => ['name' => 'Bob']]],
    'priority' => [['priority' => 'high']],
    'data' => [['data' => ['a' => 2]]],
    'action url' => [['actionUrl' => '/y']],
    'locale' => [['locale' => 'fr']],
]);

it('treats a changed source_event_id, and an omitted locale against en, as the same request (AC-56)', function () {
    $world = requestWorld();

    $first = requestSend(requestFor($world['customer'], ['sourceEventId' => NotificationsSeed::ulid()]));
    $second = requestSend(requestFor($world['customer'], ['sourceEventId' => NotificationsSeed::ulid(), 'locale' => 'en']));

    expect($second->replayed)->toBeTrue()
        ->and($second->deliveryId)->toBe($first->deliveryId)
        ->and(requestCounts())->toBe([1, 1]);
});

it('keeps keys that differ only in case apart (AC-56)', function () {
    $world = requestWorld();

    $lower = requestSend(requestFor($world['customer'], ['idempotencyKey' => 'abc']));
    $upper = requestSend(requestFor($world['customer'], ['idempotencyKey' => 'ABC']));

    expect($upper->deliveryId)->not->toBe($lower->deliveryId)
        ->and($upper->replayed)->toBeFalse()
        ->and(requestCounts())->toBe([2, 2]);
});

it('refuses an empty, over-long, control or non-ASCII idempotency key (AC-56)', function (string $key) {
    $world = requestWorld();

    requestRefused(NotificationRefusal::IdempotencyKeyRequired, requestFor($world['customer'], ['idempotencyKey' => $key]), 'idempotency_key');
})->with([
    'empty' => [''],
    'a hundred and one characters' => [str_repeat('k', 101)],
    'a newline' => ["a\nb"],
    'a NUL' => ["a\0b"],
    'non-ASCII' => ['clé'],
]);

it('accepts a key of exactly 100 printable characters (AC-56)', function () {
    $world = requestWorld();

    $receipt = requestSend(requestFor($world['customer'], ['idempotencyKey' => str_repeat('k', 100)]));

    expect($receipt->status)->toBe(DeliveryStatus::Queued);
});

it('answers a replay even after the config was deactivated (AC-56, AC-114)', function () {
    $world = requestWorld();

    $first = requestSend(requestFor($world['customer']));

    NotificationsSeed::connection()->table('channel_configs')->where('id', $world['config'])->update(['is_active' => false]);

    $again = requestSend(requestFor($world['customer']));

    expect($again->deliveryId)->toBe($first->deliveryId)
        ->and($again->replayed)->toBeTrue();
});

it('returns the holder when a racing request slips past the pre-check and hits the unique index (AC-57, stand-in half)', function () {
    $world = requestWorld();

    $first = requestSend(requestFor($world['customer']));

    // The pre-check is blinded, as a second connection that had not seen the
    // winner's commit would be; only the unique index on the key digest is left.
    app()->instance(DeliveryRows::class, new class(app(TenantConnection::class)) extends DeliveryRows
    {
        public function byKeyHashUnlocked(string $hash): ?object
        {
            return null;
        }
    });

    $again = requestSend(requestFor($world['customer']));

    expect($again->deliveryId)->toBe($first->deliveryId)
        ->and($again->replayed)->toBeTrue()
        ->and(requestCounts())->toBe([1, 1]);

    // A racer with different inputs is a conflict, not a second delivery.
    requestRefused(NotificationRefusal::IdempotencyKeyConflict, requestFor($world['customer'], ['variables' => ['name' => 'Bob']]));
});

// -- Shape (AC-13 style, AC-49, AC-53, AC-84, AC-85) ---------------------

it('refuses a request field of the wrong shape, naming it, and writes nothing', function (array $override, NotificationRefusal $reason, string $field) {
    $world = requestWorld();

    requestRefused($reason, requestFor($world['customer'], $override), $field);
})->with([
    'template key upper case' => [['templateKey' => 'Order.Receipt'], NotificationRefusal::Validation, 'template_key'],
    'template key empty' => [['templateKey' => ''], NotificationRefusal::Validation, 'template_key'],
    'channel cased' => [['channel' => 'Email'], NotificationRefusal::Validation, 'channel'],
    'channel unknown' => [['channel' => 'carrier_pigeon'], NotificationRefusal::Validation, 'channel'],
    'channel webhook' => [['channel' => 'webhook'], NotificationRefusal::ChannelNotSupported, 'channel'],
    'locale cased' => [['locale' => 'EN'], NotificationRefusal::Validation, 'locale'],
    'locale long' => [['locale' => 'english'], NotificationRefusal::Validation, 'locale'],
    'category cased' => [['category' => 'Marketing'], NotificationRefusal::Validation, 'category'],
    'category unknown' => [['category' => 'urgent'], NotificationRefusal::Validation, 'category'],
    'recipient id not a ulid' => [['recipientId' => 'jane@example.test'], NotificationRefusal::Validation, 'recipient_id'],
    'source event not a ulid' => [['sourceEventId' => 'event-1'], NotificationRefusal::Validation, 'source_event_id'],
    'variables not encodable' => [['variables' => ['name' => "bad \xB1 bytes"]], NotificationRefusal::Validation, 'variables'],
]);

it('refuses a recipient type that is not employee or customer, a raw address included (AC-51)', function (string $type) {
    $world = requestWorld();

    requestRefused(NotificationRefusal::RecipientTypeUnsupported, requestFor($world['customer'], ['recipientType' => $type]));
})->with(['address', 'email', 'jane@example.test', 'Customer', '']);

it('accepts a lower-case recipient id and stores it upper case', function () {
    $world = requestWorld();

    $receipt = requestSend(requestFor(strtolower($world['customer'])));

    expect(NotificationsSeed::connection()->table('deliveries')->where('id', $receipt->deliveryId)->value('recipient_id'))->toBe($world['customer']);
});

it('refuses priority, data and action_url on a channel other than in_app, naming each together (AC-84)', function () {
    $world = requestWorld();

    $refused = requestRefused(NotificationRefusal::FieldNotSupportedForChannel, requestFor($world['customer'], ['priority' => 'high', 'data' => ['a' => 1], 'actionUrl' => '/x']));

    expect($refused->context)->toBe(['fields' => ['priority', 'data', 'action_url']]);

    $one = requestRefused(NotificationRefusal::FieldNotSupportedForChannel, requestFor($world['customer'], ['actionUrl' => '/x']));

    expect($one->context)->toBe(['fields' => ['action_url']]);
});

/**
 * An in-app request to a live employee, with the in-app fields overridden.
 *
 * @param  array<string, mixed>  $overrides
 * @return array{request: NotificationRequest, employee: string}
 */
function requestInApp(array $overrides = []): array
{
    NotificationsSeed::template('alert.note', 'in_app', 'en');
    $employee = NotificationsSeed::employee('rcpt-'.bin2hex(random_bytes(3)));

    return [
        'employee' => $employee,
        'request' => requestFor($employee, array_merge([
            'templateKey' => 'alert.note',
            'channel' => 'in_app',
            'recipientType' => 'employee',
            'category' => 'system',
            'variables' => ['name' => 'Ann'],
            'idempotencyKey' => 'inapp-1',
        ], $overrides)),
    ];
}

it('queues an in-app delivery with no address, the in-app fields stored on the row (AC-81, AC-83, AC-84)', function () {
    ['request' => $request, 'employee' => $employee] = requestInApp(['priority' => 'high', 'data' => ['sku' => 'A1', 'qty' => 3, 'ok' => true, 'gone' => null], 'actionUrl' => '/stock/A1']);

    $receipt = requestSend($request);

    $row = (array) NotificationsSeed::connection()->table('deliveries')->where('id', $receipt->deliveryId)->first();

    expect($row['recipient'])->toBeNull()
        ->and($row['recipient_type'])->toBe('employee')
        ->and($row['recipient_id'])->toBe($employee)
        ->and($row['channel'])->toBe('in_app')
        ->and($row['status'])->toBe('queued')
        ->and(json_decode((string) $row['in_app'], true))->toBe(['priority' => 'high', 'data' => ['sku' => 'A1', 'qty' => 3, 'ok' => true, 'gone' => null], 'action_url' => '/stock/A1'])
        ->and(requestCounts())->toBe([1, 1]);
});

it('stores the default priority normal and null data and url for an in-app request that names none (AC-83)', function () {
    ['request' => $request] = requestInApp();

    $receipt = requestSend($request);

    expect(json_decode((string) NotificationsSeed::connection()->table('deliveries')->where('id', $receipt->deliveryId)->value('in_app'), true))
        ->toBe(['priority' => 'normal', 'data' => null, 'action_url' => null]);
});

it('refuses an in-app priority outside low, normal and high (AC-84)', function (mixed $priority) {
    ['request' => $request] = requestInApp(['priority' => $priority]);

    requestRefused(NotificationRefusal::Validation, $request, 'priority');
})->with(['urgent', 'High', '', '1']);

it('refuses in-app data that is not a flat object of at most 20 scalars and 4,000 characters (AC-84)', function (array $data) {
    ['request' => $request] = requestInApp(['data' => $data]);

    requestRefused(NotificationRefusal::Validation, $request, 'data');
})->with([
    'a list' => [[1, 2, 3]],
    'a nested array' => [['a' => ['b' => 1]]],
    'twenty-one entries' => [array_combine(array_map(static fn (int $i): string => 'k'.$i, range(1, 21)), range(1, 21))],
    'over 4000 characters' => [['a' => str_repeat('x', 4000)]],
    'a non-finite number' => [['a' => INF]],
    'an empty key' => [['' => 1]],
]);

it('accepts in-app data of exactly 20 entries and an empty object (AC-84)', function (array $data) {
    ['request' => $request] = requestInApp(['data' => $data]);

    expect(requestSend($request)->status)->toBe(DeliveryStatus::Queued);
})->with([
    'twenty entries' => [array_combine(array_map(static fn (int $i): string => 'k'.$i, range(1, 20)), range(1, 20))],
    'empty' => [[]],
]);

it('accepts a path or an https URL as the action url and refuses everything else (AC-85)', function (string $url, bool $valid) {
    ['request' => $request] = requestInApp(['actionUrl' => $url]);

    if ($valid) {
        expect(requestSend($request)->status)->toBe(DeliveryStatus::Queued);

        return;
    }

    requestRefused(NotificationRefusal::ActionUrlInvalid, $request, 'action_url');
})->with([
    'a path' => ['/orders/12?tab=lines', true],
    'the root' => ['/', true],
    'an https url' => ['https://example.test/orders/12', true],
    'protocol-relative' => ['//evil.test/x', false],
    'a backslash' => ['/\\evil.test', false],
    'a backslash later' => ['/a\\b', false],
    'http' => ['http://example.test/x', false],
    'javascript' => ['javascript:alert(1)', false],
    'data' => ['data:text/html,x', false],
    'empty' => ['', false],
    'a relative path' => ['orders/12', false],
    'a control character' => ["/a\tb", false],
    'a newline' => ["/a\nb", false],
    'userinfo' => ['https://user@example.test/x', false],
    'a space' => ['https://example.test/a b', false],
    'too long' => ['/'.str_repeat('a', 500), false],
    'long enough' => ['/'.str_repeat('a', 499), true],
]);

// -- AC-51, AC-52, AC-53: recipients, templates --------------------------

it('refuses an employee on any channel but in_app and a customer on in_app (AC-52)', function () {
    $world = requestWorld();
    $employee = NotificationsSeed::employee('rcpt');

    requestRefused(NotificationRefusal::ChannelNotSupportedForRecipient, requestFor($employee, ['recipientType' => 'employee', 'category' => 'system']), null);

    NotificationsSeed::template('alert.note', 'in_app', 'en');

    requestRefused(NotificationRefusal::ChannelNotSupportedForRecipient, requestFor($world['customer'], ['templateKey' => 'alert.note', 'channel' => 'in_app']));
});

it('refuses a category the recipient type may not have (AC-53)', function () {
    $world = requestWorld();
    NotificationsSeed::template('alert.note', 'in_app', 'en');
    $employee = NotificationsSeed::employee('rcpt');

    requestRefused(NotificationRefusal::CategoryNotAllowedForRecipient, requestFor($world['customer'], ['category' => 'system']));
    requestRefused(NotificationRefusal::CategoryNotAllowedForRecipient, requestFor($employee, ['templateKey' => 'alert.note', 'channel' => 'in_app', 'recipientType' => 'employee', 'category' => 'transactional']));
    requestRefused(NotificationRefusal::CategoryNotAllowedForRecipient, requestFor($employee, ['templateKey' => 'alert.note', 'channel' => 'in_app', 'recipientType' => 'employee', 'category' => 'marketing']));
});

it('gives an employee who is live and acting an in-app delivery, and refuses the rest by status (AC-51)', function (string $status, ?NotificationRefusal $refusal) {
    NotificationsSeed::template('alert.note', 'in_app', 'en');
    $employee = NotificationsSeed::employee('rcpt', $status);
    $request = requestFor($employee, ['templateKey' => 'alert.note', 'channel' => 'in_app', 'recipientType' => 'employee', 'category' => 'system']);

    if ($refusal === null) {
        expect(requestSend($request)->status)->toBe(DeliveryStatus::Queued);

        return;
    }

    requestRefused($refusal, $request, 'recipient_id');
})->with([
    'active' => ['active', null],
    'probation (a moved value: acting, not active)' => ['probation', null],
    'on leave' => ['on_leave', NotificationRefusal::RecipientInactive],
    'suspended' => ['suspended', NotificationRefusal::RecipientInactive],
    'resigned' => ['resigned', NotificationRefusal::RecipientInactive],
    'terminated' => ['terminated', NotificationRefusal::RecipientInactive],
]);

it('refuses an employee who is deleted or unknown as recipient_not_found (AC-51)', function () {
    NotificationsSeed::template('alert.note', 'in_app', 'en');
    $gone = NotificationsSeed::employee('gone');
    NotificationsSeed::connection()->table('employees')->where('id', $gone)->update(['deleted_at' => NotificationsSeed::NOW]);

    foreach ([$gone, NotificationsSeed::ulid()] as $id) {
        requestRefused(NotificationRefusal::RecipientNotFound, requestFor($id, ['templateKey' => 'alert.note', 'channel' => 'in_app', 'recipientType' => 'employee', 'category' => 'system']));
    }
});

it('refuses a customer who is unknown or deleted, and one merged away (AC-51)', function () {
    $world = requestWorld();
    $target = NotificationsSeed::customer('Target');
    $deleted = NotificationsSeed::customer('Deleted', ['deleted_at' => NotificationsSeed::NOW]);
    $merged = NotificationsSeed::customer('Merged', ['deleted_at' => NotificationsSeed::NOW, 'merged_into_id' => $target]);

    requestRefused(NotificationRefusal::RecipientNotFound, requestFor(NotificationsSeed::ulid()));
    requestRefused(NotificationRefusal::RecipientNotFound, requestFor($deleted));
    requestRefused(NotificationRefusal::RecipientMerged, requestFor($merged));

    expect($world['customer'])->not->toBe($target);
});

it('takes the exact-locale template, else the en template, else refuses (AC-52)', function () {
    $world = requestWorld();
    NotificationsSeed::template('order.receipt', 'email', 'fr', ['subject' => 'Bonjour {{name}}', 'body' => 'Merci {{name}}.']);

    $french = requestSend(requestFor($world['customer'], ['locale' => 'fr', 'idempotencyKey' => 'fr-1']));
    $german = requestSend(requestFor($world['customer'], ['locale' => 'de', 'idempotencyKey' => 'de-1']));

    $rows = NotificationsSeed::connection()->table('deliveries')->orderBy('id')->get()->keyBy('id');

    expect($rows[$french->deliveryId]->body)->toBe('Merci Jane.')
        ->and($rows[$french->deliveryId]->locale)->toBe('fr')
        ->and($rows[$german->deliveryId]->body)->toBe('Dear Jane, thank you.')
        ->and($rows[$german->deliveryId]->locale)->toBe('en');

    requestRefused(NotificationRefusal::TemplateNotFound, requestFor($world['customer'], ['templateKey' => 'no.such', 'idempotencyKey' => 'x-1']));
});

it('does not fall back to en when the exact locale exists but is inactive (AC-52)', function () {
    $world = requestWorld();
    NotificationsSeed::template('order.receipt', 'email', 'fr', ['is_active' => false]);

    requestRefused(NotificationRefusal::TemplateInactive, requestFor($world['customer'], ['locale' => 'fr']));
});

it('refuses an inactive template, and a missing en template gets no fallback (AC-52)', function () {
    $world = requestWorld();
    NotificationsSeed::connection()->table('notification_templates')->where('id', $world['template'])->update(['is_active' => false]);

    requestRefused(NotificationRefusal::TemplateInactive, requestFor($world['customer']));

    NotificationsSeed::connection()->table('notification_templates')->where('id', $world['template'])->delete();

    requestRefused(NotificationRefusal::TemplateNotFound, requestFor($world['customer']));
});

it('stores the rendered snapshot, so editing the template afterwards changes nothing (AC-47)', function () {
    $world = requestWorld();

    $receipt = requestSend(requestFor($world['customer']));

    NotificationsSeed::connection()->table('notification_templates')->where('id', $world['template'])->update([
        'subject' => 'Changed {{name}}',
        'body' => 'Changed body {{name}}',
    ]);

    $row = NotificationsSeed::connection()->table('deliveries')->where('id', $receipt->deliveryId)->first();

    expect($row?->subject)->toBe('Hello Jane')
        ->and($row?->body)->toBe('Dear Jane, thank you.');
});

it('escapes an e-mail body value once and strips a subject value (AC-41, AC-42)', function () {
    $world = requestWorld();

    $receipt = requestSend(requestFor($world['customer'], ['variables' => ['name' => "<b>Jane</b> & \"co\"\r\n"]]));
    $row = NotificationsSeed::connection()->table('deliveries')->where('id', $receipt->deliveryId)->first();

    expect($row?->body)->toBe('Dear &lt;b&gt;Jane&lt;/b&gt; &amp; &quot;co&quot;'."\r\n".', thank you.')
        ->and($row?->subject)->toBe('Hello <b>Jane</b> & "co"');
});

it('refuses missing, unknown and invalid variables, naming every failing name, and an over-long render (AC-39, AC-48)', function () {
    $world = requestWorld();

    $missing = requestRefused(NotificationRefusal::MissingVariable, requestFor($world['customer'], ['variables' => []]));
    $unknown = requestRefused(NotificationRefusal::UnknownVariable, requestFor($world['customer'], ['variables' => ['name' => 'Jane', 'extra' => 'x', 'more' => 'y']]));
    $invalid = requestRefused(NotificationRefusal::InvalidVariable, requestFor($world['customer'], ['variables' => ['name' => ['nested']]]));

    expect($missing->context['missing'])->toBe(['name'])
        ->and($unknown->context['unknown'])->toBe(['extra', 'more'])
        ->and($invalid->context['invalid'])->toBe(['name']);

    NotificationsSeed::connection()->table('notification_templates')->where('id', $world['template'])->update([
        'variables' => json_encode(['name' => ['type' => 'string', 'required' => true, 'max_length' => 1000]]),
    ]);

    requestRefused(NotificationRefusal::RenderedTooLong, requestFor($world['customer'], ['variables' => ['name' => str_repeat('n', 300)]]));
});

// -- AC-24: configuration ------------------------------------------------

it('refuses channel_not_configured when no config is active, and writes nothing (AC-24)', function () {
    $world = requestWorld(config: false);

    requestRefused(NotificationRefusal::ChannelNotConfigured, requestFor($world['customer']));

    NotificationsSeed::config('email', 'log', ['is_active' => false]);

    requestRefused(NotificationRefusal::ChannelNotConfigured, requestFor($world['customer']));
});

it('needs no config for an in-app delivery (AC-83)', function () {
    ['request' => $request] = requestInApp();

    expect(NotificationsSeed::connection()->table('channel_configs')->count())->toBe(0)
        ->and(requestSend($request)->status)->toBe(DeliveryStatus::Queued);
});

// -- AC-62 to AC-68: consent, address, eligibility -----------------------

it('records a marketing request with no consent as suppressed, with no outbox row (AC-62, AC-66)', function () {
    $world = requestWorld();

    $receipt = requestSend(requestFor($world['customer'], ['category' => 'marketing']));

    $row = (array) NotificationsSeed::connection()->table('deliveries')->where('id', $receipt->deliveryId)->first();

    expect($receipt->status)->toBe(DeliveryStatus::Suppressed)
        ->and($receipt->errorCode)->toBe('consent_missing')
        ->and($receipt->replayed)->toBeFalse()
        ->and($row['status'])->toBe('suppressed')
        ->and($row['error_code'])->toBe('consent_missing')
        ->and($row['attempts'])->toBe(0)
        ->and($row['next_attempt_at'])->toBeNull()
        ->and($row['dispatched_at'])->toBeNull()
        ->and($row['body'])->toBe('Dear Jane, thank you.')
        ->and(requestCounts())->toBe([1, 0]);
});

it('records transactional mail to an opted-out customer as suppressed consent_opted_out (AC-63, AC-66)', function () {
    $world = requestWorld();
    NotificationsSeed::consent($world['customer'], 'email', 'transactional', 'opted_out', $world['recorder']);

    $receipt = requestSend(requestFor($world['customer']));

    expect($receipt->status)->toBe(DeliveryStatus::Suppressed)
        ->and($receipt->errorCode)->toBe('consent_opted_out')
        ->and(requestCounts())->toBe([1, 0]);
});

it('allows transactional mail with no consent row, and marketing only with an opt-in on that channel (AC-62, AC-63)', function () {
    $world = requestWorld();

    expect(requestSend(requestFor($world['customer']))->status)->toBe(DeliveryStatus::Queued);

    // An opt-in on another channel or category does not help.
    NotificationsSeed::consent($world['customer'], 'sms', 'marketing', 'opted_in', $world['recorder']);
    NotificationsSeed::consent($world['customer'], 'email', 'transactional', 'opted_in', $world['recorder']);

    expect(requestSend(requestFor($world['customer'], ['category' => 'marketing', 'idempotencyKey' => 'm-1']))->errorCode)->toBe('consent_missing');

    NotificationsSeed::consent($world['customer'], 'email', 'marketing', 'opted_in', $world['recorder']);

    expect(requestSend(requestFor($world['customer'], ['category' => 'marketing', 'idempotencyKey' => 'm-2']))->status)->toBe(DeliveryStatus::Queued);
});

it('records a missing address as failed recipient_address_missing, with no recipient and no outbox row (AC-67)', function (?string $email) {
    $world = requestWorld(['email' => $email, 'phone' => null]);

    $receipt = requestSend(requestFor($world['customer']));

    $row = (array) NotificationsSeed::connection()->table('deliveries')->where('id', $receipt->deliveryId)->first();

    expect($receipt->status)->toBe(DeliveryStatus::Failed)
        ->and($receipt->errorCode)->toBe('recipient_address_missing')
        ->and($row['recipient'])->toBeNull()
        ->and($row['attempts'])->toBe(0)
        ->and($row['next_attempt_at'])->toBeNull()
        ->and(requestCounts())->toBe([1, 0]);
})->with([
    'null' => [null],
    'empty' => [''],
    'blank' => ['   '],
]);

it('reads the phone for sms, whatsapp and push, and the address for the e-mail channel, AC-67', function (string $channel) {
    $world = requestWorld(['email' => null, 'phone' => '+15550100']);
    NotificationsSeed::config($channel, 'log', ['is_active' => true]);
    NotificationsSeed::template('order.receipt', $channel, 'en');

    $receipt = requestSend(requestFor($world['customer'], ['channel' => $channel]));

    expect($receipt->status)->toBe(DeliveryStatus::Queued)
        ->and(NotificationsSeed::connection()->table('deliveries')->where('id', $receipt->deliveryId)->value('recipient'))->toBe('+15550100');
})->with(['sms', 'whatsapp', 'push']);

it('refuses marketing to a blocked or inactive customer and sends transactional to the same one (AC-68)', function (string $status) {
    $world = requestWorld(['email' => 'jane@example.test', 'phone' => null, 'status' => $status]);

    requestRefused(NotificationRefusal::RecipientNotEligible, requestFor($world['customer'], ['category' => 'marketing']));

    expect(requestSend(requestFor($world['customer']))->status)->toBe(DeliveryStatus::Queued);
})->with(['blocked', 'inactive']);

it('refuses a merged-away source even with an opted-in marketing consent, and holds the target to its own consents (AC-119)', function () {
    $world = requestWorld();
    $source = NotificationsSeed::customer('Source', ['email' => 'source@example.test', 'deleted_at' => NotificationsSeed::NOW, 'merged_into_id' => $world['customer']]);
    NotificationsSeed::consent($source, 'email', 'marketing', 'opted_in', $world['recorder']);

    requestRefused(NotificationRefusal::RecipientMerged, requestFor($source, ['category' => 'marketing']));

    $receipt = requestSend(requestFor($world['customer'], ['category' => 'marketing']));

    expect($receipt->status)->toBe(DeliveryStatus::Suppressed)
        ->and($receipt->errorCode)->toBe('consent_missing')
        ->and(NotificationsSeed::connection()->table('notification_consents')->count())->toBe(1);
});

it('replays a suppressed and a failed receipt too, with their error code (AC-56, AC-66)', function () {
    $world = requestWorld();

    $first = requestSend(requestFor($world['customer'], ['category' => 'marketing']));
    $again = requestSend(requestFor($world['customer'], ['category' => 'marketing']));

    expect($again->deliveryId)->toBe($first->deliveryId)
        ->and($again->status)->toBe(DeliveryStatus::Suppressed)
        ->and($again->errorCode)->toBe('consent_missing')
        ->and($again->replayed)->toBeTrue()
        ->and(requestCounts())->toBe([1, 0]);
});

// -- AC-114: the fixed order ---------------------------------------------

/**
 * Each case fails two adjacent steps at once, and the earlier decides.
 *
 * @return array<string, array{0: callable(): NotificationRequest, 1: string, 2: string}> request builder, kind, reason or status
 */
function requestOrderCases(): array
{
    return [
        '1 shape beats 2 replay' => [function (): NotificationRequest {
            $w = requestWorld();
            requestSend(requestFor($w['customer']));

            // The key is already held by another payload, and the category is malformed.
            return requestFor($w['customer'], ['category' => 'bogus', 'variables' => ['name' => 'Other']]);
        }, 'exception', 'validation'],

        '2 replay beats 3 compatibility' => [function (): NotificationRequest {
            $w = requestWorld();
            requestSend(requestFor($w['customer']));

            // Same key, other inputs, and an employee on e-mail.
            return requestFor(NotificationsSeed::employee('rcpt'), ['recipientType' => 'employee', 'category' => 'system']);
        }, 'exception', 'idempotency_key_conflict'],

        '3 compatibility beats 4 existence' => [function (): NotificationRequest {
            requestWorld();

            // An employee that does not exist, on e-mail.
            return requestFor(NotificationsSeed::ulid(), ['recipientType' => 'employee', 'category' => 'system']);
        }, 'exception', 'channel_not_supported_for_recipient'],

        '4 existence beats 5 template' => [function (): NotificationRequest {
            requestWorld();

            return requestFor(NotificationsSeed::ulid(), ['templateKey' => 'no.such']);
        }, 'exception', 'recipient_not_found'],

        '5 template beats 6 variables' => [function (): NotificationRequest {
            $w = requestWorld();

            return requestFor($w['customer'], ['templateKey' => 'no.such', 'variables' => []]);
        }, 'exception', 'template_not_found'],

        '6 variables beat 7 config' => [function (): NotificationRequest {
            $w = requestWorld(config: false);

            return requestFor($w['customer'], ['variables' => []]);
        }, 'exception', 'missing_variable'],

        '7 config beats 8 consent' => [function (): NotificationRequest {
            $w = requestWorld(config: false);

            return requestFor($w['customer'], ['category' => 'marketing']);
        }, 'exception', 'channel_not_configured'],

        '8 consent beats 9 address' => [function (): NotificationRequest {
            $w = requestWorld(['email' => null, 'phone' => null]);

            return requestFor($w['customer'], ['category' => 'marketing']);
        }, 'receipt', 'suppressed'],

        '9 address decides when consent allows' => [function (): NotificationRequest {
            $w = requestWorld(['email' => null, 'phone' => null]);

            return requestFor($w['customer']);
        }, 'receipt', 'failed'],
    ];
}

it('lets the first failing step of the fixed order decide, and fixes the kind of outcome (AC-114)', function (string $name) {
    [$build, $kind, $expected] = requestOrderCases()[$name];

    $request = $build();
    $before = requestCounts();

    if ($kind === 'exception') {
        $refused = NotificationsRefusals::capture(fn () => requestSend($request));

        expect($refused->reason->value)->toBe($expected)
            ->and(requestCounts())->toBe($before);

        return;
    }

    $receipt = requestSend($request);

    expect($receipt->status->value)->toBe($expected)
        ->and(requestCounts()[0])->toBe($before[0] + 1)
        ->and(requestCounts()[1])->toBe($before[1]);
})->with(array_keys(requestOrderCases()));

// -- Review W-3: the deadlock retry belongs to the outermost transaction ----

/**
 * A request whose idempotency pre-check throws a deadlock-class error on its
 * first call, and answers normally afterwards. Returns the call counter.
 *
 * @return ArrayObject<string, int>
 */
function requestDeadlockOnce(): ArrayObject
{
    $counter = new ArrayObject(['calls' => 0]);

    app()->instance(DeliveryRows::class, new class(app(TenantConnection::class), $counter) extends DeliveryRows
    {
        /** @param  ArrayObject<string, int>  $counter */
        public function __construct(TenantConnection $tenant, private readonly ArrayObject $counter)
        {
            parent::__construct($tenant);
        }

        public function byKeyHashUnlocked(string $hash): ?object
        {
            $this->counter['calls']++;

            if ($this->counter['calls'] === 1) {
                throw new QueryException('tenant', 'select 1', [], new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'));
            }

            return parent::byKeyHashUnlocked($hash);
        }
    });

    return $counter;
}

it('retries a deadlock once when the request opens the transaction itself (W-3)', function () {
    $world = requestWorld();
    $counter = requestDeadlockOnce();

    $receipt = requestSend(requestFor($world['customer']));

    expect($receipt->deliveryId)->toBeGreaterThan(0)
        ->and($counter['calls'])->toBe(2)
        ->and(requestCounts())->toBe([1, 1]);
});

it('does not retry a deadlock when the caller already holds a transaction: it propagates (W-3)', function () {
    $world = requestWorld();
    $counter = requestDeadlockOnce();
    $connection = NotificationsSeed::connection();

    $connection->beginTransaction();

    try {
        expect(fn () => requestSend(requestFor($world['customer'])))->toThrow(DeadlockException::class);

        // One attempt only: the retry loop is the outermost transaction's, and that is the caller's.
        expect($counter['calls'])->toBe(1);
    } finally {
        $connection->rollBack();
    }

    expect(requestCounts())->toBe([0, 0]);

    // What this does not prove: SQLite never deadlocks, so nothing here shows
    // that the engine aborts the caller's whole transaction. It pins only that
    // the retry is not attempted, so the exception reaches the caller.
});

// -- Review S-3: an address with a control character is never snapshotted ----

it('records an address holding a control character as failed recipient_address_invalid and stores no address (S-3)', function (string $channel, string $address) {
    $column = $channel === 'email' ? 'email' : 'phone';
    $world = requestWorld([$column => $address]);

    if ($channel !== 'email') {
        NotificationsSeed::template('order.receipt', $channel, 'en');
        NotificationsSeed::config($channel, 'log', ['is_active' => true]);
    }

    $receipt = requestSend(requestFor($world['customer'], ['channel' => $channel]));

    $row = (array) NotificationsSeed::connection()->table('deliveries')->where('id', $receipt->deliveryId)->first();

    expect($receipt->status)->toBe(DeliveryStatus::Failed)
        ->and($receipt->errorCode)->toBe('recipient_address_invalid')
        ->and($row['status'])->toBe('failed')
        ->and($row['error_code'])->toBe('recipient_address_invalid')
        ->and($row['recipient'])->toBeNull()
        ->and($row['attempts'])->toBe(0)
        ->and($row['next_attempt_at'])->toBeNull()
        ->and(requestCounts())->toBe([1, 0])
        ->and(json_encode($row))->not->toContain('Bcc');
})->with([
    'CR LF injected header' => ['email', "x@b.test\r\nBcc: z"],
    'LF only' => ['email', "x@b.test\nBcc: z"],
    'NUL' => ['email', "x@b.test\0"],
    'DEL' => ['email', "x@b.test\x7F"],
    'a C1 control' => ['email', "x@b.test\u{0085}"],
    'a phone with a tab' => ['sms', "+1555\t0100"],
]);

it('still queues an ordinary address next to one that is refused (S-3)', function () {
    $world = requestWorld(['email' => 'jane@example.test']);

    expect(requestSend(requestFor($world['customer']))->status)->toBe(DeliveryStatus::Queued);
});

// -- Review S-5: an unknown stored consent status fails closed ---------------

it('treats a stored consent status this version does not know as an opt-out at the request (S-5)', function () {
    $world = requestWorld();
    NotificationsSeed::consent($world['customer'], 'email', 'transactional', 'paused', $world['recorder']);

    $receipt = requestSend(requestFor($world['customer']));

    expect($receipt->status)->toBe(DeliveryStatus::Suppressed)
        ->and($receipt->errorCode)->toBe('consent_opted_out');
});

// -- Review RULING-1: an omitted in-app priority hashes as the default -------

it('answers an in-app replay that names the default priority with the same delivery (AC-56, RULING-1)', function () {
    ['request' => $omitted] = requestInApp(['idempotencyKey' => 'prio-1']);

    $first = requestSend($omitted);
    $again = requestSend(requestFor($omitted->recipientId, [
        'templateKey' => 'alert.note', 'channel' => 'in_app', 'recipientType' => 'employee', 'category' => 'system',
        'variables' => ['name' => 'Ann'], 'idempotencyKey' => 'prio-1', 'priority' => 'normal',
    ]));

    expect($again->deliveryId)->toBe($first->deliveryId)
        ->and($again->replayed)->toBeTrue()
        ->and(requestCounts())->toBe([1, 1]);
});
