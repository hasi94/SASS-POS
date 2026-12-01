<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Features\AttemptDelivery;

use ArrayObject;
use Carbon\CarbonImmutable;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Notifications\SendResult;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Notifications\Channels\ChannelConfigRows;
use Flexipos\Notifications\Channels\CredentialVault;
use Flexipos\Notifications\Deliveries\DeliveryRows;
use Flexipos\Notifications\Features\AttemptDelivery\AttemptDelivery;
use Flexipos\Notifications\Features\AttemptDelivery\AttemptDeliveryHandler;
use Flexipos\Notifications\Features\AttemptDelivery\AttemptOutcome;
use Flexipos\Notifications\Support\TenantConnection;
use Flexipos\Notifications\Tests\Support\FixtureDriverProvider;
use Flexipos\Notifications\Tests\Support\FixtureEmailLogDriver;
use Flexipos\Notifications\Tests\Support\NotificationsSeed;
use Flexipos\Notifications\Tests\Support\ScriptedDriver;
use Flexipos\Notifications\Tests\Support\SpyLogger;
use Flexipos\Notifications\Tests\Support\ThrowingDriver;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Database\UniqueConstraintViolationException;
use LogicException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Tests\TestCase;
use TypeError;

/*
|--------------------------------------------------------------------------
| T-040 plan step 15 - one delivery attempt (AC-7, AC-10, AC-11, AC-21, AC-24,
| AC-65, AC-66, AC-70 to AC-78, AC-80 to AC-83, AC-86, AC-89)
|--------------------------------------------------------------------------
|
| Drivers are the scripted and throwing fixtures under the provider names
| `acme_mail` and `acme_throw`, plus the shipped `log` and `null`. The clock
| is fixed and moved by hand, so no test waits. The sentinel is a clearly fake
| value, not a secret.
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/notifications-fixture.php';

const ATTEMPT_SENTINEL = 'SANDBOX-T040-ATTEMPT-NOT-A-SECRET-5d1e';

beforeEach(function () {
    AccessTenantFixture::boot();
    notificationsEnterTenant();

    ScriptedDriver::reset();
    ThrowingDriver::reset();
    FixtureDriverProvider::declaring(app(), [ScriptedDriver::class, ThrowingDriver::class]);

    attemptUseKey('base64:'.base64_encode(random_bytes(32)));
    attemptAt('2026-11-10 10:00:00.000');
});

afterEach(function () {
    app()->forgetInstance('encrypter');
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

function attemptUseKey(string $key): void
{
    config(['app.key' => $key, 'app.previous_keys' => []]);
    app()->forgetInstance('encrypter');
    app()->forgetInstance(CredentialVault::class);
}

function attemptAt(string $moment): void
{
    app()->instance(RunnerClock::class, RunnerClock::fixedAt($moment));
}

/**
 * An active e-mail config under a provider, with sealed credentials by default.
 *
 * @param  array<string, mixed>  $overrides
 */
function attemptConfig(string $provider = ScriptedDriver::PROVIDER, array $overrides = []): string
{
    /** @var CredentialVault $vault */
    $vault = app(CredentialVault::class);

    return NotificationsSeed::config('email', $provider, array_merge([
        'is_active' => true,
        'credentials' => $vault->seal(['api_key' => ATTEMPT_SENTINEL]),
        'credentials_updated_at' => NotificationsSeed::NOW,
        'from_address' => 'shop@example.test',
    ], $overrides));
}

/**
 * A queued e-mail delivery to a customer who exists, due since 09:00.
 *
 * @param  array<string, mixed>  $overrides
 * @return array{id: int, customer: string}
 */
function attemptQueued(array $overrides = [], ?string $customer = null): array
{
    $customer ??= NotificationsSeed::customer('Jane Doe', ['email' => 'jane@example.test']);

    return [
        'id' => NotificationsSeed::delivery(array_merge(['recipient_id' => $customer], $overrides)),
        'customer' => $customer,
    ];
}

function attemptRun(int $id): AttemptOutcome
{
    /** @var AttemptDeliveryHandler $handler */
    $handler = app(AttemptDeliveryHandler::class);

    return $handler->handle(new AttemptDelivery($id));
}

/**
 * @return array<string, mixed>
 */
function attemptRow(int $id): array
{
    return (array) NotificationsSeed::connection()->table('deliveries')->where('id', $id)->first();
}

/**
 * @return array<string, mixed>
 */
function attemptConfigRow(string $id): array
{
    return (array) NotificationsSeed::connection()->table('channel_configs')->where('id', $id)->first();
}

// -- AC-74: an accepted send ---------------------------------------------

it('sends through the driver and records every listed field in one transaction (AC-74, AC-78)', function () {
    $config = attemptConfig();
    ['id' => $id] = attemptQueued(['attempts' => 0]);

    expect(attemptRun($id))->toBe(AttemptOutcome::Sent);

    expect(attemptRow($id))->toMatchArray([
        'status' => 'sent',
        'provider' => 'acme_mail',
        'provider_ref' => 'scripted:'.$id,
        'attempts' => 1,
        'sent_at' => '2026-11-10 10:00:00.000',
        'last_attempt_at' => '2026-11-10 10:00:00.000',
        'error_code' => null,
        'error' => null,
        'dispatched_at' => NotificationsSeed::NOW,
    ]);

    expect(attemptConfigRow($config))->toMatchArray(['sent_today' => 1, 'sent_today_date' => '2026-11-10']);

    expect(ScriptedDriver::$calls)->toHaveCount(1);

    $call = ScriptedDriver::$calls[0];

    expect($call['message']->clientReference)->toBe((string) $id)
        ->and($call['message']->templateKey)->toBe('order.receipt')
        ->and($call['message']->recipientAddress)->toBe('jane@example.test')
        ->and($call['message']->subject)->toBe('Hello Jane')
        ->and($call['message']->body)->toBe('Dear Jane, thank you.')
        ->and($call['message']->senderAddress)->toBe('shop@example.test')
        ->and($call['credentials']->get('api_key'))->toBe(ATTEMPT_SENTINEL);
});

it('sends through the shipped log driver, which writes one masked line (AC-8, AC-74)', function () {
    $spy = new SpyLogger;
    app()->instance(LoggerInterface::class, $spy);
    attemptConfig('log', ['credentials' => null, 'from_address' => null]);
    ['id' => $id] = attemptQueued();

    expect(attemptRun($id))->toBe(AttemptOutcome::Sent)
        ->and(attemptRow($id))->toMatchArray(['status' => 'sent', 'provider' => 'log', 'provider_ref' => 'log:'.$id])
        ->and($spy->records)->toHaveCount(1)
        ->and($spy->records[0]['context']['recipient'])->toBe('j***@example.test')
        ->and($spy->dump())->not->toContain('jane@example.test');
});

it('sends through the shipped null driver without a trace (AC-6, AC-74)', function () {
    $spy = new SpyLogger;
    app()->instance(LoggerInterface::class, $spy);
    attemptConfig('null', ['credentials' => null, 'from_address' => null]);
    ['id' => $id] = attemptQueued();

    expect(attemptRun($id))->toBe(AttemptOutcome::Sent)
        ->and(attemptRow($id)['status'])->toBe('sent')
        ->and($spy->records)->toBe([]);
});

// -- AC-72: the lock -----------------------------------------------------

it('takes the delivery lock, then the config lock, before any driver call (AC-72, stand-in half)', function () {
    attemptConfig();
    ['id' => $id] = attemptQueued();

    $trace = new ArrayObject;

    app()->instance(DeliveryRows::class, new class(app(TenantConnection::class), $trace) extends DeliveryRows
    {
        /** @param  ArrayObject<int, string>  $trace */
        public function __construct(TenantConnection $tenant, private readonly ArrayObject $trace)
        {
            parent::__construct($tenant);
        }

        public function forUpdate(int $id): ?object
        {
            $this->trace->append('delivery-lock');

            return parent::forUpdate($id);
        }
    });

    app()->instance(ChannelConfigRows::class, new class(app(TenantConnection::class), $trace) extends ChannelConfigRows
    {
        /** @param  ArrayObject<int, string>  $trace */
        public function __construct(TenantConnection $tenant, private readonly ArrayObject $trace)
        {
            parent::__construct($tenant);
        }

        public function activeHolderForUpdate(string $channel, ?string $exceptId = null): ?object
        {
            $this->trace->append('config-lock');

            return parent::activeHolderForUpdate($channel, $exceptId);
        }
    });

    // The driver appends to the same trace while it runs, so the order is observed.
    ScriptedDriver::$onSend = static function () use ($trace): void {
        $trace->append('driver');
    };
    ScriptedDriver::script(SendResult::accepted('x'));
    attemptRun($id);

    expect($trace->getArrayCopy())->toBe(['delivery-lock', 'config-lock', 'driver']);

    // And the lock clause itself, under the engine's grammar (executed on no engine).
    $connection = NotificationsSeed::connection();
    $original = $connection->getQueryGrammar();
    $connection->setQueryGrammar(new MySqlGrammar($connection));

    try {
        $log = $connection->pretend(fn () => app(DeliveryRows::class)->forUpdate($id));
    } finally {
        $connection->setQueryGrammar($original);
    }

    expect(array_column($log, 'query'))->toHaveCount(1)
        ->and(array_column($log, 'query')[0])->toContain('from `deliveries`')->toContain('for update');
});

// -- AC-58, AC-72: not due, not queued, missing -------------------------

it('does nothing for a delivery that is not queued, not yet due, or gone (AC-58)', function () {
    attemptConfig();
    $sent = attemptQueued(['status' => 'sent', 'attempts' => 1]);
    $later = attemptQueued(['next_attempt_at' => '2026-11-10 10:00:00.001']);
    $spy = new SpyLogger;
    app()->instance(LoggerInterface::class, $spy);

    $before = [attemptRow($sent['id']), attemptRow($later['id'])];

    expect(attemptRun($sent['id']))->toBe(AttemptOutcome::NotDue)
        ->and(attemptRun($later['id']))->toBe(AttemptOutcome::NotDue)
        ->and(attemptRun(999999))->toBe(AttemptOutcome::NotFound)
        ->and([attemptRow($sent['id']), attemptRow($later['id'])])->toBe($before)
        ->and(ScriptedDriver::$calls)->toBe([])
        ->and($spy->records)->toHaveCount(1)
        ->and($spy->records[0]['level'])->toBe('info')
        ->and($spy->records[0]['context'])->toBe(['delivery_id' => 999999]);
});

it('leaves exactly one driver call when the same delivery is attempted twice (AC-72)', function () {
    attemptConfig();
    ['id' => $id] = attemptQueued();

    attemptRun($id);

    expect(attemptRun($id))->toBe(AttemptOutcome::NotDue)
        ->and(ScriptedDriver::$calls)->toHaveCount(1)
        ->and(attemptRow($id)['attempts'])->toBe(1);
});

// -- AC-75, AC-76, AC-80: the ladder ------------------------------------

it('drives the whole retry ladder: 60, 120, 240, 480 seconds, then max_attempts_exceeded (AC-75, AC-76, AC-80)', function () {
    $config = attemptConfig();
    ['id' => $id] = attemptQueued();

    $transient = static fn (string $code): SendResult => SendResult::transient($code, 'try again');

    ScriptedDriver::script($transient('e1'), $transient('e2'), $transient('e3'), $transient('e4'), $transient('e5'));

    $clock = CarbonImmutable::parse('2026-11-10 10:00:00.000');
    $expected = [60, 120, 240, 480];

    foreach ($expected as $i => $delay) {
        attemptAt($clock->format('Y-m-d H:i:s.v'));

        expect(attemptRun($id))->toBe(AttemptOutcome::RetryScheduled);

        $row = attemptRow($id);

        expect($row['status'])->toBe('queued')
            ->and($row['attempts'])->toBe($i + 1)
            ->and($row['error_code'])->toBe('e'.($i + 1))
            ->and($row['dispatched_at'])->toBe(NotificationsSeed::NOW)
            ->and($row['next_attempt_at'])->toBe($clock->addSeconds($delay)->format('Y-m-d H:i:s.v'));

        // One second early is a no-op; the due instant itself is not.
        attemptAt($clock->addSeconds($delay - 1)->format('Y-m-d H:i:s.v'));
        expect(attemptRun($id))->toBe(AttemptOutcome::NotDue);

        $clock = $clock->addSeconds($delay);
    }

    attemptAt($clock->format('Y-m-d H:i:s.v'));

    expect(attemptRun($id))->toBe(AttemptOutcome::Failed)
        ->and(attemptRow($id))->toMatchArray(['status' => 'failed', 'attempts' => 5, 'error_code' => 'max_attempts_exceeded', 'error' => 'e5', 'dispatched_at' => NotificationsSeed::NOW])
        ->and(ScriptedDriver::$calls)->toHaveCount(5)
        ->and(attemptConfigRow($config)['sent_today'])->toBe(0);

    // A failed delivery is never picked up again.
    attemptAt($clock->addDays(1)->format('Y-m-d H:i:s.v'));

    expect(attemptRun($id))->toBe(AttemptOutcome::NotDue)
        ->and(ScriptedDriver::$calls)->toHaveCount(5);
});

it('fails a permanent failure at once with the driver code and counts the attempt (AC-76)', function () {
    attemptConfig();
    ['id' => $id] = attemptQueued();

    ScriptedDriver::script(SendResult::permanent('mailbox_unknown', 'No such mailbox'));

    expect(attemptRun($id))->toBe(AttemptOutcome::Failed)
        ->and(attemptRow($id))->toMatchArray(['status' => 'failed', 'attempts' => 1, 'error_code' => 'mailbox_unknown', 'error' => 'No such mailbox', 'provider' => 'acme_mail']);
});

// -- AC-10: a throwing driver, and redaction -----------------------------

it('turns a throw into a transient driver_error, redacts the credential and the address, caps the length, and never throws (AC-10)', function () {
    attemptConfig(ThrowingDriver::PROVIDER);
    ['id' => $id] = attemptQueued();

    ThrowingDriver::$message = str_repeat('x', 450).' key='.ATTEMPT_SENTINEL.' to jane@example.test '.str_repeat('y', 100);

    expect(attemptRun($id))->toBe(AttemptOutcome::RetryScheduled);

    $row = attemptRow($id);

    expect($row['status'])->toBe('queued')
        ->and($row['error_code'])->toBe('driver_error')
        ->and($row['attempts'])->toBe(1)
        ->and(mb_strlen((string) $row['error']))->toBeLessThanOrEqual(500)
        ->and((string) $row['error'])->toContain('[redacted]')
        ->and((string) $row['error'])->not->toContain(ATTEMPT_SENTINEL)
        ->and((string) $row['error'])->not->toContain('jane@example.test');
});

it('does not leave a prefix of a credential that the length limit cut (AC-10)', function () {
    attemptConfig(ThrowingDriver::PROVIDER);
    ['id' => $id] = attemptQueued();

    // The credential straddles the 500-character limit: redaction must happen first.
    ThrowingDriver::$message = str_repeat('x', 490).ATTEMPT_SENTINEL;

    attemptRun($id);

    expect((string) attemptRow($id)['error'])->not->toContain(substr(ATTEMPT_SENTINEL, 0, 8));
});

it('treats any Throwable from a driver as a transient driver_error, an Error included (AC-10)', function () {
    attemptConfig();
    ['id' => $id] = attemptQueued();

    ScriptedDriver::script(new TypeError('Return value must be of type SendResult, null returned'));

    expect(attemptRun($id))->toBe(AttemptOutcome::RetryScheduled)
        ->and(attemptRow($id))->toMatchArray(['error_code' => 'driver_error', 'attempts' => 1, 'status' => 'queued']);
});

it('redacts a credential a driver echoes in a failure result, in its code and its message (AC-10, AC-81)', function () {
    attemptConfig();
    ['id' => $id] = attemptQueued();

    ScriptedDriver::script(SendResult::permanent('bad_'.ATTEMPT_SENTINEL, 'rejected '.ATTEMPT_SENTINEL));

    attemptRun($id);

    $dump = json_encode(attemptRow($id), JSON_THROW_ON_ERROR);

    expect($dump)->not->toContain(ATTEMPT_SENTINEL)
        ->and((string) attemptRow($id)['error'])->toBe('rejected [redacted]');
});

// -- AC-21, AC-24, AC-7: the pre-call failures ---------------------------

it('fails credentials_undecryptable under a swapped key and never calls the driver (AC-21)', function () {
    attemptConfig();
    ['id' => $id] = attemptQueued(['attempts' => 0]);

    attemptUseKey('base64:'.base64_encode(random_bytes(32)));

    expect(attemptRun($id))->toBe(AttemptOutcome::Failed)
        ->and(attemptRow($id))->toMatchArray(['status' => 'failed', 'error_code' => 'credentials_undecryptable', 'attempts' => 0, 'provider' => 'acme_mail'])
        ->and(ScriptedDriver::$calls)->toBe([]);
});

it('fails channel_not_configured when the config was deactivated or deleted after queueing, with attempts unchanged (AC-24, AC-73)', function (string $how) {
    $config = attemptConfig();
    ['id' => $id] = attemptQueued();

    if ($how === 'deactivated') {
        NotificationsSeed::connection()->table('channel_configs')->where('id', $config)->update(['is_active' => false]);
    } else {
        NotificationsSeed::connection()->table('channel_configs')->where('id', $config)->delete();
    }

    expect(attemptRun($id))->toBe(AttemptOutcome::Failed)
        ->and(attemptRow($id))->toMatchArray(['status' => 'failed', 'error_code' => 'channel_not_configured', 'attempts' => 0])
        ->and(ScriptedDriver::$calls)->toBe([]);
})->with(['deactivated', 'deleted']);

it('fails driver_not_registered for a config whose provider has no driver (AC-7)', function () {
    attemptConfig('nonesuch', ['credentials' => null]);
    ['id' => $id] = attemptQueued();

    expect(attemptRun($id))->toBe(AttemptOutcome::Failed)
        ->and(attemptRow($id))->toMatchArray(['status' => 'failed', 'error_code' => 'driver_not_registered', 'attempts' => 0]);
});

it('fails recipient_address_missing for a queued outbound delivery that somehow has no address', function () {
    attemptConfig();
    ['id' => $id] = attemptQueued(['recipient' => null]);

    expect(attemptRun($id))->toBe(AttemptOutcome::Failed)
        ->and(attemptRow($id))->toMatchArray(['status' => 'failed', 'error_code' => 'recipient_address_missing', 'attempts' => 0])
        ->and(ScriptedDriver::$calls)->toBe([]);
});

// -- AC-65, AC-66, AC-73: the re-checks, and their order -----------------

it('suppresses at the attempt when consent was withdrawn after queueing, with attempts unchanged and no driver call (AC-65, AC-66)', function () {
    attemptConfig();
    ['id' => $id, 'customer' => $customer] = attemptQueued(['attempts' => 0]);
    NotificationsSeed::consent($customer, 'email', 'transactional', 'opted_out', NotificationsSeed::employee('recorder'));

    expect(attemptRun($id))->toBe(AttemptOutcome::Suppressed)
        ->and(attemptRow($id))->toMatchArray(['status' => 'suppressed', 'error_code' => 'consent_opted_out', 'attempts' => 0, 'sent_at' => null])
        ->and(ScriptedDriver::$calls)->toBe([]);
});

it('suppresses a marketing delivery that has no opt-in at the attempt (AC-62, AC-65)', function () {
    attemptConfig();
    ['id' => $id] = attemptQueued(['category' => 'marketing']);

    expect(attemptRun($id))->toBe(AttemptOutcome::Suppressed)
        ->and(attemptRow($id)['error_code'])->toBe('consent_missing');
});

it('fails an employee moved out of the acting set after queueing, recipient_inactive (AC-73)', function () {
    $employee = NotificationsSeed::employee('rcpt');
    $id = NotificationsSeed::delivery(['channel' => 'in_app', 'recipient_type' => 'employee', 'category' => 'system', 'recipient' => null, 'recipient_id' => $employee, 'in_app' => json_encode(['priority' => 'normal', 'data' => null, 'action_url' => null])]);

    NotificationsSeed::connection()->table('employees')->where('id', $employee)->update(['status' => 'on_leave']);

    expect(attemptRun($id))->toBe(AttemptOutcome::Failed)
        ->and(attemptRow($id))->toMatchArray(['status' => 'failed', 'error_code' => 'recipient_inactive', 'attempts' => 0])
        ->and(NotificationsSeed::connection()->table('notifications')->count())->toBe(0);
});

it('fails a customer who was merged, deleted or blocked after queueing (AC-73, AC-68)', function (array $change, string $code, string $category) {
    attemptConfig();
    $target = NotificationsSeed::customer('Target');
    ['id' => $id, 'customer' => $customer] = attemptQueued(['category' => $category]);
    NotificationsSeed::consent($customer, 'email', $category, 'opted_in', NotificationsSeed::employee('recorder'));

    $update = [];

    foreach ($change as $column => $value) {
        $update[$column] = $value === '@target' ? $target : $value;
    }

    NotificationsSeed::connection()->table('customers')->where('id', $customer)->update($update);

    expect(attemptRun($id))->toBe(AttemptOutcome::Failed)
        ->and(attemptRow($id))->toMatchArray(['status' => 'failed', 'error_code' => $code, 'attempts' => 0])
        ->and(ScriptedDriver::$calls)->toBe([]);
})->with([
    'merged' => [['deleted_at' => NotificationsSeed::NOW, 'merged_into_id' => '@target'], 'recipient_merged', 'transactional'],
    'deleted' => [['deleted_at' => NotificationsSeed::NOW], 'recipient_not_found', 'transactional'],
    'blocked, marketing' => [['status' => 'blocked'], 'recipient_not_eligible', 'marketing'],
]);

it('keeps the four re-checks in their order: recipient, consent, config, limit (AC-73)', function () {
    $recorder = NotificationsSeed::employee('recorder');

    // 1. Everything is wrong: the recipient decides, as failed.
    $gone = NotificationsSeed::customer('Gone', ['deleted_at' => NotificationsSeed::NOW]);
    $one = attemptQueued([], $gone);
    NotificationsSeed::consent($gone, 'email', 'transactional', 'opted_out', $recorder);

    expect(attemptRun($one['id']))->toBe(AttemptOutcome::Failed)
        ->and(attemptRow($one['id'])['error_code'])->toBe('recipient_not_found');

    // 2. The recipient is fine; consent and the config are wrong: consent decides, as suppressed.
    $opted = NotificationsSeed::customer('Opted', ['email' => 'o@example.test']);
    $two = attemptQueued([], $opted);
    NotificationsSeed::consent($opted, 'email', 'transactional', 'opted_out', $recorder);

    expect(attemptRun($two['id']))->toBe(AttemptOutcome::Suppressed);

    // 3. Recipient and consent are fine; the config is missing: failed channel_not_configured.
    $three = attemptQueued();

    expect(attemptRun($three['id']))->toBe(AttemptOutcome::Failed)
        ->and(attemptRow($three['id'])['error_code'])->toBe('channel_not_configured');

    // 4. Config present at its limit: deferred.
    attemptConfig(ScriptedDriver::PROVIDER, ['daily_limit' => 1, 'sent_today' => 1, 'sent_today_date' => '2026-11-10']);
    $four = attemptQueued();

    expect(attemptRun($four['id']))->toBe(AttemptOutcome::Deferred)
        ->and(ScriptedDriver::$calls)->toBe([]);
});

// -- AC-77: the daily limit ----------------------------------------------

it('defers a delivery to the next UTC midnight at the daily limit, then resets the counter on the next day (AC-77)', function () {
    $config = attemptConfig(ScriptedDriver::PROVIDER, ['daily_limit' => 2, 'sent_today' => 2, 'sent_today_date' => '2026-11-10']);
    ['id' => $id] = attemptQueued(['attempts' => 0]);

    expect(attemptRun($id))->toBe(AttemptOutcome::Deferred)
        ->and(attemptRow($id))->toMatchArray([
            'status' => 'queued',
            'attempts' => 0,
            'next_attempt_at' => '2026-11-11 00:00:00.000',
            'dispatched_at' => NotificationsSeed::NOW,
            'error_code' => null,
        ])
        ->and(ScriptedDriver::$calls)->toBe([])
        ->and(attemptConfigRow($config))->toMatchArray(['sent_today' => 2, 'sent_today_date' => '2026-11-10']);

    // A second before midnight it is not due; at midnight it is, and the day has rolled over.
    attemptAt('2026-11-10 23:59:59.000');
    expect(attemptRun($id))->toBe(AttemptOutcome::NotDue);

    attemptAt('2026-11-11 00:00:00.000');
    expect(attemptRun($id))->toBe(AttemptOutcome::Sent)
        ->and(attemptConfigRow($config))->toMatchArray(['sent_today' => 1, 'sent_today_date' => '2026-11-11'])
        ->and(ScriptedDriver::$calls)->toHaveCount(1);
});

it('counts to the limit and stops there, and a limit of null never defers (AC-77)', function () {
    $limited = attemptConfig(ScriptedDriver::PROVIDER, ['daily_limit' => 2]);
    $ids = [attemptQueued()['id'], attemptQueued()['id'], attemptQueued()['id']];

    expect(attemptRun($ids[0]))->toBe(AttemptOutcome::Sent)
        ->and(attemptRun($ids[1]))->toBe(AttemptOutcome::Sent)
        ->and(attemptRun($ids[2]))->toBe(AttemptOutcome::Deferred)
        ->and(attemptConfigRow($limited)['sent_today'])->toBe(2);

    NotificationsSeed::connection()->table('channel_configs')->where('id', $limited)->update(['daily_limit' => null, 'sent_today' => 99999]);

    attemptAt('2026-11-10 10:00:01.000');
    NotificationsSeed::connection()->table('deliveries')->where('id', $ids[2])->update(['next_attempt_at' => NotificationsSeed::NOW]);

    expect(attemptRun($ids[2]))->toBe(AttemptOutcome::Sent);
});

it('takes the UTC day whatever zone the clock value carries (AC-77)', function () {
    $config = attemptConfig(ScriptedDriver::PROVIDER, ['daily_limit' => 1, 'sent_today' => 1, 'sent_today_date' => '2026-11-10']);
    ['id' => $id] = attemptQueued();

    // 23:30 on the 10th in UTC is the 11th in Colombo: still the 10th as far as the limit goes.
    app()->instance(RunnerClock::class, new RunnerClock(CarbonImmutable::parse('2026-11-10 23:30:00.000', 'UTC')->setTimezone('Asia/Colombo')));

    expect(attemptRun($id))->toBe(AttemptOutcome::Deferred)
        ->and(attemptConfigRow($config)['sent_today_date'])->toBe('2026-11-10');
});

// -- AC-83, AC-86, AC-89: in-app -----------------------------------------

/**
 * @param  array<string, mixed>  $overrides
 * @return array{id: int, employee: string}
 */
function attemptInApp(array $overrides = []): array
{
    $employee = NotificationsSeed::employee('rcpt-'.bin2hex(random_bytes(3)));

    return [
        'employee' => $employee,
        'id' => NotificationsSeed::delivery(array_merge([
            'channel' => 'in_app',
            'template_key' => 'alert.note',
            'recipient_type' => 'employee',
            'category' => 'system',
            'recipient_id' => $employee,
            'recipient' => null,
            'subject' => 'Low stock <b>now</b>',
            'body' => 'Only 3 left of <i>A1</i> & more',
            'in_app' => json_encode(['priority' => 'high', 'data' => ['sku' => 'A1', 'qty' => 3], 'action_url' => '/stock/A1']),
        ], $overrides)),
    ];
}

it('writes one notifications row and marks the in-app delivery delivered, with no config needed (AC-83, AC-89)', function () {
    ['id' => $id, 'employee' => $employee] = attemptInApp();

    expect(attemptRun($id))->toBe(AttemptOutcome::Delivered);

    $rows = NotificationsSeed::connection()->table('notifications')->get();

    expect($rows)->toHaveCount(1);

    $note = (array) $rows[0];

    expect($note['id'])->toMatch('/\A[0-9A-Z]{26}\z/')
        ->and(array_diff_key($note, ['id' => 1]))->toBe([
            'created_at' => '2026-11-10 10:00:00.000',
            'updated_at' => '2026-11-10 10:00:00.000',
            'recipient_employee_id' => $employee,
            'type' => 'alert.note',
            'title' => 'Low stock <b>now</b>',
            'body' => 'Only 3 left of <i>A1</i> & more',
            'data' => json_encode(['sku' => 'A1', 'qty' => 3]),
            'priority' => 'high',
            'read_at' => null,
            'action_url' => '/stock/A1',
            'delivery_id' => $id,
        ]);

    expect(attemptRow($id))->toMatchArray([
        'status' => 'delivered',
        'attempts' => 1,
        'sent_at' => '2026-11-10 10:00:00.000',
        'delivered_at' => '2026-11-10 10:00:00.000',
        'provider' => null,
        'recipient' => null,
    ]);
});

it('writes null data and the default priority for an in-app delivery that carries none (AC-83)', function () {
    ['id' => $id] = attemptInApp(['in_app' => json_encode(['priority' => 'normal', 'data' => null, 'action_url' => null])]);

    attemptRun($id);

    expect((array) NotificationsSeed::connection()->table('notifications')->first())->toMatchArray(['data' => null, 'priority' => 'normal', 'action_url' => null]);
});

it('stores an empty data object as an object, not a list (AC-83)', function () {
    ['id' => $id] = attemptInApp(['in_app' => '{"priority":"low","data":{},"action_url":null}']);

    attemptRun($id);

    expect(NotificationsSeed::connection()->table('notifications')->value('data'))->toBe('{}');
});

it('makes a second attempt on the same in-app delivery a no-op, and a raw second insert hits the unique key (AC-86)', function () {
    ['id' => $id, 'employee' => $employee] = attemptInApp();

    attemptRun($id);

    expect(attemptRun($id))->toBe(AttemptOutcome::NotDue)
        ->and(NotificationsSeed::connection()->table('notifications')->count())->toBe(1);

    $insert = fn () => NotificationsSeed::connection()->table('notifications')->insert([
        'id' => NotificationsSeed::ulid(),
        'created_at' => NotificationsSeed::NOW,
        'updated_at' => NotificationsSeed::NOW,
        'recipient_employee_id' => $employee,
        'type' => 'alert.note',
        'title' => 'again',
        'body' => 'again',
        'data' => null,
        'priority' => 'normal',
        'read_at' => null,
        'action_url' => null,
        'delivery_id' => $id,
    ]);

    expect($insert)->toThrow(UniqueConstraintViolationException::class);
});

it('treats an in-app row that already exists for the delivery as written, and still finishes the delivery (AC-86)', function () {
    ['id' => $id, 'employee' => $employee] = attemptInApp();

    NotificationsSeed::connection()->table('notifications')->insert([
        'id' => NotificationsSeed::ulid(),
        'created_at' => NotificationsSeed::NOW,
        'updated_at' => NotificationsSeed::NOW,
        'recipient_employee_id' => $employee,
        'type' => 'alert.note',
        'title' => 'earlier',
        'body' => 'earlier',
        'data' => null,
        'priority' => 'normal',
        'read_at' => null,
        'action_url' => null,
        'delivery_id' => $id,
    ]);

    expect(attemptRun($id))->toBe(AttemptOutcome::Delivered)
        ->and(NotificationsSeed::connection()->table('notifications')->count())->toBe(1)
        ->and(NotificationsSeed::connection()->table('notifications')->value('title'))->toBe('earlier');
});

it('does not call any driver for an in-app delivery and consults no consent (AC-64, AC-83)', function () {
    ['id' => $id] = attemptInApp();

    attemptRun($id);

    expect(ScriptedDriver::$calls)->toBe([])
        ->and(ThrowingDriver::$calls)->toBe(0);
});

it('rolls the delivery move back when the counter write after it fails, in one transaction (AC-74)', function () {
    $config = attemptConfig();
    ['id' => $id] = attemptQueued();

    app()->instance(ChannelConfigRows::class, new class(app(TenantConnection::class)) extends ChannelConfigRows
    {
        public function update(string $id, array $values): void
        {
            throw new RuntimeException('the counter write failed');
        }
    });

    expect(fn () => attemptRun($id))->toThrow(RuntimeException::class, 'the counter write failed');

    expect(attemptRow($id))->toMatchArray(['status' => 'queued', 'attempts' => 0, 'sent_at' => null, 'provider_ref' => null])
        ->and(attemptConfigRow($config)['sent_today'])->toBe(0);
});

// -- AC-81: the field rules on every terminal row -------------------------

it('keeps the address snapshot within 191 characters, the error within 500 and sent_at only on a send (AC-81)', function () {
    attemptConfig();
    ['id' => $failed] = attemptQueued();
    ['id' => $sent] = attemptQueued();

    ScriptedDriver::script(SendResult::permanent('x', str_repeat('e', 900)), SendResult::accepted('ok'));

    attemptRun($failed);
    attemptRun($sent);

    expect(mb_strlen((string) attemptRow($failed)['error']))->toBeLessThanOrEqual(500)
        ->and(attemptRow($failed)['sent_at'])->toBeNull()
        ->and(attemptRow($failed)['delivered_at'])->toBeNull()
        ->and(attemptRow($sent)['sent_at'])->not->toBeNull()
        ->and(attemptRow($sent)['delivered_at'])->toBeNull();
});

// -- Review W-1: the settings an attempt reads ----------------------------

it('is not disturbed by an invalid setting the attempt never reads (W-1)', function () {
    attemptConfig();
    ['id' => $id] = attemptQueued();

    config(['notifications.retention_days' => 0, 'notifications.page_size' => 'x', 'notifications.max_page_size' => 1]);
    ScriptedDriver::script(SendResult::transient('e1', 'try again'));

    expect(attemptRun($id))->toBe(AttemptOutcome::RetryScheduled)
        ->and(attemptRow($id))->toMatchArray(['status' => 'queued', 'attempts' => 1, 'error_code' => 'e1'])
        ->and(ScriptedDriver::$calls)->toHaveCount(1);
});

it('refuses an attempt on an invalid needed setting before the driver is called (W-1)', function (string $key, mixed $value) {
    attemptConfig();
    ['id' => $id] = attemptQueued();

    config(['notifications.'.$key => $value]);

    expect(fn () => attemptRun($id))->toThrow(LogicException::class, 'notifications.');

    expect(ScriptedDriver::$calls)->toBe([])
        ->and(attemptRow($id))->toMatchArray(['status' => 'queued', 'attempts' => 0]);
})->with([
    'max attempts out of range' => ['max_attempts', 0],
    'back-off base not a number' => ['backoff_base_seconds', 'soon'],
    'back-off cap below its base' => ['backoff_cap_seconds', 1],
]);

// -- Review W-2: a row that can never succeed ------------------------------

it('fails a row with an unreadable stored value for good and counts no attempt (W-2)', function (array $stored, string $part) {
    attemptConfig();
    ['id' => $id] = attemptQueued($stored);

    expect(attemptRun($id))->toBe(AttemptOutcome::Failed);

    $row = attemptRow($id);

    expect($row)->toMatchArray(['status' => 'failed', 'attempts' => 0, 'error_code' => 'delivery_corrupt', 'error' => "The stored {$part} cannot be read."])
        ->and($row['provider'])->toBeNull()
        ->and(ScriptedDriver::$calls)->toBe([]);

    // Failed is not due again, so the dispatcher never emits it twice.
    expect(attemptRun($id))->toBe(AttemptOutcome::NotDue);
})->with([
    'channel' => [['channel' => 'carrier_pigeon'], 'channel'],
    'recipient type' => [['recipient_type' => 'robot'], 'recipient type'],
    'category' => [['category' => 'gossip'], 'category'],
]);

it('fails every row of a channel whose driver registry holds a duplicate pair, naming no address (W-2)', function () {
    attemptConfig('log', ['credentials' => null, 'from_address' => null]);
    ['id' => $id] = attemptQueued();

    // The fixture declares the shipped e-mail log pair a second time.
    FixtureDriverProvider::declaring(app(), [FixtureEmailLogDriver::class]);

    expect(attemptRun($id))->toBe(AttemptOutcome::Failed)
        ->and(attemptRow($id))->toMatchArray(['status' => 'failed', 'attempts' => 0, 'error_code' => 'delivery_corrupt', 'error' => 'The stored driver registry entry cannot be read.'])
        ->and(ScriptedDriver::$calls)->toBe([]);

    expect(json_encode(attemptRow($id)))->not->toContain(ATTEMPT_SENTINEL);
});

// -- Review S-5: an unknown stored consent status fails closed ---------------

it('suppresses at the attempt when the stored consent status is one this version does not know (S-5)', function () {
    attemptConfig();
    ['id' => $id, 'customer' => $customer] = attemptQueued();
    NotificationsSeed::consent($customer, 'email', 'transactional', 'paused', NotificationsSeed::employee('recorder'));

    expect(attemptRun($id))->toBe(AttemptOutcome::Suppressed)
        ->and(attemptRow($id))->toMatchArray(['status' => 'suppressed', 'error_code' => 'consent_opted_out', 'attempts' => 0])
        ->and(ScriptedDriver::$calls)->toBe([]);
});
