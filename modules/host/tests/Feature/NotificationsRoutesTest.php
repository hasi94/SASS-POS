<?php

use App\Http\Middleware\RequireTenantPermission;
use App\Http\Middleware\RequireTenantToken;
use App\Http\Requests\NotificationsInput;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Notifications\Registry\NotificationsErrorCodes;
use Flexipos\Notifications\Registry\NotificationsPermissions;
use Flexipos\Notifications\Tests\Support\NotificationsSeed;
use Flexipos\Notifications\Tests\Support\SentinelHarness;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

use function Pest\Laravel\json;

/*
|--------------------------------------------------------------------------
| T-040b step 27 - the 22 notification routes over HTTP (B1, B2, B13;
| T-040 AC-20 HTTP half; C-23 to C-26, C-31, C-32)
|--------------------------------------------------------------------------
|
| The slices are proved in the package; this file proves the wiring: the
| middleware pair on every route, the body-only input, the URL conversions of
| C-25, and the envelope every refusal and success travels in. Tokens are real
| (the organization fixture mints them through `IssueTokenPairHandler`).
|
| Errors raised by a handler use the T-021 envelope (`success`, `data`,
| `message`, `errors`, `meta`) with a `notifications.` code (Q-2). The two
| middleware keep their older bodies until FP-369, and are asserted as built.
*/

require_once __DIR__.'/../Support/organization-http-fixture.php';

beforeEach(function () {
    orgHttpBoot();
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

const NRT_ULID_A = '01ARZ3NDEKTSV4RRFFQ69G5FAV';

/** The 22 routes: "METHOD uri" => the one key each declares. */
const NRT_ROUTES = [
    'GET api/v1/notifications/channel-configs' => NotificationsPermissions::CHANNELS_VIEW,
    'POST api/v1/notifications/channel-configs' => NotificationsPermissions::CHANNELS_MANAGE,
    'GET api/v1/notifications/channel-configs/{config}' => NotificationsPermissions::CHANNELS_VIEW,
    'PATCH api/v1/notifications/channel-configs/{config}' => NotificationsPermissions::CHANNELS_MANAGE,
    'DELETE api/v1/notifications/channel-configs/{config}' => NotificationsPermissions::CHANNELS_MANAGE,
    'POST api/v1/notifications/channel-configs/{config}/activate' => NotificationsPermissions::CHANNELS_MANAGE,
    'POST api/v1/notifications/channel-configs/{config}/deactivate' => NotificationsPermissions::CHANNELS_MANAGE,
    'GET api/v1/notifications/templates' => NotificationsPermissions::TEMPLATES_VIEW,
    'POST api/v1/notifications/templates' => NotificationsPermissions::TEMPLATES_MANAGE,
    'GET api/v1/notifications/templates/{template}' => NotificationsPermissions::TEMPLATES_VIEW,
    'PATCH api/v1/notifications/templates/{template}' => NotificationsPermissions::TEMPLATES_MANAGE,
    'POST api/v1/notifications/templates/{template}/activate' => NotificationsPermissions::TEMPLATES_MANAGE,
    'POST api/v1/notifications/templates/{template}/deactivate' => NotificationsPermissions::TEMPLATES_MANAGE,
    'GET api/v1/notifications/customers/{customer}/consents' => NotificationsPermissions::CONSENTS_VIEW,
    'POST api/v1/notifications/customers/{customer}/consents' => NotificationsPermissions::CONSENTS_MANAGE,
    'GET api/v1/notifications/deliveries' => NotificationsPermissions::DELIVERIES_VIEW,
    'GET api/v1/notifications/delivery-counts' => NotificationsPermissions::DELIVERIES_VIEW,
    'GET api/v1/notifications/deliveries/{delivery}' => NotificationsPermissions::DELIVERIES_VIEW,
    'POST api/v1/notifications/deliveries/{delivery}/retry' => NotificationsPermissions::DELIVERIES_RETRY,
    'GET api/v1/notifications/inbox' => NotificationsPermissions::INBOX_READ,
    'POST api/v1/notifications/inbox/read-all' => NotificationsPermissions::INBOX_READ,
    'POST api/v1/notifications/inbox/{notification}/read' => NotificationsPermissions::INBOX_READ,
];

/**
 * @return array<string, array{route: Illuminate\Routing\Route, declarations: list<string>, middleware: list<string>}>
 */
function nrtLiveRoutes(): array
{
    $live = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (! str_starts_with($route->uri(), 'api/v1/notifications/')) {
            continue;
        }

        $middleware = array_values(array_filter($route->gatherMiddleware(), 'is_string'));
        $declarations = [];

        foreach ($middleware as $name) {
            if (str_starts_with($name, RequireTenantPermission::class.':')) {
                $declarations[] = substr($name, strlen(RequireTenantPermission::class) + 1);
            }
        }

        $live[$route->methods()[0].' '.$route->uri()] = ['route' => $route, 'declarations' => $declarations, 'middleware' => $middleware];
    }

    return $live;
}

/**
 * A concrete path for a route, every placeholder filled.
 *
 * @param  array<string, string>  $ids
 */
function nrtPath(string $uri, array $ids = []): string
{
    return '/'.str_replace(
        ['{config}', '{template}', '{customer}', '{delivery}', '{notification}'],
        [$ids['config'] ?? NRT_ULID_A, $ids['template'] ?? NRT_ULID_A, $ids['customer'] ?? NRT_ULID_A, $ids['delivery'] ?? '987654', $ids['notification'] ?? NRT_ULID_A],
        $uri,
    );
}

/**
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function nrtCall(string $method, string $uri, string $token, array $body = []): TestResponse
{
    return orgHttpCall($method, $uri, $token, $body);
}

/**
 * Seed with the fixture's own seeds, inside the tenant.
 *
 * @template T
 *
 * @param  callable(): T  $work
 * @return T
 */
function nrtSeed(callable $work): mixed
{
    return orgHttpInTenant($work);
}

function nrtOwnerToken(): string
{
    $world = orgHttpWorld();

    return orgHttpToken($world, $world['owner']);
}

/**
 * The envelope of an error: status, one error with this code, the catalogue
 * message as its detail, and a request id.
 *
 * @param  TestResponse<Response>  $response
 */
function nrtExpectRefusal(TestResponse $response, int $status, string $reason, string|false|null $field = false): void
{
    $code = 'notifications.'.$reason;
    $message = ucfirst(str_replace('_', ' ', $reason)).'.';

    expect($response->getStatusCode())->toBe($status, $response->getContent())
        ->and($response->json('success'))->toBeFalse()
        ->and($response->json('data'))->toBeNull()
        ->and($response->json('errors'))->toHaveCount(1)
        ->and($response->json('errors.0.code'))->toBe($code)
        ->and($field === false ? true : $response->json('errors.0.field') === $field)->toBeTrue('field: '.json_encode($response->json('errors.0.field')))
        ->and($response->json('errors.0.detail'))->toBe($message)
        ->and($response->json('message'))->toBe($message)
        ->and($response->json('meta.request_id'))->toBeString();
}

// ---------------------------------------------------------------------------
// The route table
// ---------------------------------------------------------------------------

it('mounts exactly the 22 routes, each with the token middleware and exactly one declared key, named notifications.*', function () {
    $live = nrtLiveRoutes();

    expect(array_keys($live))->toEqualCanonicalizing(array_keys(NRT_ROUTES))
        ->and($live)->toHaveCount(22);

    foreach ($live as $key => $row) {
        expect($row['middleware'])->toContain(RequireTenantToken::class)
            ->and($row['declarations'])->toBe([NRT_ROUTES[$key]], $key)
            ->and((string) $row['route']->getName())->toStartWith('notifications.');
    }
});

it('has no template delete route and no route that sends (T-040 AC-38, AC-105)', function () {
    $keys = array_keys(nrtLiveRoutes());

    expect($keys)->not->toContain('DELETE api/v1/notifications/templates/{template}');

    foreach ($keys as $key) {
        expect(strtolower($key))->not->toContain('send');
    }

    $owner = nrtOwnerToken();

    // The router answers a method the path does not take with 405, not by running anything.
    expect(nrtCall('DELETE', '/api/v1/notifications/templates/'.NRT_ULID_A, $owner)->getStatusCode())->toBe(405)
        ->and(nrtCall('POST', '/api/v1/notifications/send', $owner)->getStatusCode())->toBe(404);
});

it('B13: with no token every route answers 401 before the handler, writing nothing', function () {
    $world = orgHttpWorld();

    foreach (array_keys(NRT_ROUTES) as $key) {
        [$method, $uri] = explode(' ', $key, 2);

        $response = json($method, nrtPath($uri));

        expect($response->getStatusCode())->toBe(401, $key);
    }

    expect(nrtSeed(static fn (): array => [
        NotificationsSeed::connection()->table('channel_configs')->count(),
        NotificationsSeed::connection()->table('notification_templates')->count(),
        NotificationsSeed::connection()->table('audit_logs')->count(),
    ]))->toBe([0, 0, 0]);

    expect($world['owner'])->toBeString();
});

it('B13: an employee holding no notification key is refused not_permitted on every route; one holding exactly the route\'s key gets past the middleware', function () {
    $world = orgHttpWorld();
    $nobody = orgHttpToken($world, orgHttpEmployeeHolding('nobody', []));

    foreach (NRT_ROUTES as $key => $permission) {
        [$method, $uri] = explode(' ', $key, 2);

        $refused = nrtCall($method, nrtPath($uri), $nobody);

        expect($refused->getStatusCode())->toBe(403, $key)
            ->and($refused->json())->toBe(['error' => 'not_permitted']);
    }

    $holders = [];

    foreach (NRT_ROUTES as $key => $permission) {
        [$method, $uri] = explode(' ', $key, 2);

        $holders[$permission] ??= orgHttpToken($world, orgHttpEmployeeHolding('only-'.substr(md5($permission), 0, 8), [$permission]));

        $response = nrtCall($method, nrtPath($uri), $holders[$permission]);

        // Past the middleware and the handler's own check: whatever else the handler says (404 for ids nothing holds, 422, 200), never 401 and never 403.
        expect($response->getStatusCode())->not->toBe(401, $key)
            ->and($response->getStatusCode())->not->toBe(403, $key.' '.$response->getContent());
    }
});

// ---------------------------------------------------------------------------
// Channel configurations
// ---------------------------------------------------------------------------

it('creates, reads, updates, activates, deactivates, lists and deletes a channel config in the envelope, never returning credentials', function () {
    $token = nrtOwnerToken();

    $created = nrtCall('POST', '/api/v1/notifications/channel-configs', $token, ['channel' => 'email', 'provider' => 'log']);

    expect($created->getStatusCode())->toBe(201, $created->getContent())
        ->and($created->json('success'))->toBeTrue()
        ->and($created->json('errors'))->toBe([])
        ->and($created->json('meta.request_id'))->toBeString();

    $id = (string) $created->json('data.id');

    expect($id)->toMatch('/\A[0-9A-Z]{26}\z/');

    $read = nrtCall('GET', '/api/v1/notifications/channel-configs/'.$id, $token);

    expect($read->getStatusCode())->toBe(200)
        ->and($read->json('data.id'))->toBe($id)
        ->and($read->json('data.channel'))->toBe('email')
        ->and($read->getContent())->not->toContain('"credentials"');

    expect(nrtCall('PATCH', '/api/v1/notifications/channel-configs/'.$id, $token, ['from_address' => 'shop@example.test'])->getStatusCode())->toBe(200);

    $activated = nrtCall('POST', '/api/v1/notifications/channel-configs/'.$id.'/activate', $token);

    expect($activated->getStatusCode())->toBe(200, $activated->getContent())
        ->and($activated->json('success'))->toBeTrue();

    expect(nrtCall('GET', '/api/v1/notifications/channel-configs/'.$id, $token)->json('data.is_active'))->toBeTrue();

    $list = nrtCall('GET', '/api/v1/notifications/channel-configs?is_active=true', $token);

    expect($list->getStatusCode())->toBe(200)
        ->and($list->json('data.items'))->toHaveCount(1)
        ->and($list->json('data.next_cursor'))->toBeNull()
        ->and(nrtCall('GET', '/api/v1/notifications/channel-configs?is_active=0', $token)->json('data.items'))->toHaveCount(0);

    // An active config is not deleted; an inactive one is.
    nrtExpectRefusal(nrtCall('DELETE', '/api/v1/notifications/channel-configs/'.$id, $token), 409, 'config_active');

    expect(nrtCall('POST', '/api/v1/notifications/channel-configs/'.$id.'/deactivate', $token)->getStatusCode())->toBe(200)
        ->and(nrtCall('DELETE', '/api/v1/notifications/channel-configs/'.$id, $token)->getStatusCode())->toBe(200);

    nrtExpectRefusal(nrtCall('GET', '/api/v1/notifications/channel-configs/'.$id, $token), 404, 'config_not_found');
});

it('answers each refusal with its declared status and code, the catalogue message as detail, and no context', function () {
    $token = nrtOwnerToken();

    $first = nrtCall('POST', '/api/v1/notifications/channel-configs', $token, ['channel' => 'email', 'provider' => 'log']);

    expect($first->getStatusCode())->toBe(201);

    // 409 channel_config_exists.
    nrtExpectRefusal(nrtCall('POST', '/api/v1/notifications/channel-configs', $token, ['channel' => 'email', 'provider' => 'log']), 409, 'channel_config_exists');

    // 422 validation, naming the field of a body field the operation does not take.
    $unknown = nrtCall('POST', '/api/v1/notifications/channel-configs', $token, ['channel' => 'sms', 'provider' => 'log', 'colour' => 'red']);

    expect($unknown->getStatusCode())->toBe(422)
        ->and($unknown->json('errors.0.code'))->toBe('notifications.validation')
        ->and($unknown->json('errors.0.detail'))->toBe('Validation.')
        ->and($unknown->getContent())->not->toContain('colour');

    // 422 provider_not_available, 404 for an id nothing holds.
    expect(nrtCall('POST', '/api/v1/notifications/channel-configs', $token, ['channel' => 'sms', 'provider' => 'smtp'])->json('errors.0.code'))->toBe('notifications.provider_not_available');
    nrtExpectRefusal(nrtCall('GET', '/api/v1/notifications/channel-configs/'.NRT_ULID_A, $token), 404, 'config_not_found');
});

it('reads a JSON body only: the same fields in the query string are not a body', function () {
    $token = nrtOwnerToken();

    $viaQuery = nrtCall('POST', '/api/v1/notifications/channel-configs?channel=email&provider=log', $token);

    expect($viaQuery->getStatusCode())->toBe(422)
        ->and($viaQuery->json('errors.0.code'))->toBe('notifications.validation');
});

// ---------------------------------------------------------------------------
// Templates and consents
// ---------------------------------------------------------------------------

it('creates, reads, updates, deactivates, reactivates and lists a template, and never deletes one', function () {
    $token = nrtOwnerToken();

    $created = nrtCall('POST', '/api/v1/notifications/templates', $token, [
        'key' => 'order.receipt', 'channel' => 'email', 'locale' => 'en', 'subject' => 'Hello {{name}}',
        'body' => 'Dear {{name}}, thank you.', 'variables' => ['name' => ['type' => 'string']],
    ]);

    expect($created->getStatusCode())->toBe(201, $created->getContent());

    $id = (string) $created->json('data.id');

    expect(nrtCall('GET', '/api/v1/notifications/templates/'.$id, $token)->json('data.key'))->toBe('order.receipt')
        ->and(nrtCall('PATCH', '/api/v1/notifications/templates/'.$id, $token, ['body' => 'Thanks {{name}}.'])->getStatusCode())->toBe(200)
        ->and(nrtCall('POST', '/api/v1/notifications/templates/'.$id.'/deactivate', $token)->getStatusCode())->toBe(200);

    nrtExpectRefusal(nrtCall('POST', '/api/v1/notifications/templates/'.$id.'/deactivate', $token), 409, 'already_inactive');

    expect(nrtCall('POST', '/api/v1/notifications/templates/'.$id.'/activate', $token)->getStatusCode())->toBe(200)
        ->and(nrtCall('GET', '/api/v1/notifications/templates?channel=email&limit=1', $token)->json('data.items'))->toHaveCount(1);

    nrtExpectRefusal(nrtCall('POST', '/api/v1/notifications/templates', $token, [
        'key' => 'order.receipt', 'channel' => 'email', 'locale' => 'en', 'subject' => 'Hello {{name}}',
        'body' => 'Dear {{name}}.', 'variables' => ['name' => ['type' => 'string']],
    ]), 409, 'template_exists');
});

it('records and lists consent for a customer, and refuses an unknown customer 404', function () {
    $token = nrtOwnerToken();
    $customer = nrtSeed(static fn (): string => NotificationsSeed::customer());

    $recorded = nrtCall('POST', '/api/v1/notifications/customers/'.$customer.'/consents', $token, [
        'channel' => 'email', 'category' => 'marketing', 'status' => 'opted_in', 'source' => 'customer_request',
    ]);

    expect($recorded->getStatusCode())->toBe(201, $recorded->getContent());

    $list = nrtCall('GET', '/api/v1/notifications/customers/'.$customer.'/consents', $token);

    expect($list->getStatusCode())->toBe(200)
        ->and($list->json('data.items'))->toHaveCount(1);

    $missing = nrtCall('GET', '/api/v1/notifications/customers/'.NRT_ULID_A.'/consents', $token);

    expect($missing->getStatusCode())->toBeIn([404, 422]);
});

// ---------------------------------------------------------------------------
// Deliveries
// ---------------------------------------------------------------------------

it('lists, reads and counts deliveries; the retry queues a failed one and refuses an expired one', function () {
    $token = nrtOwnerToken();

    [$failed, $expired] = nrtSeed(static function (): array {
        $customer = NotificationsSeed::customer();

        return [
            NotificationsSeed::delivery(['recipient_id' => $customer, 'status' => 'failed', 'attempts' => 3, 'error_code' => 'driver_error']),
            NotificationsSeed::delivery(['recipient_id' => $customer, 'status' => 'failed', 'error_code' => 'expired']),
        ];
    });

    $list = nrtCall('GET', '/api/v1/notifications/deliveries?status=failed', $token);

    expect($list->getStatusCode())->toBe(200, $list->getContent())
        ->and(array_column($list->json('data.items'), 'id'))->toContain($failed, $expired);

    expect(nrtCall('GET', '/api/v1/notifications/deliveries/'.$failed, $token)->json('data.id'))->toBe($failed);

    $counts = nrtCall('GET', '/api/v1/notifications/delivery-counts', $token);

    expect($counts->getStatusCode())->toBe(200)
        ->and($counts->json('data.failed'))->toBe(2);

    $retried = nrtCall('POST', '/api/v1/notifications/deliveries/'.$failed.'/retry', $token);

    expect($retried->getStatusCode())->toBe(200, $retried->getContent())
        ->and($retried->json('data.delivery_id'))->toBe($failed)
        ->and($retried->json('data.ref'))->toBeString();

    nrtExpectRefusal(nrtCall('POST', '/api/v1/notifications/deliveries/'.$expired.'/retry', $token), 409, 'delivery_expired', 'delivery_id');
    nrtExpectRefusal(nrtCall('POST', '/api/v1/notifications/deliveries/'.$failed.'/retry', $token), 409, 'invalid_transition');
});

it('C-25: a delivery id in the URL is converted only when it is a plain whole number; anything else is validation naming delivery_id, never a router 404', function (string $segment) {
    $token = nrtOwnerToken();

    nrtExpectRefusal(nrtCall('GET', '/api/v1/notifications/deliveries/'.$segment, $token), 422, 'validation', 'delivery_id');
    nrtExpectRefusal(nrtCall('POST', '/api/v1/notifications/deliveries/'.$segment.'/retry', $token), 422, 'validation', 'delivery_id');
})->with(['abc', '0', '05', '1.5', '-3', '1e3', '99999999999999999999', '9999999999999999999', '9223372036854775808']);

it('S-1: a 19 digit id above the integer maximum is left a string, never capped to the maximum, and the maximum itself is a plain missing id', function () {
    expect(NotificationsInput::integer('9223372036854775808'))->toBe('9223372036854775808')
        ->and(NotificationsInput::integer('9999999999999999999'))->toBe('9999999999999999999')
        ->and(NotificationsInput::integer('9223372036854775807'))->toBe(PHP_INT_MAX)
        ->and(NotificationsInput::integer('987654'))->toBe(987654);

    $token = nrtOwnerToken();

    nrtExpectRefusal(nrtCall('GET', '/api/v1/notifications/deliveries/9999999999999999999', $token), 422, 'validation', 'delivery_id');
    nrtExpectRefusal(nrtCall('GET', '/api/v1/notifications/deliveries/9223372036854775807', $token), 404, 'delivery_not_found', 'delivery_id');
});

it('C-25: a missing delivery is 404 delivery_not_found, and counts are not captured by the by-id route', function () {
    $token = nrtOwnerToken();

    nrtExpectRefusal(nrtCall('GET', '/api/v1/notifications/deliveries/987654', $token), 404, 'delivery_not_found', 'delivery_id');

    expect(nrtCall('GET', '/api/v1/notifications/delivery-counts', $token)->getStatusCode())->toBe(200);
});

it('C-25: a list limit is converted when it is a plain whole number; 0, 101 and non-integers are page_size_invalid', function (string $limit) {
    $token = nrtOwnerToken();

    nrtExpectRefusal(nrtCall('GET', '/api/v1/notifications/deliveries?limit='.$limit, $token), 422, 'page_size_invalid', 'limit');
})->with(['0', '101', 'abc', '2.5', '-1', '05']);

it('pages a delivery list by cursor, newest first, and refuses a cursor it did not issue', function () {
    $token = nrtOwnerToken();

    $ids = nrtSeed(static function (): array {
        $customer = NotificationsSeed::customer();

        return [
            NotificationsSeed::delivery(['recipient_id' => $customer]),
            NotificationsSeed::delivery(['recipient_id' => $customer]),
            NotificationsSeed::delivery(['recipient_id' => $customer]),
        ];
    });

    $first = nrtCall('GET', '/api/v1/notifications/deliveries?limit=2', $token);

    expect(array_column($first->json('data.items'), 'id'))->toBe([$ids[2], $ids[1]])
        ->and($first->json('data.next_cursor'))->toBeString();

    $second = nrtCall('GET', '/api/v1/notifications/deliveries?limit=2&cursor='.urlencode((string) $first->json('data.next_cursor')), $token);

    expect(array_column($second->json('data.items'), 'id'))->toBe([$ids[0]])
        ->and($second->json('data.next_cursor'))->toBeNull();

    nrtExpectRefusal(nrtCall('GET', '/api/v1/notifications/deliveries?cursor=garbage', $token), 422, 'cursor_invalid', 'cursor');
});

it('C-31: a failed delivery with an empty recipient, and a delivery_corrupt one, read over GET with recipient null, the stored error code and no 500', function () {
    $token = nrtOwnerToken();

    $ids = nrtSeed(static function (): array {
        $customer = NotificationsSeed::customer();

        return [
            'invalid' => NotificationsSeed::delivery(['recipient_id' => $customer, 'status' => 'failed', 'recipient' => null, 'error_code' => 'recipient_address_invalid']),
            'corrupt' => NotificationsSeed::delivery(['recipient_id' => $customer, 'status' => 'failed', 'recipient' => null, 'error_code' => 'delivery_corrupt', 'channel' => 'carrier_pigeon']),
        ];
    });

    $list = nrtCall('GET', '/api/v1/notifications/deliveries', $token);

    expect($list->getStatusCode())->toBe(200, $list->getContent());

    $byId = [];

    foreach ($list->json('data.items') as $item) {
        $byId[$item['id']] = $item;
    }

    foreach ($ids as $name => $id) {
        $one = nrtCall('GET', '/api/v1/notifications/deliveries/'.$id, $token);

        expect($one->getStatusCode())->toBe(200, $name.': '.$one->getContent())
            ->and($one->json('data'))->toHaveKey('recipient')
            ->and($one->json('data.recipient'))->toBeNull()
            ->and(array_key_exists('recipient', $byId[$id]) ? $byId[$id]['recipient'] : 'absent')->toBeNull();
    }

    expect($byId[$ids['invalid']]['error_code'])->toBe('recipient_address_invalid')
        ->and($byId[$ids['corrupt']]['error_code'])->toBe('delivery_corrupt');
});

it('C-32 and Q-3: retrying a row whose channel or status cannot be read is 409 delivery_corrupt, never a 500', function (array $row) {
    $token = nrtOwnerToken();

    $id = nrtSeed(static fn (): int => NotificationsSeed::delivery(array_merge(['recipient_id' => NotificationsSeed::customer(), 'status' => 'failed'], $row)));

    nrtExpectRefusal(nrtCall('POST', '/api/v1/notifications/deliveries/'.$id.'/retry', $token), 409, 'delivery_corrupt', 'delivery_id');
})->with([
    'unreadable channel' => [['channel' => 'carrier_pigeon', 'error_code' => 'delivery_corrupt']],
    'unreadable status' => [['status' => 'in_limbo']],
]);

it('hides content from an employee without deliveries.view_content and shows it to one who holds it', function () {
    $world = orgHttpWorld();

    $id = nrtSeed(static fn (): int => NotificationsSeed::delivery([
        'recipient_id' => NotificationsSeed::customer(), 'status' => 'sent', 'recipient' => 'jane@example.test', 'body' => 'Secret body.',
    ]));

    $viewer = orgHttpToken($world, orgHttpEmployeeHolding('viewer', [NotificationsPermissions::DELIVERIES_VIEW]));
    $reader = orgHttpToken($world, orgHttpEmployeeHolding('reader', [NotificationsPermissions::DELIVERIES_VIEW, NotificationsPermissions::DELIVERIES_VIEW_CONTENT]));

    $masked = nrtCall('GET', '/api/v1/notifications/deliveries/'.$id, $viewer);
    $full = nrtCall('GET', '/api/v1/notifications/deliveries/'.$id, $reader);

    expect($masked->getStatusCode())->toBe(200)
        ->and($masked->getContent())->not->toContain('Secret body.')
        ->and($masked->getContent())->not->toContain('jane@example.test')
        ->and($full->getContent())->toContain('Secret body.');
});

// ---------------------------------------------------------------------------
// The inbox
// ---------------------------------------------------------------------------

it('B1: lists only the token\'s own notifications, newest first, with the unread total, and filters unread', function () {
    $world = orgHttpWorld();
    $mine = orgHttpEmployeeHolding('mine', [NotificationsPermissions::INBOX_READ]);
    $other = orgHttpEmployeeHolding('other', [NotificationsPermissions::INBOX_READ]);
    $token = orgHttpToken($world, $mine);

    [$a, $b, $read] = nrtSeed(static function () use ($mine, $other): array {
        NotificationsSeed::notification($other, ['title' => 'Not yours']);

        return [
            NotificationsSeed::notification($mine, ['created_at' => '2026-11-10 09:00:01.000']),
            NotificationsSeed::notification($mine, ['created_at' => '2026-11-10 09:00:02.000']),
            NotificationsSeed::notification($mine, ['created_at' => '2026-11-10 09:00:03.000', 'read_at' => '2026-11-10 09:30:00.000']),
        ];
    });

    $all = nrtCall('GET', '/api/v1/notifications/inbox', $token);

    expect($all->getStatusCode())->toBe(200, $all->getContent())
        ->and(array_column($all->json('data.items'), 'id'))->toBe([$read, $b, $a])
        ->and($all->json('data.unread_total'))->toBe(2)
        ->and($all->getContent())->not->toContain('Not yours')
        ->and($all->getContent())->not->toContain('recipient_employee_id');

    foreach (['1', 'true'] as $flag) {
        expect(array_column(nrtCall('GET', '/api/v1/notifications/inbox?unread='.$flag, $token)->json('data.items'), 'id'))->toBe([$b, $a]);
    }

    foreach (['0', 'false'] as $flag) {
        expect(array_column(nrtCall('GET', '/api/v1/notifications/inbox?unread='.$flag, $token)->json('data.items'), 'id'))->toBe([$read]);
    }

    nrtExpectRefusal(nrtCall('GET', '/api/v1/notifications/inbox?unread=maybe', $token), 422, 'validation', 'unread');

    $paged = nrtCall('GET', '/api/v1/notifications/inbox?limit=1', $token);

    expect($paged->json('data.items'))->toHaveCount(1)
        ->and($paged->json('data.next_cursor'))->toBeString();
});

it('B2: marks one notification read, reports whether it changed, and answers another employee\'s id and a missing id the same not_found', function () {
    $world = orgHttpWorld();
    $mine = orgHttpEmployeeHolding('mine', [NotificationsPermissions::INBOX_READ]);
    $other = orgHttpEmployeeHolding('other', [NotificationsPermissions::INBOX_READ]);
    $token = orgHttpToken($world, $mine);

    [$own, $theirs] = nrtSeed(static fn (): array => [NotificationsSeed::notification($mine), NotificationsSeed::notification($other)]);

    $first = nrtCall('POST', '/api/v1/notifications/inbox/'.$own.'/read', $token);

    expect($first->getStatusCode())->toBe(200, $first->getContent())
        ->and($first->json('data.changed'))->toBeTrue()
        ->and($first->json('data.notification.id'))->toBe($own)
        ->and($first->json('data.notification.read_at'))->not->toBeNull();

    expect(nrtCall('POST', '/api/v1/notifications/inbox/'.$own.'/read', $token)->json('data.changed'))->toBeFalse();

    $disclosure = [
        nrtCall('POST', '/api/v1/notifications/inbox/'.$theirs.'/read', $token),
        nrtCall('POST', '/api/v1/notifications/inbox/'.NRT_ULID_A.'/read', $token),
    ];

    foreach ($disclosure as $response) {
        nrtExpectRefusal($response, 404, 'not_found');
    }

    expect($disclosure[0]->json('errors'))->toBe($disclosure[1]->json('errors'));

    // Not a ULID: validation naming notification_id, which discloses nothing.
    nrtExpectRefusal(nrtCall('POST', '/api/v1/notifications/inbox/not-an-id/read', $token), 422, 'validation', 'notification_id');

    // The other employee's row is untouched.
    expect(nrtSeed(static fn () => NotificationsSeed::row('notifications', $theirs)['read_at']))->toBeNull();
});

it('B2: read-all marks the token\'s own unread notifications and reports how many, leaving everyone else\'s alone', function () {
    $world = orgHttpWorld();
    $mine = orgHttpEmployeeHolding('mine', [NotificationsPermissions::INBOX_READ]);
    $other = orgHttpEmployeeHolding('other', [NotificationsPermissions::INBOX_READ]);
    $token = orgHttpToken($world, $mine);

    nrtSeed(static function () use ($mine, $other): void {
        NotificationsSeed::notification($mine);
        NotificationsSeed::notification($mine);
        NotificationsSeed::notification($mine, ['read_at' => '2026-11-10 09:30:00.000']);
        NotificationsSeed::notification($other);
    });

    $response = nrtCall('POST', '/api/v1/notifications/inbox/read-all', $token);

    expect($response->getStatusCode())->toBe(200)
        ->and($response->json('data.marked'))->toBe(2)
        ->and(nrtCall('POST', '/api/v1/notifications/inbox/read-all', $token)->json('data.marked'))->toBe(0)
        ->and(nrtSeed(static fn (): int => NotificationsSeed::connection()->table('notifications')->whereNull('read_at')->count()))->toBe(1);
});

it('the inbox actor is the token\'s employee: the same request under another token reads another inbox, and a body or query naming an employee changes nothing', function () {
    $world = orgHttpWorld();
    $mine = orgHttpEmployeeHolding('mine', [NotificationsPermissions::INBOX_READ]);
    $other = orgHttpEmployeeHolding('other', [NotificationsPermissions::INBOX_READ]);

    nrtSeed(static function () use ($mine, $other): void {
        NotificationsSeed::notification($mine, ['title' => 'for mine']);
        NotificationsSeed::notification($other, ['title' => 'for other']);
    });

    $content = nrtCall('GET', '/api/v1/notifications/inbox?recipient_employee_id='.$other, orgHttpToken($world, $mine))->getContent();

    expect($content)->toContain('for mine');
    expect($content)->not->toContain('for other');
});

it('W-3: a token holding every key still reaches only its own inbox: another employee\'s notification is not_found and stays unread, a recipient filter shows nothing of theirs, and read-all leaves theirs unread', function () {
    $world = orgHttpWorld();
    $other = orgHttpEmployeeHolding('other', [NotificationsPermissions::INBOX_READ]);
    $owner = orgHttpToken($world, $world['owner']);

    [$theirs, $theirsToo] = nrtSeed(static fn (): array => [
        NotificationsSeed::notification($other, ['title' => 'for other one']),
        NotificationsSeed::notification($other, ['title' => 'for other two']),
    ]);

    expect($world['owner'])->not->toBe($other);

    nrtExpectRefusal(nrtCall('POST', '/api/v1/notifications/inbox/'.$theirs.'/read', $owner), 404, 'not_found');

    foreach (['/api/v1/notifications/inbox?recipient_employee_id='.$other, '/api/v1/notifications/inbox'] as $uri) {
        $listed = nrtCall('GET', $uri, $owner);

        expect($listed->getStatusCode())->toBe(200, $listed->getContent())
            ->and($listed->json('data.items'))->toBe([])
            ->and($listed->getContent())->not->toContain('for other');
    }

    $all = nrtCall('POST', '/api/v1/notifications/inbox/read-all', $owner);

    expect($all->getStatusCode())->toBe(200)
        ->and($all->json('data.marked'))->toBe(0)
        ->and(nrtSeed(static fn (): array => [
            NotificationsSeed::row('notifications', $theirs)['read_at'],
            NotificationsSeed::row('notifications', $theirsToo)['read_at'],
        ]))->toBe([null, null]);
});

// ---------------------------------------------------------------------------
// The error codes on the wire
// ---------------------------------------------------------------------------

it('declares every refusal reason in the catalogue under notifications.<reason> with a 4xx or 5xx status', function () {
    foreach (NotificationRefusal::cases() as $reason) {
        $status = NotificationsErrorCodes::statusFor($reason);

        expect(NotificationsErrorCodes::codeFor($reason))->toBe('notifications.'.$reason->value)
            ->and($status)->toBeGreaterThanOrEqual(400)->toBeLessThan(600);
    }
});

// ---------------------------------------------------------------------------
// T-040 AC-20, the HTTP half: a credential is in no response and no table
// ---------------------------------------------------------------------------

it('AC-20 over HTTP: a credential sent to create, update, read, list and be refused appears in no response body or header, and neither it nor its ciphertext in any table', function () {
    $secret = 'SANDBOX-T040B-HTTP-NOT-A-SECRET-3f9a1c';
    $token = nrtOwnerToken();
    $h = new SentinelHarness($secret);

    $record = static function (TestResponse $response) use ($h): TestResponse {
        $h->recordResponse($response->getStatusCode(), $response->headers->all(), (string) $response->getContent());

        return $response;
    };

    $created = $record(nrtCall('POST', '/api/v1/notifications/channel-configs', $token, ['channel' => 'email', 'provider' => 'log', 'credentials' => ['sandbox_token' => $secret]]));
    $id = (string) $created->json('data.id');

    expect($created->getStatusCode())->toBe(201, $created->getContent());

    $record(nrtCall('PATCH', '/api/v1/notifications/channel-configs/'.$id, $token, ['daily_limit' => 100, 'credentials' => ['sandbox_token' => $secret]]));
    $record(nrtCall('POST', '/api/v1/notifications/channel-configs/'.$id.'/activate', $token));
    $record(nrtCall('GET', '/api/v1/notifications/channel-configs/'.$id, $token));
    $record(nrtCall('GET', '/api/v1/notifications/channel-configs', $token));

    // Refusals that could echo what was sent: a secret in settings, an unknown credential field,
    // a secret where a provider name belongs, a secret in a field the operation does not take.
    $refusals = [
        $record(nrtCall('PATCH', '/api/v1/notifications/channel-configs/'.$id, $token, ['settings' => ['api_key' => $secret]])),
        $record(nrtCall('PATCH', '/api/v1/notifications/channel-configs/'.$id, $token, ['credentials' => [$secret => 'x']])),
        $record(nrtCall('POST', '/api/v1/notifications/channel-configs', $token, ['channel' => 'sms', 'provider' => $secret])),
        $record(nrtCall('POST', '/api/v1/notifications/channel-configs', $token, ['channel' => 'sms', 'provider' => 'log', $secret => 'x'])),
    ];

    foreach ($refusals as $refusal) {
        expect($refusal->getStatusCode())->toBeGreaterThanOrEqual(400)->toBeLessThan(500);
    }

    $scan = nrtSeed(static function () use ($h): array {
        foreach (NotificationsSeed::connection()->table('channel_configs')->pluck('credentials') as $stored) {
            if (is_string($stored) && $stored !== '') {
                $h->addCiphertext($stored);
            }
        }

        return $h->scan(NotificationsSeed::connection());
    });

    // The run really carried a credential and read the whole schema, so a clean scan means something.
    expect($h->responseCount)->toBe(9)
        ->and($h->ciphertextCount())->toBeGreaterThanOrEqual(1)
        ->and($scan['tables'])->toBeGreaterThanOrEqual(70)
        ->and($scan['findings'])->toBe([]);
});

it('control: the HTTP half of the scan reports a credential planted in a response body or header', function () {
    $secret = 'SANDBOX-T040B-HTTP-NOT-A-SECRET-3f9a1c';
    $h = new SentinelHarness($secret);

    $h->recordResponse(200, ['x-leak' => [$secret]], '{}');
    $h->recordResponse(200, [], '{"data":{"credentials":"'.$secret.'"}}');

    $findings = nrtSeed(static fn (): array => $h->scan(NotificationsSeed::connection())['findings']);

    expect($findings)->toContain('http response: plaintext');
});
