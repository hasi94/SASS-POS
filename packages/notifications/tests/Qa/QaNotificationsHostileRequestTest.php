<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Notifications\DeliveryStatus;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Contracts\Notifications\NotificationRequest;
use Flexipos\Contracts\Notifications\NotificationSender;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Tests\Support\NotificationsRefusals;
use Flexipos\Notifications\Tests\Support\NotificationsSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-040 QA - hostile input at the request boundary (AC-27, AC-28, AC-39 to
| AC-44, AC-48, AC-51, AC-56, AC-25)
|--------------------------------------------------------------------------
|
| Template injection (a placeholder inside a value, braces inside a value),
| header and line injection through CR/LF and the Unicode line and
| bidirectional characters, look-alike and trailing-newline keys, over-size
| renders, forged and cross-tenant recipient ids. Every refusal must leave
| both the deliveries table and the outbox empty. Plain assertions of the
| stored text, never "no exception".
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

/**
 * An active e-mail log config, an e-mail template `qa.t` with a string
 * variable `v` (1000 characters) and a customer with an address.
 *
 * @param  array<string, mixed>  $variables  the template's declared variables
 * @return array{customer: string}
 */
function qaHostileWorld(?array $variables = null, string $subject = 'S {{v}}', string $body = 'B {{v}} E', string $channel = 'email'): array
{
    NotificationsSeed::config($channel, 'log', ['is_active' => true]);
    NotificationsSeed::template('qa.t', $channel, 'en', [
        'subject' => in_array($channel, ['email', 'in_app'], true) ? $subject : null,
        'body' => $body,
        'variables' => json_encode($variables ?? ['v' => ['type' => 'string', 'required' => true, 'max_length' => 1000]]),
    ]);

    return ['customer' => NotificationsSeed::customer('Jane', ['email' => 'jane@example.test', 'phone' => '+15550100'])];
}

/**
 * @param  array<string, mixed>  $override
 */
function qaHostileRequest(string $customer, array $override = []): NotificationRequest
{
    return new NotificationRequest(...array_merge([
        'templateKey' => 'qa.t',
        'channel' => 'email',
        'locale' => null,
        'recipientType' => 'customer',
        'recipientId' => $customer,
        'category' => 'transactional',
        'variables' => ['v' => 'x'],
        'idempotencyKey' => 'qa-key-'.bin2hex(random_bytes(4)),
        'sourceEventId' => null,
        'priority' => null,
        'data' => null,
        'actionUrl' => null,
    ], $override));
}

/**
 * @return array{0: int, 1: int}
 */
function qaHostileCounts(): array
{
    return [
        NotificationsSeed::connection()->table('deliveries')->count(),
        NotificationsSeed::connection()->table('outbox_events')->count(),
    ];
}

function qaHostileSend(NotificationRequest $request): int
{
    /** @var NotificationSender $sender */
    $sender = app(NotificationSender::class);
    $receipt = $sender->request($request);

    expect($receipt->status)->toBe(DeliveryStatus::Queued);

    return $receipt->deliveryId;
}

/**
 * @return array<string, mixed>
 */
function qaHostileRow(int $id): array
{
    return (array) NotificationsSeed::connection()->table('deliveries')->where('id', $id)->first();
}

/**
 * @param  callable(): mixed  $operation
 */
function qaHostileRefused(callable $operation): NotificationRefused
{
    $before = qaHostileCounts();
    $refused = NotificationsRefusals::capture($operation);

    expect(qaHostileCounts())->toBe($before);

    return $refused;
}

it('never evaluates a placeholder or a brace that arrives inside a value, and escapes the body once (AC-41, AC-42, AC-44)', function (string $value, string $subject, string $body) {
    $world = qaHostileWorld();

    $id = qaHostileSend(qaHostileRequest($world['customer'], ['variables' => ['v' => $value]]));
    $row = qaHostileRow($id);

    expect($row['subject'])->toBe($subject)
        ->and($row['body'])->toBe($body)
        // an e-mail subject can never carry a header break
        ->and($row['subject'])->not->toMatch('/[\r\n\x{2028}\x{2029}]/u');
})->with([
    'a placeholder' => ['{{v}}', 'S {{v}}', 'B {{v}} E'],
    'a triple brace' => ['{{{v}}}', 'S {{{v}}}', 'B {{{v}}} E'],
    'a section tag' => ['{{#v}}x{{/v}}', 'S {{#v}}x{{/v}}', 'B {{#v}}x{{/v}} E'],
    'a spaced placeholder' => ['{{ v }}', 'S {{ v }}', 'B {{ v }} E'],
    'a lone closing brace' => ['}}', 'S }}', 'B }} E'],
    'an entity is escaped once, never twice' => ['&lt;b&gt;', 'S &lt;b&gt;', 'B &amp;lt;b&amp;gt; E'],
    'markup' => ['<script>alert(1)</script>', 'S <script>alert(1)</script>', 'B &lt;script&gt;alert(1)&lt;/script&gt; E'],
    'quotes and an ampersand' => ['O\'Neil & "co"', 'S O\'Neil & "co"', 'B O&#039;Neil &amp; &quot;co&quot; E'],
    'a header break' => ["x\r\nBcc: a@b.test", 'S xBcc: a@b.test', "B x\r\nBcc: a@b.test E"],
    'a bare line feed' => ["x\ny", 'S xy', "B x\ny E"],
    'bidi overrides, isolates, line and paragraph separators' => ["a\u{202A}b\u{202E}c\u{2066}d\u{2069}e\u{2028}f\u{2029}g", 'S abcdefg', "B a\u{202A}b\u{202E}c\u{2066}d\u{2069}e\u{2028}f\u{2029}g E"],
    'a tab and a C1 control' => ["a\tb\u{0085}c", 'S a bc', "B a\tb\u{0085}c E"],
    'multi-byte text' => ['Zoë 😀 日本', 'S Zoë 😀 日本', 'B Zoë 😀 日本 E'],
]);

it('keeps a value apart from a second variable, so one value cannot reveal another (AC-44)', function () {
    $world = qaHostileWorld(
        ['v' => ['type' => 'string', 'required' => true, 'max_length' => 200], 'w' => ['type' => 'string', 'required' => true, 'max_length' => 200]],
        'S {{v}}',
        'B {{v}} then {{w}}',
    );

    $id = qaHostileSend(qaHostileRequest($world['customer'], ['variables' => ['v' => '{{w}}', 'w' => 'SECRET-W']]));

    expect(qaHostileRow($id)['body'])->toBe('B {{w}} then SECRET-W')
        ->and(qaHostileRow($id)['subject'])->toBe('S {{w}}');
});

it('refuses a template key, locale or recipient shaped to look right (AC-27, AC-28, AC-51)', function (array $override) {
    $world = qaHostileWorld();

    qaHostileRefused(fn () => qaHostileSend(qaHostileRequest($world['customer'], $override)));
})->with([
    'trailing newline on the key' => [['templateKey' => "qa.t\n"]],
    'leading space' => [['templateKey' => ' qa.t']],
    'upper-case key' => [['templateKey' => 'QA.T']],
    'a Cyrillic a' => [['templateKey' => "q\u{0430}.t"]],
    'a full-width t' => [['templateKey' => "qa.\u{FF54}"]],
    'a NUL byte' => [['templateKey' => "qa.t\0"]],
    'an 81-character key' => [['templateKey' => 'a'.str_repeat('b', 80)]],
    'an empty key' => [['templateKey' => '']],
    'a locale with a trailing newline' => [['locale' => "en\n"]],
    'an upper-case locale' => [['locale' => 'EN']],
    'an underscore locale' => [['locale' => 'en_GB']],
    'a lower-case region' => [['locale' => 'en-gb']],
    'webhook' => [['channel' => 'webhook']],
    'a channel with a trailing space' => [['channel' => 'email ']],
    'a category in capitals' => [['category' => 'Transactional']],
    'a raw address as the recipient type' => [['recipientType' => 'email']],
    'an address as the recipient id' => [['recipientId' => 'jane@example.test']],
    'a SQL fragment as the recipient id' => [['recipientId' => "' OR 1=1 --"]],
    'a 25-character recipient id' => [['recipientId' => str_repeat('A', 25)]],
    'a 27-character recipient id' => [['recipientId' => str_repeat('A', 27)]],
    'a key with a newline' => [['idempotencyKey' => "k\nk"]],
    'a key with a non-ASCII letter' => [['idempotencyKey' => "k\u{00E9}"]],
    'an empty key (idempotency)' => [['idempotencyKey' => '']],
]);

it('refuses a ULID-shaped customer id that does not exist, as recipient_not_found (AC-51)', function () {
    $world = qaHostileWorld();

    $refused = qaHostileRefused(fn () => qaHostileSend(qaHostileRequest($world['customer'], ['recipientId' => NotificationsSeed::ulid()])));

    expect($refused->reason)->toBe(NotificationRefusal::RecipientNotFound);
});

it('does not see another tenant\'s customer, and writes nothing in either tenant (AC-25, AC-51)', function () {
    $world = qaHostileWorld();
    $foreign = $world['customer'];

    AccessTenantFixture::switchTo('tenant-b');
    qaHostileWorld();

    $refused = qaHostileRefused(fn () => qaHostileSend(qaHostileRequest($foreign)));

    expect($refused->reason)->toBe(NotificationRefusal::RecipientNotFound);

    AccessTenantFixture::switchTo('tenant-a');

    expect(qaHostileCounts())->toBe([0, 0]);
});

it('refuses every value that does not satisfy its declared string type, naming the variable (AC-39, AC-40)', function (mixed $value) {
    $world = qaHostileWorld();

    $refused = qaHostileRefused(fn () => qaHostileSend(qaHostileRequest($world['customer'], ['variables' => ['v' => $value]])));

    expect($refused->reason)->toBeIn([NotificationRefusal::InvalidVariable, NotificationRefusal::Validation]);
})->with([
    'an array' => [['x']],
    'an object' => [['a' => 'b']],
    'null' => [null],
    'true' => [true],
    'an integer' => [12],
    'a float' => [1.5],
    'a NUL byte' => ["a\0b"],
    'invalid UTF-8' => ["\xC3\x28"],
    '1001 characters' => [str_repeat('x', 1001)],
]);

it('accepts a string value of exactly its maximum length (AC-40)', function () {
    $world = qaHostileWorld(null, 'S');

    $id = qaHostileSend(qaHostileRequest($world['customer'], ['variables' => ['v' => str_repeat('é', 1000)]]));

    expect(mb_strlen((string) qaHostileRow($id)['body']))->toBe(1000 + mb_strlen('B  E'));
});

it('refuses a missing, an unknown and a numerically named variable, each by its own code (AC-39)', function () {
    $world = qaHostileWorld();

    expect(qaHostileRefused(fn () => qaHostileSend(qaHostileRequest($world['customer'], ['variables' => []])))->reason)
        ->toBe(NotificationRefusal::MissingVariable)
        ->and(qaHostileRefused(fn () => qaHostileSend(qaHostileRequest($world['customer'], ['variables' => ['v' => 'x', 'typo' => 'y']])))->reason)
        ->toBe(NotificationRefusal::UnknownVariable)
        ->and(qaHostileRefused(fn () => qaHostileSend(qaHostileRequest($world['customer'], ['variables' => ['v' => 'x', '0' => 'y']])))->reason)
        ->toBe(NotificationRefusal::UnknownVariable)
        ->and(qaHostileRefused(fn () => qaHostileSend(qaHostileRequest($world['customer'], ['variables' => ['v' => 'x', '__proto__' => 'y']])))->reason)
        ->toBe(NotificationRefusal::UnknownVariable);
});

it('lets a url variable through only as an absolute https address with no user-info, and escapes it in the body (AC-40, AC-43)', function (string $url, bool $valid) {
    $world = qaHostileWorld(['u' => ['type' => 'url', 'required' => true, 'max_length' => 500]], 'S', 'Go <a href="{{u}}">here</a>');

    $request = qaHostileRequest($world['customer'], ['variables' => ['u' => $url]]);

    if (! $valid) {
        qaHostileRefused(fn () => qaHostileSend($request));

        return;
    }

    expect(qaHostileRow(qaHostileSend($request))['body'])->toBe('Go <a href="'.htmlspecialchars($url, ENT_QUOTES).'">here</a>');
})->with([
    'a plain https url' => ['https://shop.example.test/o/1', true],
    'a query with an ampersand and a quote' => ['https://shop.example.test/o?a=1&b="2"', true],
    'javascript' => ['javascript:alert(1)', false],
    'data' => ['data:text/html;base64,AAAA', false],
    'plain http' => ['http://shop.example.test/', false],
    'protocol relative' => ['//shop.example.test/', false],
    'a relative path' => ['/orders/1', false],
    'user-info' => ['https://user:pw@shop.example.test/', false],
    'user-info trick' => ['https://shop.example.test@evil.test/', false],
    'no host' => ['https://', false],
    'no host, only a path' => ['https:///x', false],
    'a space' => ['https://shop.example.test/a b', false],
    'a newline' => ["https://shop.example.test/\nx", false],
    'a tab' => ["https://shop.example.test/\tx", false],
    'a no-break space' => ["https://shop.example.test/\u{00A0}x", false],
    'upper-case scheme' => ['HTTPS://shop.example.test/', false],
    'over 500 characters' => ['https://shop.example.test/'.str_repeat('a', 480), false],
]);

it('refuses a render that passes the limit by one character and accepts one that meets it (AC-48)', function () {
    $world = qaHostileWorld(
        ['v' => ['type' => 'string', 'required' => true, 'max_length' => 1000]],
        '{{v}}',
        '{{v}}{{v}}',
        'sms',
    );

    // sms: no subject; a body of 2 x 800 = 1,600 is the limit.
    $at = qaHostileSend(qaHostileRequest($world['customer'], ['channel' => 'sms', 'variables' => ['v' => str_repeat('a', 800)]]));

    expect(mb_strlen((string) qaHostileRow($at)['body']))->toBe(1600);

    $refused = qaHostileRefused(fn () => qaHostileSend(qaHostileRequest($world['customer'], ['channel' => 'sms', 'variables' => ['v' => str_repeat('a', 801)]])));

    expect($refused->reason)->toBe(NotificationRefusal::RenderedTooLong);
});

it('refuses an e-mail body over 20,000 characters and a subject over 255, never truncating (AC-31, AC-48)', function () {
    $world = qaHostileWorld(
        ['v' => ['type' => 'string', 'required' => true, 'max_length' => 1000]],
        '{{v}}',
        str_repeat('{{v}}', 21),
    );

    $subject = qaHostileRefused(fn () => qaHostileSend(qaHostileRequest($world['customer'], ['variables' => ['v' => str_repeat('s', 256)]])));
    $body = qaHostileRefused(fn () => qaHostileSend(qaHostileRequest($world['customer'], ['variables' => ['v' => str_repeat('b', 960)]])));

    // 21 x 960 = 20,160 > 20,000, and the subject is the 960-character value too.
    expect($subject->reason)->toBe(NotificationRefusal::RenderedTooLong)
        ->and($body->reason)->toBe(NotificationRefusal::RenderedTooLong);
});

it('measures the escaped size, not the raw size, against the body limit (AC-41, AC-48)', function () {
    // 5 x '<' per placeholder becomes 20 characters ("&lt;" x 5) after escaping.
    $world = qaHostileWorld(
        ['v' => ['type' => 'string', 'required' => true, 'max_length' => 1000]],
        'S',
        str_repeat('{{v}}', 21),
    );

    $refused = qaHostileRefused(fn () => qaHostileSend(qaHostileRequest($world['customer'], ['variables' => ['v' => str_repeat('<', 250)]])));

    // raw 21 x 250 = 5,250, escaped 21 x 1,000 = 21,000.
    expect($refused->reason)->toBe(NotificationRefusal::RenderedTooLong);
});
