<?php

namespace Flexipos\Notifications\Tests\Contracts;

use Flexipos\Contracts\Customers\CustomerContact;
use Flexipos\Contracts\Notifications\CredentialField;
use Flexipos\Contracts\Notifications\DeliveryReceipt;
use Flexipos\Contracts\Notifications\DeliveryStatus;
use Flexipos\Contracts\Notifications\DriverCredentials;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Contracts\Notifications\NotificationRequest;
use Flexipos\Contracts\Notifications\OutboundMessage;
use Flexipos\Contracts\Notifications\SendOutcome;
use Flexipos\Contracts\Notifications\SendResult;
use InvalidArgumentException;
use LogicException;
use ReflectionClass;

/*
|--------------------------------------------------------------------------
| The published value shapes (T-040 plan step 4, Ruling 2; AC-6, AC-20, AC-115)
|--------------------------------------------------------------------------
|
| Shape only: a malformed id or an empty name is refused by name, and
| nothing is said about whether the values agree with each other. Pure.
*/

const NOTIFICATIONS_SHAPE_ULID = '01jabcdefghjkmnpqrstvwxyz0';
const NOTIFICATIONS_SENTINEL = 'SENTINEL-NOT-A-REAL-SECRET-7f3a';

function notificationsRequest(): NotificationRequest
{
    return new NotificationRequest(
        'order.receipt',
        'email',
        null,
        'customer',
        NOTIFICATIONS_SHAPE_ULID,
        'transactional',
        ['name' => 'Ada'],
        'key-1',
        null,
        null,
        null,
        null,
    );
}

it('carries a request as plain strings and arrays, never coerced', function () {
    $request = notificationsRequest();

    expect($request->templateKey)->toBe('order.receipt')
        ->and($request->channel)->toBe('email')
        ->and($request->locale)->toBeNull()
        ->and($request->recipientType)->toBe('customer')
        ->and($request->recipientId)->toBe(NOTIFICATIONS_SHAPE_ULID)
        ->and($request->category)->toBe('transactional')
        ->and($request->variables)->toBe(['name' => 'Ada'])
        ->and($request->idempotencyKey)->toBe('key-1')
        ->and($request->sourceEventId)->toBeNull()
        ->and($request->priority)->toBeNull()
        ->and($request->data)->toBeNull()
        ->and($request->actionUrl)->toBeNull();
});

it('is readonly, so a caller cannot change a request after building it', function () {
    expect((new ReflectionClass(NotificationRequest::class))->isReadOnly())->toBeTrue()
        ->and((new ReflectionClass(DeliveryReceipt::class))->isReadOnly())->toBeTrue()
        ->and((new ReflectionClass(CustomerContact::class))->isReadOnly())->toBeTrue();
});

it('accepts a receipt and refuses a delivery id below one', function () {
    $receipt = new DeliveryReceipt(7, DeliveryStatus::Queued, null, false);

    expect($receipt->deliveryId)->toBe(7)
        ->and($receipt->status)->toBe(DeliveryStatus::Queued)
        ->and($receipt->errorCode)->toBeNull()
        ->and($receipt->replayed)->toBeFalse()
        ->and(fn () => new DeliveryReceipt(0, DeliveryStatus::Queued, null, false))
        ->toThrow(InvalidArgumentException::class, '[deliveryId]');
});

it('refuses a send result whose outcome and error disagree', function () {
    $accepted = SendResult::accepted('log:7');

    expect($accepted->outcome)->toBe(SendOutcome::Accepted)
        ->and($accepted->providerRef)->toBe('log:7')
        ->and($accepted->errorCode)->toBeNull();

    $transient = SendResult::transient('timeout', 'slow');
    $permanent = SendResult::permanent('rejected', 'no such mailbox');

    expect($transient->outcome)->toBe(SendOutcome::TransientFailure)
        ->and($transient->errorCode)->toBe('timeout')
        ->and($permanent->outcome)->toBe(SendOutcome::PermanentFailure)
        ->and($permanent->errorMessage)->toBe('no such mailbox')
        ->and(fn () => new SendResult(SendOutcome::TransientFailure, null, null, null))
        ->toThrow(InvalidArgumentException::class, '[errorCode]')
        ->and(fn () => new SendResult(SendOutcome::Accepted, null, 'oops', null))
        ->toThrow(InvalidArgumentException::class, '[errorCode]');
});

it('describes an outbound message with the delivery id as the client reference', function () {
    $message = new OutboundMessage('42', 'order.receipt', 'a@example.com', 'Hi', 'Body', 'shop@example.com');

    expect($message->clientReference)->toBe('42')
        ->and($message->templateKey)->toBe('order.receipt')
        ->and($message->recipientAddress)->toBe('a@example.com')
        ->and($message->subject)->toBe('Hi')
        ->and($message->body)->toBe('Body')
        ->and($message->senderAddress)->toBe('shop@example.com');
});

it('accepts a credential field and refuses a malformed name', function (string $name) {
    expect(fn () => new CredentialField($name, true))->toThrow(InvalidArgumentException::class, '[name]');
})->with([
    'empty' => [''],
    'upper case' => ['Token'],
    'leading digit' => ['1token'],
    'a dash' => ['a-b'],
    'trailing newline' => ["token\n"],
]);

it('keeps a well-formed credential field', function () {
    $field = new CredentialField('sandbox_token', false);

    expect($field->name)->toBe('sandbox_token')->and($field->required)->toBeFalse();
});

it('holds exactly the six customer contact fields (AC-115)', function () {
    $contact = new CustomerContact(NOTIFICATIONS_SHAPE_ULID, true, null, 'active', 'a@example.com', null);

    expect($contact->id)->toBe(strtoupper(NOTIFICATIONS_SHAPE_ULID))
        ->and($contact->live)->toBeTrue()
        ->and($contact->mergedIntoId)->toBeNull()
        ->and($contact->status)->toBe('active')
        ->and($contact->email)->toBe('a@example.com')
        ->and($contact->phone)->toBeNull();

    $properties = array_map(
        static fn ($property) => $property->getName(),
        (new ReflectionClass(CustomerContact::class))->getProperties(),
    );

    sort($properties);

    expect($properties)->toBe(['email', 'id', 'live', 'mergedIntoId', 'phone', 'status']);
});

it('refuses a customer contact id or merged-into id that is not a ULID, by name', function () {
    expect(fn () => new CustomerContact('nope', true, null, 'active', null, null))
        ->toThrow(InvalidArgumentException::class, '[id]')
        ->and(fn () => new CustomerContact(NOTIFICATIONS_SHAPE_ULID, false, "01JABCDEFGHJKMNPQRSTVWXYZ0\n", 'active', null, null))
        ->toThrow(InvalidArgumentException::class, '[mergedIntoId]');

    $merged = new CustomerContact(NOTIFICATIONS_SHAPE_ULID, false, NOTIFICATIONS_SHAPE_ULID, 'active', null, null);

    expect($merged->mergedIntoId)->toBe(strtoupper(NOTIFICATIONS_SHAPE_ULID));
});

// ---- the refusal -----------------------------------------------------------

it('builds a refusal only through a named cause', function () {
    $refused = NotificationRefused::because(NotificationRefusal::TemplateNotFound, 'No such template.', 'template_key', ['key' => 'x']);

    expect($refused->reason)->toBe(NotificationRefusal::TemplateNotFound)
        ->and($refused->field)->toBe('template_key')
        ->and($refused->context)->toBe(['key' => 'x'])
        ->and($refused->getMessage())->toBe('No such template.');

    $validation = NotificationRefused::validation('channel', 'The channel is wrong.');

    expect($validation->reason)->toBe(NotificationRefusal::Validation)
        ->and($validation->field)->toBe('channel')
        ->and((new ReflectionClass(NotificationRefused::class))->getConstructor()?->isPrivate())->toBeTrue();
});

// ---- credentials never render ---------------------------------------------

function notificationsCredentials(): DriverCredentials
{
    return new DriverCredentials(['sandbox_token' => NOTIFICATIONS_SENTINEL, 'region' => 'eu']);
}

it('hands a value to the driver that asks for it by name, and null for any other', function () {
    $credentials = notificationsCredentials();

    expect($credentials->get('sandbox_token'))->toBe(NOTIFICATIONS_SENTINEL)
        ->and($credentials->get('region'))->toBe('eu')
        ->and($credentials->get('missing'))->toBeNull()
        ->and($credentials->names())->toBe(['sandbox_token', 'region'])
        ->and($credentials->has('region'))->toBeTrue()
        ->and($credentials->has('missing'))->toBeFalse();
});

it('renders no value through any dump, encoding or cast a log context could use', function () {
    $credentials = notificationsCredentials();

    ob_start();
    var_dump($credentials);
    $varDump = (string) ob_get_clean();

    $renderings = [
        'var_export' => var_export($credentials, true),
        'print_r' => print_r($credentials, true),
        'var_dump' => $varDump,
        'json_encode' => (string) json_encode($credentials),
        'serialize' => serialize($credentials),
        '__debugInfo' => print_r($credentials->__debugInfo(), true),
        '__serialize' => print_r($credentials->__serialize(), true),
        'json of a context' => (string) json_encode(['credentials' => $credentials]),
        'string of the array cast' => print_r((array) $credentials, true),
    ];

    foreach ($renderings as $how => $text) {
        expect(str_contains($text, NOTIFICATIONS_SENTINEL))->toBeFalse("{$how} leaked the sentinel")
            ->and(str_contains($text, '"eu"'))->toBeFalse("{$how} leaked a second value");
    }
});

it('does show the names, so a dump is still useful to a developer', function () {
    $debug = notificationsCredentials()->__debugInfo();

    expect($debug)->toBe(['fields' => ['sandbox_token', 'region']]);
});

it('does not come back from serialisation with values, or at all', function () {
    $serialised = serialize(notificationsCredentials());

    expect(fn () => unserialize($serialised))->toThrow(LogicException::class);
});

it('does not put a value into the trace of an exception thrown with it in scope', function () {
    $trace = (static function (DriverCredentials $credentials): string {
        try {
            throw new \RuntimeException('boom');
        } catch (\RuntimeException $caught) {
            return $caught.$caught->getTraceAsString();
        }
    })(notificationsCredentials());

    expect(str_contains($trace, NOTIFICATIONS_SENTINEL))->toBeFalse();
});

it('refuses credential values that are not strings, by name', function () {
    expect(fn () => new DriverCredentials(['a' => 1]))->toThrow(InvalidArgumentException::class, '[a]')
        ->and(fn () => new DriverCredentials([0 => 'x']))->toThrow(InvalidArgumentException::class, 'names');
});

it('exposes no value property, so a reflection walk finds a closure and no secret', function () {
    $credentials = notificationsCredentials();

    foreach ((new ReflectionClass($credentials))->getProperties() as $property) {
        $value = $property->getValue($credentials);

        expect(is_array($value) && in_array(NOTIFICATIONS_SENTINEL, $value, true))->toBeFalse();
    }
});
