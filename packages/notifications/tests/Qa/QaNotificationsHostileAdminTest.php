<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Channels\CredentialVault;
use Flexipos\Notifications\Features\CreateChannelConfig\CreateChannelConfig;
use Flexipos\Notifications\Features\CreateChannelConfig\CreateChannelConfigHandler;
use Flexipos\Notifications\Features\GetChannelConfig\GetChannelConfig;
use Flexipos\Notifications\Features\GetChannelConfig\GetChannelConfigHandler;
use Flexipos\Notifications\Features\ListChannelConfigs\ListChannelConfigs;
use Flexipos\Notifications\Features\ListChannelConfigs\ListChannelConfigsHandler;
use Flexipos\Notifications\Features\ListConsents\ListConsents;
use Flexipos\Notifications\Features\ListConsents\ListConsentsHandler;
use Flexipos\Notifications\Features\ListDeliveries\ListDeliveries;
use Flexipos\Notifications\Features\ListDeliveries\ListDeliveriesHandler;
use Flexipos\Notifications\Features\ListTemplates\ListTemplates;
use Flexipos\Notifications\Features\ListTemplates\ListTemplatesHandler;
use Flexipos\Notifications\Features\RecordConsent\RecordConsent;
use Flexipos\Notifications\Features\RecordConsent\RecordConsentHandler;
use Flexipos\Notifications\Features\UpdateChannelConfig\UpdateChannelConfig;
use Flexipos\Notifications\Features\UpdateChannelConfig\UpdateChannelConfigHandler;
use Flexipos\Notifications\Registry\NotificationsPermissions;
use Flexipos\Notifications\Tests\Support\NotificationsRefusals;
use Flexipos\Notifications\Tests\Support\NotificationsSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-040 QA - hostile input on the admin handlers (AC-14 to AC-16, AC-18 to
| AC-22, AC-61, AC-91, forged cursors, page sizes)
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/notifications-fixture.php';

const QA_ADMIN_SENTINEL = 'QA-FAKE-SENTINEL-NOT-A-SECRET-7c2f91';

beforeEach(function () {
    AccessTenantFixture::boot();
    notificationsEnterTenant();

    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => []]);
    app()->forgetInstance('encrypter');
    app()->forgetInstance(CredentialVault::class);
    app()->instance(RunnerClock::class, RunnerClock::fixedAt('2026-11-10 10:00:00.000'));
});

afterEach(function () {
    app()->forgetInstance('encrypter');
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * @param  array<string, mixed>  $fields
 */
function qaAdminCreate(array $fields, ?string $actor): string
{
    /** @var CreateChannelConfigHandler $handler */
    $handler = app(CreateChannelConfigHandler::class);

    return $handler->handle(new CreateChannelConfig($fields, $actor))->configId;
}

/**
 * @return array{0: int, 1: int}
 */
function qaAdminCounts(): array
{
    return [
        NotificationsSeed::connection()->table('channel_configs')->count(),
        NotificationsSeed::connection()->table('audit_logs')->count(),
    ];
}

it('refuses a config body that is shaped to smuggle a secret, a header or a list, writing neither row nor audit (AC-14, AC-16)', function (array $fields) {
    $actor = NotificationsSeed::admin();
    $before = qaAdminCounts();

    $refused = NotificationsRefusals::capture(fn () => qaAdminCreate(array_merge(['channel' => 'email', 'provider' => 'log'], $fields), $actor));

    expect($refused)->toBeInstanceOf(NotificationRefused::class)
        ->and(qaAdminCounts())->toBe($before);
})->with([
    'a settings key API_KEY' => [['settings' => ['API_KEY' => 'x']]],
    'a settings key Password' => [['settings' => ['Password' => 'x']]],
    'a settings key tokenizer' => [['settings' => ['tokenizer' => 'x']]],
    'a settings key credential_ref' => [['settings' => ['credential_ref' => 'x']]],
    'a settings key client_secret' => [['settings' => ['client_secret' => 'x']]],
    'a nested object' => [['settings' => ['a' => ['b' => 1]]]],
    'a float value' => [['settings' => ['a' => 1.5]]],
    'a null value' => [['settings' => ['a' => null]]],
    'twenty-one keys' => [['settings' => array_combine(array_map(fn (int $i): string => 'k'.$i, range(1, 21)), range(1, 21))]],
    'a 201-character value' => [['settings' => ['a' => str_repeat('x', 201)]]],
    'serialised over 4,000 characters' => [['settings' => array_combine(array_map(fn (int $i): string => 'k'.$i, range(1, 20)), array_fill(0, 20, str_repeat('y', 200)))]],
    'a CR/LF header break in the sender' => [['from_address' => "a@b.test\r\nBcc: x@y.test"]],
    'a display name in the sender' => [['from_address' => 'Shop <a@b.test>']],
    'two senders' => [['from_address' => 'a@b.test,c@d.test']],
    'a trailing newline in the sender' => [['from_address' => "a@b.test\n"]],
    'a leading space in the sender' => [['from_address' => ' a@b.test']],
    'a 192-character sender' => [['from_address' => str_repeat('a', 180).'@example.test']],
    'an empty sender' => [['from_address' => '']],
    'a zero daily limit' => [['daily_limit' => 0]],
    'a negative daily limit' => [['daily_limit' => -1]],
    'a fractional daily limit' => [['daily_limit' => 1.5]],
    'a numeric-string daily limit' => [['daily_limit' => '10']],
    'a daily limit over a million' => [['daily_limit' => 1000001]],
    'is_active as a string' => [['is_active' => 'true']],
    'is_active as one' => [['is_active' => 1]],
    'a capitalised channel' => [['channel' => 'Email']],
    'a padded provider' => [['provider' => ' log']],
    'a real provider name' => [['provider' => 'smtp']],
    'in_app' => [['channel' => 'in_app']],
    'webhook' => [['channel' => 'webhook']],
    'an unknown field' => [['webhook_url' => 'https://x.test']],
    'an empty credentials object' => [['credentials' => []]],
    'an undeclared credential field' => [['credentials' => ['api_key' => 'x']]],
    'a nested credential value' => [['credentials' => ['sandbox_token' => ['x']]]],
]);

it('accepts the bounds of a sender, a limit and a settings object (AC-14 to AC-16)', function () {
    $actor = NotificationsSeed::admin();

    $id = qaAdminCreate([
        'channel' => 'email',
        'provider' => 'log',
        'from_address' => 'a@'.str_repeat('b', 63).'.'.str_repeat('b', 63).'.'.str_repeat('b', 61),
        'daily_limit' => 1000000,
        'settings' => array_combine(array_map(fn (int $i): string => 'k'.$i, range(1, 20)), array_fill(0, 20, str_repeat('y', 150))),
    ], $actor);

    $row = NotificationsSeed::row('channel_configs', $id);

    expect($row['daily_limit'])->toBe(1000000)
        ->and(mb_strlen((string) $row['from_address']))->toBe(191);
});

it('refuses a control character in an sms sender and a 51st character (AC-14)', function () {
    $actor = NotificationsSeed::admin();

    foreach (["+1555\x07", str_repeat('1', 51), ''] as $sender) {
        NotificationsRefusals::capture(fn () => qaAdminCreate(['channel' => 'sms', 'provider' => 'log', 'from_address' => $sender], $actor));
    }

    expect(NotificationsSeed::connection()->table('channel_configs')->count())->toBe(0);

    $id = qaAdminCreate(['channel' => 'sms', 'provider' => 'log', 'from_address' => str_repeat('1', 50)], $actor);

    expect(NotificationsSeed::row('channel_configs', $id)['from_address'])->toBe(str_repeat('1', 50));
});

it('never lets a credential value reach a read, a list, an audit row, a refusal or the stored column in clear (AC-19, AC-20)', function () {
    $actor = NotificationsSeed::admin();
    $id = qaAdminCreate(['channel' => 'email', 'provider' => 'log', 'credentials' => ['sandbox_token' => QA_ADMIN_SENTINEL]], $actor);

    $stored = (string) NotificationsSeed::row('channel_configs', $id)['credentials'];

    /** @var GetChannelConfigHandler $get */
    $get = app(GetChannelConfigHandler::class);
    /** @var ListChannelConfigsHandler $list */
    $list = app(ListChannelConfigsHandler::class);

    $surfaces = [
        'column' => $stored,
        'get' => json_encode($get->handle(new GetChannelConfig($id, $actor)), JSON_UNESCAPED_SLASHES),
        'list' => json_encode($list->handle(new ListChannelConfigs([], null, null, $actor))->rows, JSON_UNESCAPED_SLASHES),
        'audit' => json_encode(NotificationsSeed::audit(), JSON_UNESCAPED_SLASHES),
    ];

    // A refused write that names the sentinel as the value of an undeclared field.
    $refused = NotificationsRefusals::capture(fn () => (app(UpdateChannelConfigHandler::class))->handle(
        new UpdateChannelConfig($id, ['credentials' => ['sandbox_token' => 'ok', 'zzz' => QA_ADMIN_SENTINEL]], $actor)
    ));
    $surfaces['refusal'] = $refused->getMessage().json_encode($refused->context).(string) $refused->field;

    // A write that is refused for size, then one that succeeds: the second audit row.
    NotificationsRefusals::capture(fn () => (app(UpdateChannelConfigHandler::class))->handle(
        new UpdateChannelConfig($id, ['credentials' => ['sandbox_token' => QA_ADMIN_SENTINEL.str_repeat('x', 2001)]], $actor)
    ));
    (app(UpdateChannelConfigHandler::class))->handle(new UpdateChannelConfig($id, ['credentials' => ['sandbox_token' => QA_ADMIN_SENTINEL.'-2']], $actor));
    $surfaces['audit_after_rotation'] = json_encode(NotificationsSeed::audit(), JSON_UNESCAPED_SLASHES);
    $surfaces['get_after_rotation'] = json_encode($get->handle(new GetChannelConfig($id, $actor)), JSON_UNESCAPED_SLASHES);

    $rotated = (string) NotificationsSeed::row('channel_configs', $id)['credentials'];

    foreach ($surfaces as $name => $text) {
        // One needle only: Pest's `not->toContain($a, $b)` passes unless BOTH are present, so a message argument makes it vacuous.
        expect(str_contains($text, QA_ADMIN_SENTINEL) ? "sentinel in [{$name}]" : null)->toBeNull();
    }

    // A ciphertext is base64 and may hold a slash: look for it as stored and as JSON escapes it.
    foreach (['get', 'list', 'audit', 'refusal', 'audit_after_rotation', 'get_after_rotation'] as $name) {
        foreach ([$stored, $rotated] as $ciphertext) {
            expect(str_contains($surfaces[$name], $ciphertext) ? "ciphertext in [{$name}]" : null)->toBeNull();
            expect(str_contains($surfaces[$name], str_replace('/', '\\/', $ciphertext)) ? "escaped ciphertext in [{$name}]" : null)->toBeNull();
        }
    }

    expect($rotated)->not->toBe($stored);

    expect($stored)->not->toBe('')->and($stored)->not->toContain('sandbox_token');
});

it('refuses credentials for the null driver and a credential value over 2,000 characters (AC-18)', function () {
    $actor = NotificationsSeed::admin();

    expect(NotificationsRefusals::capture(fn () => qaAdminCreate(['channel' => 'email', 'provider' => 'null', 'credentials' => ['x' => 'y']], $actor))->reason)
        ->toBe(NotificationRefusal::CredentialsNotSupported);

    NotificationsRefusals::capture(fn () => qaAdminCreate(['channel' => 'email', 'provider' => 'log', 'credentials' => ['sandbox_token' => str_repeat('x', 2001)]], $actor));

    $ok = qaAdminCreate(['channel' => 'email', 'provider' => 'log', 'credentials' => ['sandbox_token' => str_repeat('x', 2000)]], $actor);

    expect(NotificationsSeed::row('channel_configs', $ok)['credentials'])->not->toBeNull();
});

it('refuses a credential write with no key and leaves the row untouched (AC-112)', function () {
    $actor = NotificationsSeed::admin();
    $id = qaAdminCreate(['channel' => 'email', 'provider' => 'log'], $actor);
    $before = NotificationsSeed::row('channel_configs', $id);

    config(['app.key' => '']);
    app()->forgetInstance('encrypter');
    app()->forgetInstance(CredentialVault::class);

    $refused = NotificationsRefusals::capture(fn () => (app(UpdateChannelConfigHandler::class))->handle(
        new UpdateChannelConfig($id, ['credentials' => ['sandbox_token' => 'x']], $actor)
    ));

    expect($refused->reason)->toBe(NotificationRefusal::EncryptionUnavailable)
        ->and(NotificationsSeed::row('channel_configs', $id))->toBe($before);
});

it('answers a forged delivery cursor with cursor_invalid and never an error of another kind (AC-91)', function (mixed $cursor) {
    $actor = NotificationsSeed::admin();
    NotificationsSeed::delivery();

    /** @var ListDeliveriesHandler $handler */
    $handler = app(ListDeliveriesHandler::class);

    $refused = NotificationsRefusals::capture(fn () => $handler->handle(new ListDeliveries([], null, $cursor, $actor)));

    expect($refused->reason)->toBe(NotificationRefusal::CursorInvalid);
})->with([
    'an empty string' => [''],
    'an integer' => [5],
    'an array' => [['1']],
    'plain digits' => ['12'],
    'bad characters' => ['ab cd'],
    'a slash' => ['ab/cd'],
    'a padded base64' => ['WyIxIl0='],
    'not base64' => ['!!!!'],
    'base64 of text' => [rtrim(strtr(base64_encode('hello'), '+/', '-_'), '=')],
    'base64 of an object' => [rtrim(strtr(base64_encode('{"id":"1"}'), '+/', '-_'), '=')],
    'a number, not a string' => [rtrim(strtr(base64_encode('[1]'), '+/', '-_'), '=')],
    'two parts' => [rtrim(strtr(base64_encode('["1","2"]'), '+/', '-_'), '=')],
    'a SQL fragment' => [rtrim(strtr(base64_encode('["1 OR 1=1"]'), '+/', '-_'), '=')],
    'a leading zero' => [rtrim(strtr(base64_encode('["01"]'), '+/', '-_'), '=')],
    'zero' => [rtrim(strtr(base64_encode('["0"]'), '+/', '-_'), '=')],
    'a negative id' => [rtrim(strtr(base64_encode('["-1"]'), '+/', '-_'), '=')],
    'a 20-digit id' => [rtrim(strtr(base64_encode('["99999999999999999999"]'), '+/', '-_'), '=')],
    'an id beyond int64' => [rtrim(strtr(base64_encode('["9223372036854775808"]'), '+/', '-_'), '=')],
    'an exponent' => [rtrim(strtr(base64_encode('["1e3"]'), '+/', '-_'), '=')],
    'nested' => [rtrim(strtr(base64_encode('[["1"]]'), '+/', '-_'), '=')],
    'over 1,024 characters' => [str_repeat('A', 1025)],
]);

it('forges nothing past a valid delivery cursor, and a template cursor of the wrong width is refused (AC-37, AC-91)', function () {
    $actor = NotificationsSeed::admin();

    for ($i = 0; $i < 3; $i++) {
        NotificationsSeed::delivery();
    }

    /** @var ListDeliveriesHandler $handler */
    $handler = app(ListDeliveriesHandler::class);
    $first = $handler->handle(new ListDeliveries([], 2, null, $actor));
    $second = $handler->handle(new ListDeliveries([], 2, $first->nextCursor, $actor));

    expect($first->rows)->toHaveCount(2)
        ->and($second->rows)->toHaveCount(1)
        ->and($second->nextCursor)->toBeNull()
        ->and(array_column($first->rows, 'id'))->not->toContain($second->rows[0]['id']);

    $one = rtrim(strtr(base64_encode('["a"]'), '+/', '-_'), '=');

    /** @var ListTemplatesHandler $templates */
    $templates = app(ListTemplatesHandler::class);

    expect(NotificationsRefusals::capture(fn () => $templates->handle(new ListTemplates([], null, $one, $actor)))->reason)
        ->toBe(NotificationRefusal::CursorInvalid);
});

it('refuses every page size that is not a whole number from 1 to 100, on every list (AC-37, AC-91)', function (mixed $limit) {
    $actor = NotificationsSeed::admin();

    foreach ([ListDeliveriesHandler::class => fn () => new ListDeliveries([], $limit, null, $actor),
        ListTemplatesHandler::class => fn () => new ListTemplates([], $limit, null, $actor),
        ListChannelConfigsHandler::class => fn () => new ListChannelConfigs([], $limit, null, $actor),
        ListConsentsHandler::class => fn () => new ListConsents(NotificationsSeed::customer(), $limit, null, $actor),
    ] as $class => $query) {
        $refused = NotificationsRefusals::capture(fn () => app($class)->handle($query()));

        expect($refused->reason)->toBe(NotificationRefusal::PageSizeInvalid, $class);
    }
})->with([
    'zero' => [0],
    'negative' => [-1],
    '101' => [101],
    'a numeric string' => ['25'],
    'a float' => [25.0],
    'true' => [true],
    'an array' => [[25]],
    'the largest integer' => [PHP_INT_MAX],
]);

it('refuses a consent for a customer of another tenant and one whose fields are off-grammar, writing nothing (AC-61)', function () {
    $actor = NotificationsSeed::admin();
    $customer = NotificationsSeed::customer();

    AccessTenantFixture::switchTo('tenant-b');
    $foreign = NotificationsSeed::actor('admin-b', ...NotificationsPermissions::KEYS);

    $handler = fn (string $customerId, array $fields, string $by) => app(RecordConsentHandler::class)->handle(new RecordConsent($customerId, $fields, $by));
    $good = ['channel' => 'email', 'category' => 'marketing', 'status' => 'opted_in', 'source' => 'staff'];

    expect(NotificationsRefusals::capture(fn () => $handler($customer, $good, $foreign))->reason)->toBe(NotificationRefusal::RecipientNotFound);

    AccessTenantFixture::switchTo('tenant-a');

    foreach ([
        ['channel' => 'in_app'], ['channel' => 'Email'], ['category' => 'system'], ['category' => 'Marketing'],
        ['status' => 'OPTED_IN'], ['status' => 'unknown'], ['source' => ''], ['source' => str_repeat('s', 51)],
        ['note' => str_repeat('n', 256)], ['recorded_by' => $actor], ['extra' => 1],
    ] as $bad) {
        NotificationsRefusals::capture(fn () => $handler($customer, array_merge($good, $bad), $actor));
    }

    expect(NotificationsSeed::connection()->table('notification_consents')->count())->toBe(0)
        ->and(NotificationsSeed::connection()->table('audit_logs')->count())->toBe(0);
});
