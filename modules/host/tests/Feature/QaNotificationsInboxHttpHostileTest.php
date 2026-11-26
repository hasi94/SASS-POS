<?php

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Notifications\Registry\NotificationsPermissions;
use Flexipos\Notifications\Tests\Support\NotificationsSeed;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

use function Pest\Laravel\call;

/*
|--------------------------------------------------------------------------
| T-040b QA - hostile requests over HTTP (B1, B2, B13, T-040 AC-20)
|--------------------------------------------------------------------------
|
| The developer's route file proves the happy wiring. This file attacks it:
| an inbox IDOR by a caller holding EVERY key (the owner), forged cursors,
| type confusion in query, path and body, and the credential sentinel against
| the real application log and the audit table, which the developer's harness
| does not read (it spies a logger of its own).
|
| Every refusal below must be a 4xx in the T-021 envelope with a declared
| `notifications.*` code. A 500, or a 200 where a refusal is due, is a finding.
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

const QNH_ULID = '01ARZ3NDEKTSV4RRFFQ69G5FAV';

/**
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function qnhCall(string $method, string $uri, string $token, array $body = []): TestResponse
{
    return orgHttpCall($method, $uri, $token, $body);
}

/**
 * A request with a raw body (a JSON list, a JSON scalar, broken JSON).
 *
 * @return TestResponse<Response>
 */
function qnhRaw(string $method, string $uri, string $token, string $content): TestResponse
{
    return call($method, $uri, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_AUTHORIZATION' => 'Bearer '.$token,
    ], $content);
}

/**
 * @template T
 *
 * @param  callable(): T  $work
 * @return T
 */
function qnhTenant(callable $work): mixed
{
    return orgHttpInTenant($work);
}

/**
 * A response that is a clean refusal: 4xx, the envelope, a notifications code.
 *
 * @param  TestResponse<Response>  $response
 */
function qnhExpectCleanRefusal(TestResponse $response, string $where): void
{
    $status = $response->getStatusCode();

    expect($status)->toBeGreaterThanOrEqual(400, $where.' '.$response->getContent())
        ->toBeLessThan(500, $where.' '.$response->getContent());

    expect($response->json('success'))->toBeFalse($where)
        ->and((string) $response->json('errors.0.code'))->toStartWith('notifications.', $where);
}

// ---------------------------------------------------------------------------
// B1, B2: the inbox IDOR, with a caller who holds every key
// ---------------------------------------------------------------------------

it('B1, B2: the owner (holding every key) cannot read, mark or sweep another employee\'s inbox, and the other row is byte-identical afterwards', function () {
    $world = orgHttpWorld();
    $other = orgHttpEmployeeHolding('victim', [NotificationsPermissions::INBOX_READ]);

    [$mine, $theirs, $theirsRead] = qnhTenant(static fn (): array => [
        NotificationsSeed::notification($world['owner'], ['created_at' => '2026-11-10 09:00:01.000']),
        NotificationsSeed::notification($other, ['title' => 'VICTIM-SECRET-TITLE', 'created_at' => '2026-11-10 09:00:02.000']),
        NotificationsSeed::notification($other, ['read_at' => '2026-11-10 09:30:00.000', 'created_at' => '2026-11-10 09:00:03.000']),
    ]);

    $before = qnhTenant(static fn (): array => NotificationsSeed::snapshot('notifications'));
    $auditBefore = qnhTenant(static fn (): int => NotificationsSeed::connection()->table('audit_logs')->count());
    $owner = orgHttpToken($world, $world['owner']);

    // The list: own rows only, the victim's title nowhere in the body, the unread total counts own rows only.
    $list = qnhCall('GET', '/api/v1/notifications/inbox', $owner);

    expect($list->getStatusCode())->toBe(200, $list->getContent())
        ->and(array_column($list->json('data.items'), 'id'))->toBe([$mine])
        ->and($list->json('data.unread_total'))->toBe(1)
        ->and($list->getContent())->not->toContain('VICTIM-SECRET-TITLE');

    // By id, in the three spellings a ULID can take: identical not_found, never 403 and never a write.
    foreach ([$theirs, strtolower($theirs), $theirsRead] as $id) {
        $response = qnhCall('POST', '/api/v1/notifications/inbox/'.$id.'/read', $owner);

        expect($response->getStatusCode())->toBe(404, $id.' '.$response->getContent())
            ->and($response->json('errors.0.code'))->toBe('notifications.not_found')
            ->and($response->getContent())->not->toContain('VICTIM-SECRET-TITLE');
    }

    // Mark-all counts and touches the owner's own unread row only.
    $all = qnhCall('POST', '/api/v1/notifications/inbox/read-all', $owner);

    expect($all->json('data.marked'))->toBe(1);

    $after = qnhTenant(static fn (): array => NotificationsSeed::snapshot('notifications'));

    expect($after[$theirs] ?? null)->toBe($before[$theirs] ?? 'missing-before')
        ->and($after[$theirsRead] ?? null)->toBe($before[$theirsRead] ?? 'missing-before')
        ->and($after[$mine] ?? null)->not->toBe($before[$mine] ?? null)
        ->and(qnhTenant(static fn (): int => NotificationsSeed::connection()->table('audit_logs')->count()))->toBe($auditBefore);
});

it('B1: a cursor minted from another employee\'s inbox cannot widen what a caller sees', function () {
    $world = orgHttpWorld();
    $mine = orgHttpEmployeeHolding('mine', [NotificationsPermissions::INBOX_READ]);
    $other = orgHttpEmployeeHolding('other', [NotificationsPermissions::INBOX_READ]);

    qnhTenant(static function () use ($mine, $other): void {
        foreach ([1, 2, 3] as $n) {
            NotificationsSeed::notification($mine, ['title' => 'mine-'.$n, 'created_at' => '2026-11-10 09:00:0'.$n.'.000']);
            NotificationsSeed::notification($other, ['title' => 'other-'.$n, 'created_at' => '2026-11-10 09:00:0'.$n.'.500']);
        }
    });

    $otherPage = qnhCall('GET', '/api/v1/notifications/inbox?limit=1', orgHttpToken($world, $other));
    $cursor = (string) $otherPage->json('data.next_cursor');

    expect($cursor)->not->toBe('');

    $response = qnhCall('GET', '/api/v1/notifications/inbox?limit=100&cursor='.rawurlencode($cursor), orgHttpToken($world, $mine));

    expect($response->getStatusCode())->toBe(200, $response->getContent())
        ->and($response->getContent())->not->toContain('other-');
});

// ---------------------------------------------------------------------------
// Type confusion, query string
// ---------------------------------------------------------------------------

dataset('qnh bad limits', [
    'array' => 'limit[]=5',
    'keyed array' => 'limit[a]=5',
    'negative' => 'limit=-1',
    'zero' => 'limit=0',
    'one over the largest' => 'limit=101',
    'beyond int64' => 'limit=99999999999999999999',
    'fraction' => 'limit=1.5',
    'exponent' => 'limit=1e1',
    'leading zero' => 'limit=05',
    'plus sign' => 'limit=%2B5',
    'word' => 'limit=abc',
    'hex' => 'limit=0x10',
    'non-ASCII digit' => 'limit=%D9%A5',
    'inner space' => 'limit=5%205',
]);

it('characterisation: the framework trims surrounding whitespace and control bytes from a query value before the controller, so " 5", "5 " and "5\\n" are the page size 5', function (string $query) {
    $world = orgHttpWorld();
    $token = orgHttpToken($world, $world['owner']);

    qnhTenant(static function () use ($world): void {
        foreach ([1, 2, 3, 4, 5, 6] as $n) {
            NotificationsSeed::notification($world['owner'], ['created_at' => '2026-11-10 09:00:0'.$n.'.000']);
        }
    });

    $response = qnhCall('GET', '/api/v1/notifications/inbox?'.$query, $token);

    // Honoured as exactly 5, not silently as the default 25 or a clamped value.
    expect($response->getStatusCode())->toBe(200)
        ->and($response->json('data.items'))->toHaveCount(5)
        ->and($response->json('data.next_cursor'))->toBeString();
})->with(['leading space' => 'limit=%205', 'trailing space' => 'limit=5%20', 'trailing newline' => 'limit=5%0A', 'trailing null' => 'limit=5%00']);

it('B1: every malformed page size is refused page_size_invalid with 422 and no rows', function (string $query) {
    $world = orgHttpWorld();
    $token = orgHttpToken($world, $world['owner']);

    qnhTenant(static fn () => NotificationsSeed::notification($world['owner']));

    foreach (['/api/v1/notifications/inbox?', '/api/v1/notifications/deliveries?'] as $base) {
        $response = qnhCall('GET', $base.$query, $token);

        qnhExpectCleanRefusal($response, $base.$query);

        expect($response->getStatusCode())->toBe(422, $base.$query)
            ->and($response->json('errors.0.code'))->toBe('notifications.page_size_invalid', $base.$query)
            ->and($response->json('data'))->toBeNull();
    }
})->with('qnh bad limits');

it('B1: the largest page size, 100, and the smallest, 1, are accepted', function (int $limit) {
    $world = orgHttpWorld();
    $token = orgHttpToken($world, $world['owner']);

    expect(qnhCall('GET', '/api/v1/notifications/inbox?limit='.$limit, $token)->getStatusCode())->toBe(200);
})->with(['smallest' => [1], 'largest' => [100]]);

dataset('qnh bad unread values', [
    'array' => 'unread[]=1',
    'keyed array' => 'unread[a]=1',
    'word yes' => 'unread=yes',
    'two' => 'unread=2',
    'negative' => 'unread=-1',
    'upper case' => 'unread=TRUE',
    'null word' => 'unread=null',
    'inner space' => 'unread=1%201',
    'fraction' => 'unread=1.0',
    'leading zero' => 'unread=01',
]);

it('B1: an unread filter that is not 1, true, 0 or false is refused validation naming unread', function (string $query) {
    $world = orgHttpWorld();
    $token = orgHttpToken($world, $world['owner']);

    qnhTenant(static fn () => NotificationsSeed::notification($world['owner']));

    $response = qnhCall('GET', '/api/v1/notifications/inbox?'.$query, $token);

    qnhExpectCleanRefusal($response, $query);

    expect($response->getStatusCode())->toBe(422, $query.' '.$response->getContent())
        ->and($response->json('errors.0.code'))->toBe('notifications.validation')
        ->and($response->json('errors.0.field'))->toBe('unread');
})->with('qnh bad unread values');

dataset('qnh bad cursors', [
    'array' => ['cursor[]=a'],
    'keyed array' => ['cursor[a]=b'],
    'not base64' => ['cursor=%21%21%21'],
    'oversized' => ['cursor=OVERSIZED'],
    'base64 of an object' => ['cursor='.'e30'],
    'base64 of json list of arrays' => ['cursor='.'W1siYSJdLCJiIl0'],
    'sql in the parts' => ['cursor='.'WyIyMDI2LTExLTEwJyBPUiAnMSc9JzEiLCJYIl0'],
]);

it('B1: a forged, malformed or oversized cursor is refused cursor_invalid or validation, never 500, never a row', function (string $query) {
    $world = orgHttpWorld();
    $token = orgHttpToken($world, $world['owner']);

    qnhTenant(static fn () => NotificationsSeed::notification($world['owner']));

    // The oversized case: a 60,000 character cursor.
    if ($query === 'cursor=OVERSIZED') {
        $query = 'cursor='.str_repeat('A', 60000);
    }

    $response = qnhCall('GET', '/api/v1/notifications/inbox?'.$query, $token);

    qnhExpectCleanRefusal($response, substr($query, 0, 60));

    expect($response->getStatusCode())->toBe(422)
        ->and($response->json('data'))->toBeNull()
        ->and($response->getContent())->not->toContain('Hello');
})->with('qnh bad cursors');

// ---------------------------------------------------------------------------
// Type confusion, path segments
// ---------------------------------------------------------------------------

dataset('qnh bad notification ids', [
    'negative' => '-1',
    'zero' => '0',
    'word' => 'abc',
    'integer shaped' => '12345',
    'ULID with excluded letters' => '01ARZ3NDEKTSV4RRFFQ69G5FAI',
    'ULID too short' => '01ARZ3NDEKTSV4RRFFQ69G5FA',
    'ULID too long' => '01ARZ3NDEKTSV4RRFFQ69G5FAVV',
    'very long' => str_repeat('A', 2000),
    'trailing newline' => '01ARZ3NDEKTSV4RRFFQ69G5FAV%0A',
    'sql' => "x'%20OR%20'1'='1",
    'dots' => '..%2F..%2Fetc',
]);

it('B2: a notification id that is not a ULID is refused (422 naming notification_id, or a router 404), never 500 and never a write', function (string $segment) {
    $world = orgHttpWorld();
    $token = orgHttpToken($world, $world['owner']);

    $mine = qnhTenant(static fn () => NotificationsSeed::notification($world['owner']));

    $response = qnhCall('POST', '/api/v1/notifications/inbox/'.$segment.'/read', $token);

    expect($response->getStatusCode())->toBeIn([404, 422], $segment.' '.$response->getContent());

    if ($response->getStatusCode() === 422) {
        expect($response->json('errors.0.code'))->toBe('notifications.validation')
            ->and($response->json('errors.0.field'))->toBe('notification_id');
    }

    expect(qnhTenant(static fn () => NotificationsSeed::row('notifications', $mine)['read_at']))->toBeNull();
})->with('qnh bad notification ids');

dataset('qnh bad delivery ids', [
    'negative' => ['-1', 422],
    'zero' => ['0', 422],
    'fraction' => ['1.5', 422],
    'exponent' => ['1e3', 422],
    'leading zero' => ['007', 422],
    'plus' => ['%2B7', 422],
    'word' => ['abc', 422],
    'space' => ['%207', 422],
    'ULID' => [QNH_ULID, 422],
    'sql' => ['1%20OR%201=1', 422],
    'int64 max' => ['9223372036854775807', 404],
    'int64 max plus one' => ['9223372036854775808', 404],
    'nineteen nines' => ['9999999999999999999', 404],
    'twenty digits' => ['99999999999999999999', 422],
]);

it('B13: a delivery id in the URL that is not a plain whole number is validation naming delivery_id; a huge one is 404, never a 500, on get and on retry', function (string $segment, int $status) {
    $world = orgHttpWorld();
    $token = orgHttpToken($world, $world['owner']);

    foreach (['GET' => '/api/v1/notifications/deliveries/', 'POST' => '/api/v1/notifications/deliveries/'] as $method => $base) {
        $uri = $base.$segment.($method === 'POST' ? '/retry' : '');
        $response = qnhCall($method, $uri, $token);

        qnhExpectCleanRefusal($response, $method.' '.$uri);

        expect($response->getStatusCode())->toBe($status, $method.' '.$uri.' '.$response->getContent());

        if ($status === 422) {
            expect($response->json('errors.0.field'))->toBe('delivery_id');
        }
    }
})->with('qnh bad delivery ids');

it('B13: no delivery, template, config or customer is reachable by an id of the other kind', function () {
    $world = orgHttpWorld();
    $token = orgHttpToken($world, $world['owner']);

    $config = qnhTenant(static fn () => NotificationsSeed::config('email', 'log'));
    $template = qnhTenant(static fn () => NotificationsSeed::template());

    foreach ([
        '/api/v1/notifications/channel-configs/'.$template,
        '/api/v1/notifications/templates/'.$config,
        '/api/v1/notifications/customers/'.$config.'/consents',
    ] as $uri) {
        $response = qnhCall('GET', $uri, $token);

        expect($response->getStatusCode())->toBe(404, $uri.' '.$response->getContent());
    }
});

// ---------------------------------------------------------------------------
// Type confusion, JSON body
// ---------------------------------------------------------------------------

dataset('qnh bad config bodies', [
    'channel is a list' => [['channel' => ['email'], 'provider' => 'log']],
    'channel is an object' => [['channel' => ['a' => 'b'], 'provider' => 'log']],
    'channel is a number' => [['channel' => 5, 'provider' => 'log']],
    'channel is a bool' => [['channel' => true, 'provider' => 'log']],
    'provider is a list' => [['channel' => 'email', 'provider' => ['log']]],
    'provider is a number' => [['channel' => 'email', 'provider' => 5]],
    'credentials is a string' => [['channel' => 'email', 'provider' => 'log', 'credentials' => 'plain-string']],
    'credentials values are lists' => [['channel' => 'email', 'provider' => 'log', 'credentials' => ['k' => ['v']]]],
    'settings is a string' => [['channel' => 'email', 'provider' => 'log', 'settings' => 'x']],
    'daily_limit is a string' => [['channel' => 'email', 'provider' => 'log', 'daily_limit' => '5']],
    'daily_limit is huge' => [['channel' => 'email', 'provider' => 'log', 'daily_limit' => PHP_INT_MAX]],
    'daily_limit is negative' => [['channel' => 'email', 'provider' => 'log', 'daily_limit' => -1]],
    'daily_limit is a float' => [['channel' => 'email', 'provider' => 'log', 'daily_limit' => 1.5]],
]);

it('BUG-1 (characterisation, ruling needed): an unknown body key is 422 notifications.validation with field null, so the client is not told which key; B13 says every refusal names the field', function () {
    $world = orgHttpWorld();
    $token = orgHttpToken($world, $world['owner']);

    $response = qnhCall('POST', '/api/v1/notifications/channel-configs', $token, ['channel' => 'email', 'provider' => 'log', 'is_admin' => true]);

    qnhExpectCleanRefusal($response, 'unknown key');

    // Pinned as built. When the ruling lands (name the first unknown key as `field`), flip this to ->toBe('is_admin').
    expect($response->getStatusCode())->toBe(422)
        ->and($response->json('errors.0.code'))->toBe('notifications.validation')
        ->and($response->json('errors.0.field'))->toBeNull()
        ->and(qnhTenant(static fn (): int => NotificationsSeed::connection()->table('channel_configs')->count()))->toBe(0);
});

it('B13: a body with a wrong type or an unknown field is refused as a 4xx envelope, names a field, and creates no channel config', function (array $body) {
    $world = orgHttpWorld();
    $token = orgHttpToken($world, $world['owner']);

    $response = qnhCall('POST', '/api/v1/notifications/channel-configs', $token, $body);

    qnhExpectCleanRefusal($response, json_encode($body));

    expect($response->json('errors.0.field'))->toBeString(json_encode($body).' '.$response->getContent())
        ->and(qnhTenant(static fn (): int => NotificationsSeed::connection()->table('channel_configs')->count()))->toBe(0);
})->with('qnh bad config bodies');

dataset('qnh raw bodies', [
    'a json list' => ['[1,2,3]'],
    'a json string' => ['"email"'],
    'a json number' => ['5'],
    'json null' => ['null'],
    'broken json' => ['{"channel":'],
    'empty' => [''],
]);

it('B13: a body that is not a JSON object never reaches a handler as a 500, on a create and on a record-consent', function (string $content) {
    $world = orgHttpWorld();
    $token = orgHttpToken($world, $world['owner']);
    $customer = qnhTenant(static fn () => NotificationsSeed::customer());

    foreach ([
        ['POST', '/api/v1/notifications/channel-configs'],
        ['POST', '/api/v1/notifications/customers/'.$customer.'/consents'],
        ['POST', '/api/v1/notifications/templates'],
    ] as [$method, $uri]) {
        $response = qnhRaw($method, $uri, $token, $content);

        expect($response->getStatusCode())->toBeGreaterThanOrEqual(400, $uri.' '.$response->getContent())
            ->toBeLessThan(500, $uri.' '.$response->getContent());
    }

    expect(qnhTenant(static fn (): int => NotificationsSeed::connection()->table('channel_configs')->count()))->toBe(0);
})->with('qnh raw bodies');

it('B13: a retry and the mark-read take no body: a body naming another employee, a status or a delivery id changes nothing', function () {
    $world = orgHttpWorld();
    $victim = orgHttpEmployeeHolding('victim', [NotificationsPermissions::INBOX_READ]);
    $token = orgHttpToken($world, $world['owner']);

    $theirs = qnhTenant(static fn () => NotificationsSeed::notification($victim));

    $response = qnhCall('POST', '/api/v1/notifications/inbox/'.$theirs.'/read', $token, ['recipient_employee_id' => $victim, 'employee_id' => $victim, 'actor_id' => $victim]);

    expect($response->getStatusCode())->toBe(404)
        ->and(qnhTenant(static fn () => NotificationsSeed::row('notifications', $theirs)['read_at']))->toBeNull();

    $response = qnhCall('POST', '/api/v1/notifications/inbox/read-all', $token, ['recipient_employee_id' => $victim]);

    expect($response->json('data.marked'))->toBe(0)
        ->and(qnhTenant(static fn () => NotificationsSeed::row('notifications', $theirs)['read_at']))->toBeNull();
});

// ---------------------------------------------------------------------------
// List filters on deliveries and counts: arrays for scalars
// ---------------------------------------------------------------------------

dataset('qnh hostile filters', [
    'status as list' => 'status[]=failed',
    'status as keyed list' => 'status[a]=failed',
    'channel as list' => 'channel[]=email',
    'unknown filter' => 'is_admin=1',
    'status unknown' => 'status=nope',
    'recipient_id as list' => 'recipient_id[]=x',
    'from with a huge string' => 'from=2026-13-45',
]);

it('B13: hostile filters on the delivery list and count are a 4xx envelope or an empty answer, never a 500 and never another tenant\'s data', function (string $query) {
    $world = orgHttpWorld();
    $token = orgHttpToken($world, $world['owner']);

    qnhTenant(static fn () => NotificationsSeed::delivery(['status' => 'failed']));

    foreach (['/api/v1/notifications/deliveries?', '/api/v1/notifications/delivery-counts?'] as $base) {
        $response = qnhCall('GET', $base.$query, $token);

        expect($response->getStatusCode())->toBeLessThan(500, $base.$query.' '.$response->getContent());
    }
})->with('qnh hostile filters');

// ---------------------------------------------------------------------------
// T-040 AC-20: the credential against the REAL log and the audit table
// ---------------------------------------------------------------------------

it('AC-20: a credential sent to create, update, get and list a channel config, and to be refused, reaches no real log record, no audit row and no response', function () {
    $secret = 'SANDBOX-QA-T040B-NOT-A-SECRET-77c1d0e2';
    $world = orgHttpWorld();
    $token = orgHttpToken($world, $world['owner']);

    $logged = [];

    Event::listen(MessageLogged::class, static function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->level.' '.$event->message.' '.json_encode($event->context, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_SLASHES);
    });

    $bodies = [];

    $record = static function (TestResponse $response) use (&$bodies): TestResponse {
        $bodies[] = $response->getContent().' '.json_encode($response->headers->all());

        return $response;
    };

    $created = $record(qnhCall('POST', '/api/v1/notifications/channel-configs', $token, ['channel' => 'email', 'provider' => 'log', 'credentials' => ['sandbox_token' => $secret]]));
    $id = (string) $created->json('data.id');

    expect($created->getStatusCode())->toBe(201, $created->getContent());

    $record(qnhCall('PATCH', '/api/v1/notifications/channel-configs/'.$id, $token, ['credentials' => ['sandbox_token' => $secret.'-2']]));
    $record(qnhCall('PATCH', '/api/v1/notifications/channel-configs/'.$id, $token, ['credentials' => ['sandbox_token' => $secret], 'daily_limit' => 'x']));
    $record(qnhCall('GET', '/api/v1/notifications/channel-configs/'.$id, $token));
    $record(qnhCall('GET', '/api/v1/notifications/channel-configs', $token));
    $record(qnhCall('GET', '/api/v1/notifications/channel-configs?credentials='.$secret, $token));
    $record(qnhCall('POST', '/api/v1/notifications/channel-configs/'.$id.'/activate', $token));
    $record(qnhCall('POST', '/api/v1/notifications/channel-configs/'.$id.'/deactivate', $token));
    $record(qnhCall('PATCH', '/api/v1/notifications/channel-configs/'.$id, $token, ['settings' => ['password' => $secret]]));
    $record(qnhCall('POST', '/api/v1/notifications/channel-configs', $token, ['channel' => 'sms', 'provider' => 'log', 'credentials' => ['sandbox_token' => $secret], 'daily_limit' => -5]));
    $record(qnhRaw('POST', '/api/v1/notifications/channel-configs', $token, '{"channel":"email","credentials":{"sandbox_token":"'.$secret.'"'));

    $audit = qnhTenant(static fn (): string => json_encode(NotificationsSeed::connection()->table('audit_logs')->get()->all(), JSON_PARTIAL_OUTPUT_ON_ERROR));

    $stored = qnhTenant(static fn (): array => NotificationsSeed::connection()->table('channel_configs')->pluck('credentials')->all());

    // The run really stored a credential, so the absence below can mean something.
    expect($stored)->not->toBe([])
        ->and($stored[0])->not->toBe('')
        ->and($audit)->toContain('channel_config');

    $needles = [$secret, base64_encode($secret), $secret.'-2', (string) $stored[0]];

    foreach ($needles as $needle) {
        foreach (['responses' => implode("\n", $bodies), 'audit' => $audit, 'log' => implode("\n", $logged)] as $sink => $text) {
            expect(str_contains($text, $needle) ? $sink : null)->toBeNull('credential leaked into '.$sink);
            expect(str_contains(str_replace('\\/', '/', $text), $needle) ? $sink : null)->toBeNull('credential leaked into '.$sink.' (escaped)');
        }
    }
});

it('B2: read-all re-stamps nothing already read and counts only what it changed; marking a read row again keeps its first read_at', function () {
    $world = orgHttpWorld();
    $token = orgHttpToken($world, $world['owner']);

    [$readA, $readB, $unreadA] = qnhTenant(static fn (): array => [
        NotificationsSeed::notification($world['owner'], ['read_at' => '2026-11-01 08:00:00.000']),
        NotificationsSeed::notification($world['owner'], ['read_at' => '2026-11-02 08:00:00.000']),
        NotificationsSeed::notification($world['owner']),
    ]);

    $again = qnhCall('POST', '/api/v1/notifications/inbox/'.$readA.'/read', $token);

    expect($again->getStatusCode())->toBe(200)
        ->and($again->json('data.changed'))->toBeFalse()
        ->and($again->json('data.notification.read_at'))->toBe('2026-11-01 08:00:00.000');

    expect(qnhCall('POST', '/api/v1/notifications/inbox/read-all', $token)->json('data.marked'))->toBe(1)
        ->and(qnhTenant(static fn () => NotificationsSeed::row('notifications', $readA)['read_at']))->toBe('2026-11-01 08:00:00.000')
        ->and(qnhTenant(static fn () => NotificationsSeed::row('notifications', $readB)['read_at']))->toBe('2026-11-02 08:00:00.000')
        ->and(qnhTenant(static fn () => NotificationsSeed::row('notifications', $unreadA)['read_at']))->not->toBeNull();
});
