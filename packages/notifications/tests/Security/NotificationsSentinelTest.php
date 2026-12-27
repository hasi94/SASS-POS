<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Security;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Notifications\DriverCredentials;
use Flexipos\Contracts\Notifications\NotificationRequest;
use Flexipos\Contracts\Notifications\NotificationSender;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Channels\CredentialVault;
use Flexipos\Notifications\Features\ActivateChannelConfig\ActivateChannelConfig;
use Flexipos\Notifications\Features\ActivateChannelConfig\ActivateChannelConfigHandler;
use Flexipos\Notifications\Features\AttemptDelivery\AttemptDelivery;
use Flexipos\Notifications\Features\AttemptDelivery\AttemptDeliveryHandler;
use Flexipos\Notifications\Features\CountDeliveries\CountDeliveries;
use Flexipos\Notifications\Features\CountDeliveries\CountDeliveriesHandler;
use Flexipos\Notifications\Features\CreateChannelConfig\CreateChannelConfig;
use Flexipos\Notifications\Features\CreateChannelConfig\CreateChannelConfigHandler;
use Flexipos\Notifications\Features\DeactivateChannelConfig\DeactivateChannelConfig;
use Flexipos\Notifications\Features\DeactivateChannelConfig\DeactivateChannelConfigHandler;
use Flexipos\Notifications\Features\GetChannelConfig\GetChannelConfig;
use Flexipos\Notifications\Features\GetChannelConfig\GetChannelConfigHandler;
use Flexipos\Notifications\Features\GetDelivery\GetDelivery;
use Flexipos\Notifications\Features\GetDelivery\GetDeliveryHandler;
use Flexipos\Notifications\Features\ListChannelConfigs\ListChannelConfigs;
use Flexipos\Notifications\Features\ListChannelConfigs\ListChannelConfigsHandler;
use Flexipos\Notifications\Features\ListConsents\ListConsents;
use Flexipos\Notifications\Features\ListConsents\ListConsentsHandler;
use Flexipos\Notifications\Features\ListDeliveries\ListDeliveries;
use Flexipos\Notifications\Features\ListDeliveries\ListDeliveriesHandler;
use Flexipos\Notifications\Features\ListTemplates\ListTemplates;
use Flexipos\Notifications\Features\ListTemplates\ListTemplatesHandler;
use Flexipos\Notifications\Features\UpdateChannelConfig\UpdateChannelConfig;
use Flexipos\Notifications\Features\UpdateChannelConfig\UpdateChannelConfigHandler;
use Flexipos\Notifications\Tests\Support\FixtureDriverProvider;
use Flexipos\Notifications\Tests\Support\NotificationsSeed;
use Flexipos\Notifications\Tests\Support\ScriptedDriver;
use Flexipos\Notifications\Tests\Support\SentinelHarness;
use Flexipos\Notifications\Tests\Support\ThrowingDriver;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-040 plan step 18 - the sentinel test (AC-19, AC-20)
|--------------------------------------------------------------------------
|
| A clearly fake credential goes through create, update, activate, a send to
| the log driver, a driver that throws and echoes it, an attempt whose key was
| swapped, every read and every refusal. Then the harness looks for the
| plaintext and for the ciphertext as stored in every column of every table
| the live tenant schema has, in every log record, every exception, every
| handler result and every outbox payload.
|
| HTTP responses are T-040b's (B13). A scan that finds nothing proves little
| alone, so the controls below plant a leak in each kind of sink and expect to
| be told, and a run without the sentinel is clean.
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/notifications-fixture.php';

const SENTINEL_SECRET = 'SANDBOX-T040-SENTINEL-NOT-A-SECRET-91c4e7';

beforeEach(function () {
    AccessTenantFixture::boot();
    notificationsEnterTenant();

    ScriptedDriver::reset();
    ThrowingDriver::reset();
    FixtureDriverProvider::declaring(app(), [ScriptedDriver::class, ThrowingDriver::class]);

    app()->instance(RunnerClock::class, RunnerClock::fixedAt('2026-11-10 10:00:00.000'));
});

afterEach(function () {
    app()->forgetInstance('encrypter');
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

function sentinelUseKey(?string $key): void
{
    config(['app.key' => $key, 'app.previous_keys' => []]);
    app()->forgetInstance('encrypter');
    app()->forgetInstance(CredentialVault::class);
}

function sentinelNewKey(): string
{
    return 'base64:'.base64_encode(random_bytes(32));
}

/**
 * Put `$secret` through every path that can touch a credential, capturing
 * everything. Returns the ids of the deliveries it made.
 *
 * @return list<int>
 */
function sentinelScenario(SentinelHarness $h, string $secret): array
{
    $key = sentinelNewKey();
    sentinelUseKey($key);

    app()->instance(LoggerInterface::class, $h->log);
    app()->instance('log', $h->log);

    $admin = NotificationsSeed::admin();
    $vault = app(CredentialVault::class);
    $customer = NotificationsSeed::customer('Jane Doe', ['email' => 'jane@example.test']);
    NotificationsSeed::template('order.receipt', 'email', 'en');
    $deliveries = [];

    // Create, update and activate the log config, each naming the credential.
    $created = $h->capture(fn () => app(CreateChannelConfigHandler::class)->handle(new CreateChannelConfig(['channel' => 'email', 'provider' => 'log', 'from_address' => 'shop@example.test', 'credentials' => ['sandbox_token' => $secret]], $admin)));
    $logConfig = $created->configId;

    // Every ciphertext is a needle from the moment it is stored, so one that a
    // later update replaced (and that an audit row might still carry) is kept.
    sentinelCollectCiphertexts($h);

    $h->capture(fn () => app(UpdateChannelConfigHandler::class)->handle(new UpdateChannelConfig($logConfig, ['daily_limit' => 100, 'credentials' => ['sandbox_token' => $secret]], $admin)));
    sentinelCollectCiphertexts($h);
    $h->capture(fn () => app(ActivateChannelConfigHandler::class)->handle(new ActivateChannelConfig($logConfig, $admin)));

    // A real send through the log driver, which is handed the credential.
    $request = static fn (string $key): NotificationRequest => new NotificationRequest('order.receipt', 'email', null, 'customer', $customer, 'transactional', ['name' => 'Jane'], $key, null, null, null, null);

    $sent = $h->capture(fn () => app(NotificationSender::class)->request($request('sentinel-1')));
    $deliveries[] = $sent->deliveryId;
    $h->capture(fn () => app(AttemptDeliveryHandler::class)->handle(new AttemptDelivery($sent->deliveryId)));

    // A driver that throws and echoes the credential and the address.
    $h->capture(fn () => app(DeactivateChannelConfigHandler::class)->handle(new DeactivateChannelConfig($logConfig, $admin)));
    NotificationsSeed::config('email', ThrowingDriver::PROVIDER, ['is_active' => true, 'credentials' => $vault->seal(['api_key' => $secret]), 'credentials_updated_at' => NotificationsSeed::NOW]);
    sentinelCollectCiphertexts($h);
    ThrowingDriver::$message = "refused: key={$secret} for jane@example.test";

    $thrown = $h->capture(fn () => app(NotificationSender::class)->request($request('sentinel-2')));
    $deliveries[] = $thrown->deliveryId;
    $h->capture(fn () => app(AttemptDeliveryHandler::class)->handle(new AttemptDelivery($thrown->deliveryId)));

    // An attempt whose key was swapped: the credentials cannot be opened.
    $swapped = $h->capture(fn () => app(NotificationSender::class)->request($request('sentinel-3')));
    $deliveries[] = $swapped->deliveryId;

    sentinelUseKey(sentinelNewKey());
    $h->capture(fn () => app(AttemptDeliveryHandler::class)->handle(new AttemptDelivery($swapped->deliveryId)));
    sentinelUseKey($key);

    // The credentials object itself, however it is dumped.
    $holder = new DriverCredentials(['sandbox_token' => $secret]);
    $h->record($holder);
    $h->record(var_export($holder, true));
    $h->record(serialize($holder));

    // Every read.
    $h->capture(fn () => app(GetChannelConfigHandler::class)->handle(new GetChannelConfig($logConfig, $admin)));
    $h->capture(fn () => app(ListChannelConfigsHandler::class)->handle(new ListChannelConfigs([], null, null, $admin)));
    $h->capture(fn () => app(ListDeliveriesHandler::class)->handle(new ListDeliveries([], null, null, $admin)));
    $h->capture(fn () => app(CountDeliveriesHandler::class)->handle(new CountDeliveries([], $admin)));
    $h->capture(fn () => app(ListTemplatesHandler::class)->handle(new ListTemplates([], null, null, $admin)));
    $h->capture(fn () => app(ListConsentsHandler::class)->handle(new ListConsents($customer, null, null, $admin)));

    foreach ($deliveries as $id) {
        $h->capture(fn () => app(GetDeliveryHandler::class)->handle(new GetDelivery($id, $admin)));
    }

    // Every refusal that can be handed the credential.
    $create = static fn (array $fields, ?string $actor) => app(CreateChannelConfigHandler::class)->handle(new CreateChannelConfig($fields, $actor));

    $h->capture(fn () => $create(['channel' => 'email', 'provider' => 'log', 'credentials' => ['sandbox_token' => $secret]], $admin));
    $h->capture(fn () => $create(['channel' => 'sms', 'provider' => 'log', 'credentials' => ['not_a_field' => $secret]], $admin));
    $h->capture(fn () => $create(['channel' => 'sms', 'provider' => 'acme_mail', 'credentials' => ['api_key' => $secret]], $admin));
    $h->capture(fn () => $create(['channel' => 'sms', 'provider' => 'null', 'credentials' => ['sandbox_token' => $secret]], $admin));
    $h->capture(fn () => $create(['channel' => 'sms', 'provider' => 'log', 'settings' => ['api_key' => $secret]], $admin));
    $h->capture(fn () => $create(['channel' => 'sms', 'provider' => 'log', 'credentials' => ['sandbox_token' => $secret]], NotificationsSeed::nobody()));
    $h->capture(fn () => $create(['channel' => 'in_app', 'provider' => 'log', 'credentials' => ['sandbox_token' => $secret]], $admin));
    $h->capture(fn () => app(UpdateChannelConfigHandler::class)->handle(new UpdateChannelConfig(NotificationsSeed::ulid(), ['credentials' => ['sandbox_token' => $secret]], $admin)));
    $h->capture(fn () => app(UpdateChannelConfigHandler::class)->handle(new UpdateChannelConfig($logConfig, ['is_active' => true, 'credentials' => ['sandbox_token' => $secret]], $admin)));

    sentinelUseKey(null);
    $h->capture(fn () => $create(['channel' => 'whatsapp', 'provider' => 'log', 'credentials' => ['sandbox_token' => $secret]], $admin));
    sentinelUseKey($key);

    return $deliveries;
}

/**
 * Every stored ciphertext is a needle from here on.
 */
function sentinelCollectCiphertexts(SentinelHarness $h): int
{
    $count = 0;

    foreach (NotificationsSeed::connection()->table('channel_configs')->pluck('credentials') as $stored) {
        if (is_string($stored) && $stored !== '') {
            $h->addCiphertext($stored);
            $count++;
        }
    }

    return $count;
}

it('finds the sentinel and its ciphertext nowhere after the whole life of a credential (AC-19, AC-20)', function () {
    $h = new SentinelHarness(SENTINEL_SECRET);

    $deliveries = sentinelScenario($h, SENTINEL_SECRET);
    $ciphertexts = sentinelCollectCiphertexts($h);
    $scan = $h->scan(NotificationsSeed::connection());

    fwrite(STDERR, "\nsentinel scan: {$scan['tables']} tables, {$scan['columns']} columns, {$ciphertexts} ciphertexts, ".count($h->log->records)." log records, {$h->thrown} refusals\n");

    // The scenario really ran: it stored ciphertext, sent, failed and was refused.
    expect($ciphertexts)->toBe(2)
        ->and($h->ciphertextCount())->toBe(3)
        ->and($h->thrown)->toBeGreaterThanOrEqual(10)
        ->and(count($h->log->records))->toBeGreaterThanOrEqual(1)
        ->and(NotificationsSeed::connection()->table('audit_logs')->where('action', 'notifications_channel_credentials_changed')->count())->toBeGreaterThanOrEqual(1)
        ->and(NotificationsSeed::connection()->table('deliveries')->whereIn('id', $deliveries)->orderBy('id')->pluck('status')->all())->toBe(['sent', 'queued', 'failed'])
        ->and((string) NotificationsSeed::connection()->table('deliveries')->where('id', $deliveries[1])->value('error'))->toContain('[redacted]')
        ->and(NotificationsSeed::connection()->table('deliveries')->where('id', $deliveries[2])->value('error_code'))->toBe('credentials_undecryptable');

    // ... and the scan really read the schema: every table, many columns.
    expect($scan['tables'])->toBeGreaterThanOrEqual(70)
        ->and($scan['columns'])->toBeGreaterThanOrEqual(500)
        ->and($scan['findings'])->toBe([]);
});

it('is clean for a run that never carried the sentinel, so the needle is not common text (AC-19)', function () {
    $h = new SentinelHarness(SENTINEL_SECRET);

    sentinelScenario($h, 'PLAIN-OTHER-CREDENTIAL-VALUE');
    sentinelCollectCiphertexts($h);

    expect($h->scan(NotificationsSeed::connection())['findings'])->toBe([]);
});

it('finds nothing in a tenant where nothing happened (control: a baseline)', function () {
    $h = new SentinelHarness(SENTINEL_SECRET);

    $scan = $h->scan(NotificationsSeed::connection());

    expect($scan['findings'])->toBe([])->and($scan['tables'])->toBeGreaterThanOrEqual(70);
});

// -- Controls: a deliberate leak into each kind of sink is detected --------

it('detects the plaintext in a table column (control)', function () {
    NotificationsSeed::delivery(['error' => 'refused '.SENTINEL_SECRET]);

    $scan = (new SentinelHarness(SENTINEL_SECRET))->scan(NotificationsSeed::connection());

    expect($scan['findings'])->toBe(['table deliveries.error: plaintext']);
});

it('detects the plaintext even in the one column that holds the ciphertext (control)', function () {
    NotificationsSeed::config('email', 'log', ['credentials' => 'oops '.SENTINEL_SECRET]);

    expect((new SentinelHarness(SENTINEL_SECRET))->scan(NotificationsSeed::connection())['findings'])->toBe(['table channel_configs.credentials: plaintext']);
});

it('detects the ciphertext in any column but the one it belongs in, and not in that one (control)', function () {
    sentinelUseKey(sentinelNewKey());

    $stored = app(CredentialVault::class)->seal(['sandbox_token' => SENTINEL_SECRET]);
    $h = new SentinelHarness(SENTINEL_SECRET);
    $h->addCiphertext($stored);

    NotificationsSeed::config('email', 'log', ['credentials' => $stored]);

    expect($h->scan(NotificationsSeed::connection())['findings'])->toBe([]);

    NotificationsSeed::connection()->table('audit_logs')->insert([
        'actor_type' => 'employee', 'module' => 'notifications', 'action' => 'notifications_channel_updated', 'subject_type' => 'channel_config', 'subject_id' => NotificationsSeed::ulid(),
        'after' => json_encode(['credentials' => $stored]), 'created_at' => NotificationsSeed::NOW,
    ]);

    $findings = $h->scan(NotificationsSeed::connection())['findings'];

    // The row is JSON, so the slashes of the base64 text are escaped in it; the
    // harness finds the whole ciphertext anyway.
    expect($findings)->not->toBe([])
        ->and(implode(' | ', $findings))->toContain('table audit_logs.after: ciphertext:');

    // The decoded envelope leaks the encrypted value on its own: found as well.
    NotificationsSeed::connection()->table('audit_logs')->delete();
    NotificationsSeed::connection()->table('audit_logs')->insert([
        'actor_type' => 'employee', 'module' => 'notifications', 'action' => 'notifications_channel_updated', 'subject_type' => 'channel_config', 'subject_id' => NotificationsSeed::ulid(),
        'before' => (string) base64_decode($stored, true), 'created_at' => NotificationsSeed::NOW,
    ]);

    expect(implode(' | ', $h->scan(NotificationsSeed::connection())['findings']))->toContain('table audit_logs.before: ciphertext-value:');
});

it('detects the plaintext in a log record, an exception, a result and an outbox payload (control)', function () {
    $h = new SentinelHarness(SENTINEL_SECRET);

    $h->log->warning('driver said '.SENTINEL_SECRET, ['context' => 'x']);
    $h->capture(static function (): never {
        throw new RuntimeException('failed with '.SENTINEL_SECRET);
    });
    $h->record(['credential' => SENTINEL_SECRET]);

    NotificationsSeed::connection()->table('outbox_events')->insert([
        'id' => NotificationsSeed::ulid(), 'type' => 'notification.delivery_requested', 'version' => 1, 'aggregate_type' => 'delivery', 'aggregate_id' => NotificationsSeed::ulid(),
        'payload' => json_encode(['delivery_id' => 1, 'leak' => SENTINEL_SECRET]), 'occurred_at' => NotificationsSeed::NOW, 'actor' => json_encode(['type' => 'system', 'id' => null, 'name' => null]),
    ]);

    $findings = $h->scan(NotificationsSeed::connection())['findings'];

    expect($findings)->toContain('log: plaintext')
        ->toContain('exception: plaintext')
        ->toContain('result: plaintext')
        ->toContain('outbox payload: plaintext')
        ->toContain('table outbox_events.payload: plaintext');
});

it('detects the sentinel in a refusal context and in a previous exception (control)', function () {
    $h = new SentinelHarness(SENTINEL_SECRET);

    $h->capture(static function (): never {
        throw new RuntimeException('outer', 0, new RuntimeException('inner '.SENTINEL_SECRET));
    });

    expect($h->scan(NotificationsSeed::connection())['findings'])->toContain('exception: plaintext');
});

it('detects the sentinel in an HTTP response body, in a header and in a base64 copy of either (control, T-040b B13)', function () {
    $clean = new SentinelHarness(SENTINEL_SECRET);
    $clean->recordResponse(200, ['content-type' => ['application/json']], '{"success":true}');

    expect($clean->scan(NotificationsSeed::connection())['findings'])->toBe([]);

    $body = new SentinelHarness(SENTINEL_SECRET);
    $body->recordResponse(422, ['content-type' => ['application/json']], '{"detail":"'.SENTINEL_SECRET.'"}');

    $header = new SentinelHarness(SENTINEL_SECRET);
    $header->recordResponse(200, ['x-debug' => [SENTINEL_SECRET]], '{}');

    $encoded = new SentinelHarness(SENTINEL_SECRET);
    $encoded->recordResponse(200, [], '{"blob":"'.base64_encode(SENTINEL_SECRET).'"}');

    expect($body->scan(NotificationsSeed::connection())['findings'])->toContain('http response: plaintext')
        ->and($header->scan(NotificationsSeed::connection())['findings'])->toContain('http response: plaintext')
        ->and($encoded->scan(NotificationsSeed::connection())['findings'])->toContain('http response: base64')
        ->and($body->responseCount)->toBe(1);
});

it('detects a base64 copy of the sentinel (control)', function () {
    $h = new SentinelHarness(SENTINEL_SECRET);
    $h->log->info('x', ['blob' => base64_encode(SENTINEL_SECRET)]);

    expect($h->scan(NotificationsSeed::connection())['findings'])->toContain('log: base64');
});
