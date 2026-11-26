<?php

use Flexipos\Contracts\Access\AccessDecision;
use Flexipos\Contracts\Access\PermissionResolver;
use Flexipos\Contracts\Notifications\NotificationRefusal;
use Flexipos\Contracts\Notifications\NotificationRefused;
use Flexipos\Contracts\Notifications\NotificationRequest;
use Flexipos\Contracts\Notifications\NotificationSender;
use Flexipos\Customers\Features\LogCustomerCommunication\LogCustomerCommunication;
use Flexipos\Customers\Features\LogCustomerCommunication\LogCustomerCommunicationHandler;
use Flexipos\Notifications\Deliveries\DeliveryRows;
use Flexipos\Notifications\Features\ActivateChannelConfig\ActivateChannelConfig;
use Flexipos\Notifications\Features\ActivateChannelConfig\ActivateChannelConfigHandler;
use Flexipos\Notifications\Features\AttemptDelivery\AttemptDelivery;
use Flexipos\Notifications\Features\AttemptDelivery\AttemptDeliveryHandler;
use Flexipos\Notifications\Features\CreateChannelConfig\CreateChannelConfig;
use Flexipos\Notifications\Features\CreateChannelConfig\CreateChannelConfigHandler;
use Flexipos\Notifications\Features\DispatchDueDeliveries\DispatchDueDeliveries;
use Flexipos\Notifications\Features\DispatchDueDeliveries\DispatchDueDeliveriesHandler;
use Flexipos\Notifications\Features\PurgeDeliveries\PurgeDeliveries;
use Flexipos\Notifications\Features\PurgeDeliveries\PurgeDeliveriesHandler;
use Flexipos\Notifications\Features\RecordConsent\RecordConsent;
use Flexipos\Notifications\Features\RecordConsent\RecordConsentHandler;
use Flexipos\Notifications\Features\RetryDelivery\RetryDelivery;
use Flexipos\Notifications\Features\RetryDelivery\RetryDeliveryHandler;
use Flexipos\Notifications\Support\Authorize;
use Flexipos\Notifications\Tests\Support\FixtureDriverProvider;
use Flexipos\Notifications\Tests\Support\ScriptedDriver;
use Flexipos\Testing\Engine\EngineConnection;
use Flexipos\Testing\Engine\EngineDatabase;
use Flexipos\Testing\Engine\EngineOnHold;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| T-040 step 20 - the notification tables and their races, against a real
| MySQL/MariaDB connection
|--------------------------------------------------------------------------
|
| Every [ENGINE] clause here stays NOT VERIFIED while ENGINE_HOLD is set and
| gate G-1 is unmet. Only the "refuses to reach the engine" case runs under the
| hold; every other case is written, skipped with the hold reason, and never
| connects. The database is named exactly (flexipos_t8test_t040_tenant), created
| and dropped through EngineDatabase by that name, and never matched with LIKE.
|
| The races are single-process and non-blocking, the shape PricingSchemaEngineTest
| uses: session A opens a transaction and runs the real handler without
| committing, session B (a one second lock wait) calls the real handler and must
| time out on A's lock and write nothing, then A commits and B's retry is
| refused or answered from what A wrote. Each case says what it relies on: a
| unique index, a row lock, or a deadlock retry.
|
| Foreign keys are switched off on both sessions so a row needs no parent graph,
| except in the case that proves a foreign key action.
*/

function notificationsEngineTenantName(): string
{
    return 'flexipos_t8test_t040_tenant';
}

function notificationsEngineMigrate(): string
{
    $name = notificationsEngineTenantName();
    $connectionName = EngineConnection::connectionName($name);
    EngineConnection::connection($name);

    expect(Artisan::call('migrate', [
        '--database' => $connectionName,
        '--path' => (string) config('schema.tenant_migration_path'),
        '--force' => true,
    ]))->toBe(0);

    return $connectionName;
}

/**
 * One migrated database seen through two sessions, foreign keys off on both.
 *
 * @return array{first: Connection, second: Connection, firstName: string, secondName: string}
 */
function notificationsEngineSessions(): array
{
    $firstName = notificationsEngineMigrate();

    config(['database.connections.t040_second' => config('database.connections.'.$firstName)]);

    $first = DB::connection($firstName);
    $second = DB::connection('t040_second');

    foreach ([$first, $second] as $connection) {
        $connection->statement('set session foreign_key_checks = 0');
    }

    $second->statement('set session innodb_lock_wait_timeout = 1');

    return ['first' => $first, 'second' => $second, 'firstName' => $firstName, 'secondName' => 't040_second'];
}

/**
 * Run a call with the tenant connection pointed at one session, and every
 * permission granted (this file proves locks and keys, not authorization).
 *
 * @template T
 *
 * @param  callable(): T  $work
 * @return T
 */
function notificationsEngineAs(string $connectionName, callable $work): mixed
{
    $before = config('tenancy.connection');

    config(['tenancy.connection' => $connectionName]);
    app()->instance(Authorize::class, new Authorize(new class implements PermissionResolver
    {
        public function decide(string $employeeId, string $permissionKey, ?string $branchId): AccessDecision
        {
            return AccessDecision::allow();
        }
    }));

    try {
        return $work();
    } finally {
        config(['tenancy.connection' => $before]);
        app()->forgetInstance(Authorize::class);
    }
}

function notificationsEngineId(): string
{
    return Str::upper(Str::ulid());
}

/**
 * @param  array<string, mixed>  $overrides
 */
function notificationsEngineConfig(Connection $connection, string $channel, string $provider, bool $active, array $overrides = []): string
{
    $id = notificationsEngineId();

    $connection->table('channel_configs')->insert(array_merge([
        'id' => $id, 'created_at' => now(), 'updated_at' => now(),
        'channel' => $channel, 'provider' => $provider, 'is_active' => $active, 'sent_today' => 0,
    ], $overrides));

    return $id;
}

/**
 * A customer with an address, an active e-mail template and an active e-mail
 * config under `$provider`.
 *
 * @return array{customer: string, config: string}
 */
function notificationsEngineScene(Connection $connection, string $provider): array
{
    $customer = notificationsEngineId();

    $connection->table('customers')->insert([
        'id' => $customer, 'created_at' => now(), 'updated_at' => now(),
        'code' => 'eng-'.strtolower(Str::random(6)), 'name' => 'Engine customer', 'currency' => 'LKR',
        'email' => 'engine@example.test', 'version' => 1,
    ]);
    $connection->table('notification_templates')->insert([
        'id' => notificationsEngineId(), 'created_at' => now(), 'updated_at' => now(),
        'key' => 'order.receipt', 'channel' => 'email', 'locale' => 'en', 'subject' => 'Hello {{name}}',
        'body' => 'Dear {{name}}, thank you.',
        'variables' => json_encode(['name' => ['type' => 'string', 'required' => true, 'max_length' => 200]]),
        'is_active' => true,
    ]);

    return ['customer' => $customer, 'config' => notificationsEngineConfig($connection, 'email', $provider, true)];
}

function notificationsEngineRequest(string $customer, string $key): NotificationRequest
{
    return new NotificationRequest(
        'order.receipt', 'email', 'en', 'customer', $customer, 'transactional',
        ['name' => 'Jane'], $key, null, null, null, null,
    );
}

function notificationsEngineRefusal(callable $work): ?NotificationRefusal
{
    try {
        $work();
    } catch (NotificationRefused $refused) {
        return $refused->reason;
    }

    return null;
}

it('refuses to reach the engine at all while the hold is set', function () {
    expect(fn () => EngineConnection::connection(notificationsEngineTenantName()))->toThrow(EngineOnHold::class);
})->skip(fn (): bool => ! EngineConnection::onHold(), 'the ENGINE_HOLD suspension has been cleared');

it('applies the five tables, migrating twice is a no-op, and invalid JSON is refused where a column is JSON', function () {
    $db = EngineDatabase::engine();
    $db->recreate(notificationsEngineTenantName());

    try {
        $name = notificationsEngineMigrate();
        $connection = DB::connection($name);

        foreach (['notification_templates', 'channel_configs', 'deliveries', 'notifications', 'notification_consents'] as $table) {
            expect($connection->getSchemaBuilder()->hasTable($table))->toBeTrue();
        }

        $before = $connection->getSchemaBuilder()->getTableListing();
        expect(Artisan::call('migrate', ['--database' => $name, '--path' => (string) config('schema.tenant_migration_path'), '--force' => true]))->toBe(0);
        expect($connection->getSchemaBuilder()->getTableListing())->toBe($before);

        $connection->statement('set session foreign_key_checks = 0');

        expect(fn () => $connection->table('notification_templates')->insert([
            'id' => notificationsEngineId(), 'created_at' => now(), 'updated_at' => now(),
            'key' => 'bad.json', 'channel' => 'email', 'locale' => 'en', 'body' => 'x', 'variables' => '{not json', 'is_active' => true,
        ]))->toThrow(QueryException::class);
    } finally {
        $db->drop(notificationsEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD: see Flexipos\Testing\Engine\EngineOnHold');

it('AC-17: two simultaneous activations give one winner, and the generated active_channel refuses a second holder', function () {
    $db = EngineDatabase::engine();
    $db->recreate(notificationsEngineTenantName());

    try {
        $s = notificationsEngineSessions();
        $one = notificationsEngineConfig($s['first'], 'email', 'log', false);
        $two = notificationsEngineConfig($s['first'], 'email', 'null', false);
        $actor = notificationsEngineId();

        // Relies on the row lock (the locking read of the channel's holder) and, behind it,
        // the unique index on the generated active_channel column.
        $s['first']->beginTransaction();
        notificationsEngineAs($s['firstName'], fn () => app(ActivateChannelConfigHandler::class)->handle(new ActivateChannelConfig($one, $actor)));

        expect(fn () => notificationsEngineAs($s['secondName'], fn () => app(ActivateChannelConfigHandler::class)->handle(new ActivateChannelConfig($two, $actor))))
            ->toThrow(QueryException::class);

        $s['first']->commit();

        $refusal = notificationsEngineRefusal(fn () => notificationsEngineAs($s['secondName'], fn () => app(ActivateChannelConfigHandler::class)->handle(new ActivateChannelConfig($two, $actor))));

        expect($refusal)->toBe(NotificationRefusal::ChannelAlreadyActive);
        expect($s['first']->table('channel_configs')->where('channel', 'email')->where('is_active', 1)->count())->toBe(1);

        // The backstop on its own: a raw second holder is refused by the engine.
        expect(fn () => $s['first']->table('channel_configs')->where('id', $two)->update(['is_active' => 1]))->toThrow(UniqueConstraintViolationException::class);
    } finally {
        DB::purge('t040_second');
        $db->drop(notificationsEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD: see Flexipos\Testing\Engine\EngineOnHold');

it('concurrent creates of one (channel, provider) give one row and a channel_config_exists refusal', function () {
    $db = EngineDatabase::engine();
    $db->recreate(notificationsEngineTenantName());

    try {
        $s = notificationsEngineSessions();
        $actor = notificationsEngineId();
        $create = fn (string $name): mixed => notificationsEngineAs($name, fn () => app(CreateChannelConfigHandler::class)->handle(new CreateChannelConfig(['channel' => 'email', 'provider' => 'log'], $actor)));

        // Relies on unique(channel, provider): B waits on A's uncommitted index entry, times out
        // (the transaction retries once, as for a deadlock), and after A commits the pre-check
        // locking read finds the holder.
        $s['first']->beginTransaction();
        $create($s['firstName']);

        expect(fn () => $create($s['secondName']))->toThrow(QueryException::class);

        $s['first']->commit();

        expect(notificationsEngineRefusal(fn () => $create($s['secondName'])))->toBe(NotificationRefusal::ChannelConfigExists);
        expect($s['first']->table('channel_configs')->where('channel', 'email')->where('provider', 'log')->count())->toBe(1);
    } finally {
        DB::purge('t040_second');
        $db->drop(notificationsEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD: see Flexipos\Testing\Engine\EngineOnHold');

it('AC-26: welcome and a raw WELCOME are refused by the unique key on the real collation', function () {
    $db = EngineDatabase::engine();
    $db->recreate(notificationsEngineTenantName());

    try {
        $s = notificationsEngineSessions();
        $row = fn (string $key): array => [
            'id' => notificationsEngineId(), 'created_at' => now(), 'updated_at' => now(),
            'key' => $key, 'channel' => 'email', 'locale' => 'en', 'subject' => 's', 'body' => 'b', 'is_active' => true,
        ];

        // Relies on unique(key, channel, locale) alone; the input regex (stand-in) refuses upper case before the engine.
        $s['first']->table('notification_templates')->insert($row('welcome'));

        expect(fn () => $s['first']->table('notification_templates')->insert($row('WELCOME')))->toThrow(UniqueConstraintViolationException::class);
    } finally {
        $db->drop(notificationsEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD: see Flexipos\Testing\Engine\EngineOnHold');

it('AC-57: two simultaneous requests with one key give one delivery, and the other returns it', function () {
    $db = EngineDatabase::engine();
    $db->recreate(notificationsEngineTenantName());

    try {
        $s = notificationsEngineSessions();
        $scene = notificationsEngineScene($s['first'], 'log');
        $send = fn (string $name): mixed => notificationsEngineAs($name, fn () => app(NotificationSender::class)->request(notificationsEngineRequest($scene['customer'], 'engine-key-1')));

        // Relies on unique(idempotency_key_hash): B's replay read and insert wait on A's uncommitted row,
        // time out (the transaction retries once), and after A commits B's replay read finds it.
        $s['first']->beginTransaction();
        $receiptA = $send($s['firstName']);

        expect(fn () => $send($s['secondName']))->toThrow(QueryException::class);

        $s['first']->commit();

        $receiptB = $send($s['secondName']);

        expect($receiptB->replayed)->toBeTrue()
            ->and($receiptB->deliveryId)->toBe($receiptA->deliveryId)
            ->and($s['first']->table('deliveries')->count())->toBe(1);
    } finally {
        DB::purge('t040_second');
        $db->drop(notificationsEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD: see Flexipos\Testing\Engine\EngineOnHold');

it('AC-72: two workers on one delivery give one driver call', function () {
    $db = EngineDatabase::engine();
    $db->recreate(notificationsEngineTenantName());

    try {
        $s = notificationsEngineSessions();
        ScriptedDriver::reset();
        FixtureDriverProvider::declaring(app(), [ScriptedDriver::class]);

        $scene = notificationsEngineScene($s['first'], ScriptedDriver::PROVIDER);
        $deliveryId = notificationsEngineAs($s['firstName'], fn () => app(NotificationSender::class)->request(notificationsEngineRequest($scene['customer'], 'engine-key-2')))->deliveryId;
        $attempt = fn (string $name): mixed => notificationsEngineAs($name, fn () => app(AttemptDeliveryHandler::class)->handle(new AttemptDelivery($deliveryId)));

        // Relies on the delivery row lock: the attempt runs one attempt only (the driver call is inside
        // the transaction, so a deadlock retry would call it twice), B waits on A's lock and times out.
        $s['first']->beginTransaction();
        $attempt($s['firstName']);

        expect(fn () => $attempt($s['secondName']))->toThrow(QueryException::class);

        $s['first']->commit();
        $attempt($s['secondName']);

        expect(count(ScriptedDriver::$calls))->toBe(1)
            ->and($s['first']->table('deliveries')->where('id', $deliveryId)->value('status'))->toBe('sent');
    } finally {
        DB::purge('t040_second');
        $db->drop(notificationsEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD: see Flexipos\Testing\Engine\EngineOnHold');

it('two dispatchers on one due delivery requeue it once', function () {
    $db = EngineDatabase::engine();
    $db->recreate(notificationsEngineTenantName());

    try {
        $s = notificationsEngineSessions();
        $scene = notificationsEngineScene($s['first'], 'log');
        $deliveryId = notificationsEngineAs($s['firstName'], fn () => app(NotificationSender::class)->request(notificationsEngineRequest($scene['customer'], 'engine-key-3')))->deliveryId;
        $ref = (string) $s['first']->table('deliveries')->where('id', $deliveryId)->value('ref');

        // A lost event: the row is due and was never dispatched.
        $s['first']->table('deliveries')->where('id', $deliveryId)->update(['dispatched_at' => null]);

        $dispatch = fn (string $name): int => notificationsEngineAs($name, fn () => app(DispatchDueDeliveriesHandler::class)->handle(new DispatchDueDeliveries)->requeued);

        // Relies on the per-row lock and the re-test of the due condition under it: B waits on A's row,
        // times out, and once A commits the row is no longer due (dispatched_at is now later than next_attempt_at).
        $s['first']->beginTransaction();

        expect($dispatch($s['firstName']))->toBe(1);
        expect(fn () => $dispatch($s['secondName']))->toThrow(QueryException::class);

        $s['first']->commit();

        expect($dispatch($s['secondName']))->toBe(0)
            ->and($s['first']->table('outbox_events')->where('aggregate_id', $ref)->count())->toBe(2);
    } finally {
        DB::purge('t040_second');
        $db->drop(notificationsEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD: see Flexipos\Testing\Engine\EngineOnHold');

it('a retry and a dispatcher run on one failed delivery write one event between them', function () {
    $db = EngineDatabase::engine();
    $db->recreate(notificationsEngineTenantName());

    try {
        $s = notificationsEngineSessions();
        $scene = notificationsEngineScene($s['first'], 'log');
        $deliveryId = notificationsEngineAs($s['firstName'], fn () => app(NotificationSender::class)->request(notificationsEngineRequest($scene['customer'], 'engine-key-4')))->deliveryId;
        $ref = (string) $s['first']->table('deliveries')->where('id', $deliveryId)->value('ref');

        $s['first']->table('deliveries')->where('id', $deliveryId)->update(['status' => 'failed', 'attempts' => 1, 'error_code' => 'provider_rejected']);
        $actor = notificationsEngineId();

        // Relies on the delivery row lock. The retry sets next_attempt_at and dispatched_at from one value,
        // so after A commits the dispatcher's clauses are all false and B requeues nothing.
        $s['first']->beginTransaction();
        notificationsEngineAs($s['firstName'], fn () => app(RetryDeliveryHandler::class)->handle(new RetryDelivery($deliveryId, $actor)));

        expect(fn () => notificationsEngineAs($s['secondName'], fn () => app(DispatchDueDeliveriesHandler::class)->handle(new DispatchDueDeliveries)))
            ->toThrow(QueryException::class);

        $s['first']->commit();

        $requeued = notificationsEngineAs($s['secondName'], fn () => app(DispatchDueDeliveriesHandler::class)->handle(new DispatchDueDeliveries)->requeued);

        expect($requeued)->toBe(0)
            ->and($s['first']->table('outbox_events')->where('aggregate_id', $ref)->count())->toBe(2);
    } finally {
        DB::purge('t040_second');
        $db->drop(notificationsEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD: see Flexipos\Testing\Engine\EngineOnHold');

it('concurrent consent recordings for one (customer, channel, category) leave one row, the later write winning', function () {
    $db = EngineDatabase::engine();
    $db->recreate(notificationsEngineTenantName());

    try {
        $s = notificationsEngineSessions();
        $scene = notificationsEngineScene($s['first'], 'log');
        $actor = notificationsEngineId();
        $record = fn (string $name, string $status): mixed => notificationsEngineAs($name, fn () => app(RecordConsentHandler::class)->handle(
            new RecordConsent($scene['customer'], ['channel' => 'email', 'category' => 'marketing', 'status' => $status, 'source' => 'staff'], $actor),
        ));

        // Relies on unique(customer_id, channel, category): the locking read of an absent row takes only a
        // gap lock, so the insert is the arbiter, and the loser re-reads the holder and updates it.
        $s['first']->beginTransaction();
        $record($s['firstName'], 'opted_in');

        expect(fn () => $record($s['secondName'], 'opted_out'))->toThrow(QueryException::class);

        $s['first']->commit();
        $record($s['secondName'], 'opted_out');

        expect($s['first']->table('notification_consents')->where('customer_id', $scene['customer'])->count())->toBe(1)
            ->and($s['first']->table('notification_consents')->where('customer_id', $scene['customer'])->value('status'))->toBe('opted_out');
    } finally {
        DB::purge('t040_second');
        $db->drop(notificationsEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD: see Flexipos\Testing\Engine\EngineOnHold');

it('AC-117: deleting a delivery nulls the in-app row, and a signed delivery_id against deliveries.id is refused', function () {
    $db = EngineDatabase::engine();
    $db->recreate(notificationsEngineTenantName());

    try {
        $name = notificationsEngineMigrate();
        $connection = DB::connection($name);

        $connection->statement('set session foreign_key_checks = 0');
        $connection->table('deliveries')->insert([
            'id' => 9001, 'ref' => notificationsEngineId(), 'channel' => 'in_app', 'template_key' => 'order.receipt', 'locale' => 'en',
            'category' => 'system', 'recipient_type' => 'employee', 'recipient_id' => notificationsEngineId(), 'status' => 'delivered',
            'idempotency_key' => 'engine-key-5', 'idempotency_key_hash' => str_repeat('a', 64), 'payload_hash' => str_repeat('b', 64),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $connection->table('notifications')->insert([
            'id' => notificationsEngineId(), 'created_at' => now(), 'updated_at' => now(), 'recipient_employee_id' => notificationsEngineId(),
            'type' => 'order.receipt', 'title' => 't', 'body' => 'b', 'delivery_id' => 9001,
        ]);
        $connection->statement('set session foreign_key_checks = 1');

        // Relies on the engine's ON DELETE SET NULL action, which runs only with foreign key checks on.
        $connection->table('deliveries')->where('id', 9001)->delete();

        expect($connection->table('notifications')->value('delivery_id'))->toBeNull();

        expect(fn () => $connection->statement(
            'create table scratch_signed (delivery_id bigint null, foreign key (delivery_id) references deliveries (id))',
        ))->toThrow(QueryException::class);
    } finally {
        $db->drop(notificationsEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD: see Flexipos\Testing\Engine\EngineOnHold');

it('T-040b B5, B7: customer_communications.delivery_id has a key to deliveries.id, and deleting the delivery nulls the reference and keeps the communication', function () {
    $db = EngineDatabase::engine();
    $db->recreate(notificationsEngineTenantName());

    try {
        $name = notificationsEngineMigrate();
        $connection = DB::connection($name);
        $customer = notificationsEngineId();

        $connection->statement('set session foreign_key_checks = 0');
        $connection->table('customers')->insert([
            'id' => $customer, 'created_at' => now(), 'updated_at' => now(),
            'code' => 'eng-'.strtolower(Str::random(6)), 'name' => 'Engine customer', 'currency' => 'LKR', 'version' => 1,
        ]);
        $connection->table('deliveries')->insert([
            'id' => 9101, 'ref' => notificationsEngineId(), 'channel' => 'email', 'template_key' => 'order.receipt', 'locale' => 'en',
            'category' => 'transactional', 'recipient_type' => 'customer', 'recipient_id' => $customer, 'status' => 'sent',
            'idempotency_key' => 'engine-key-6', 'idempotency_key_hash' => str_repeat('c', 64), 'payload_hash' => str_repeat('d', 64),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $connection->table('customer_communications')->insert([
            'id' => notificationsEngineId(), 'created_at' => now(), 'updated_at' => now(), 'customer_id' => $customer,
            'channel' => 'email', 'direction' => 'out', 'occurred_at' => now(), 'delivery_id' => 9101,
        ]);
        $connection->statement('set session foreign_key_checks = 1');

        // Relies on the engine's ON DELETE SET NULL action (004007), which runs only with foreign key checks on.
        $connection->table('deliveries')->where('id', 9101)->delete();

        expect($connection->table('customer_communications')->count())->toBe(1)
            ->and($connection->table('customer_communications')->value('delivery_id'))->toBeNull();

        // A reference to a delivery that does not exist is refused by the key.
        expect(fn () => $connection->table('customer_communications')->insert([
            'id' => notificationsEngineId(), 'created_at' => now(), 'updated_at' => now(), 'customer_id' => $customer,
            'channel' => 'email', 'direction' => 'out', 'occurred_at' => now(), 'delivery_id' => 987654,
        ]))->toThrow(QueryException::class);
    } finally {
        $db->drop(notificationsEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD: see Flexipos\Testing\Engine\EngineOnHold');

it('T-040b W-1: the purge selects walk the (status, created_at) index in order, and lock only the entries they return', function () {
    $db = EngineDatabase::engine();
    $db->recreate(notificationsEngineTenantName());

    try {
        $s = notificationsEngineSessions();
        $row = static fn (int $id, string $status, string $createdAt): array => [
            'id' => $id, 'ref' => notificationsEngineId(), 'channel' => 'email', 'template_key' => 'order.receipt', 'locale' => 'en',
            'category' => 'transactional', 'recipient_type' => 'customer', 'recipient_id' => notificationsEngineId(), 'status' => $status,
            'idempotency_key' => 'engine-w1-'.$id, 'idempotency_key_hash' => str_pad((string) $id, 64, '0'), 'payload_hash' => str_repeat('a', 64),
            'created_at' => $createdAt, 'updated_at' => $createdAt,
        ];

        // Lowest id: not a candidate (another status), old. A primary-key scan would reach and lock it first.
        $s['first']->table('deliveries')->insert($row(9201, 'delivered', now()->subDays(500)->format('Y-m-d H:i:s.v')));
        // Three stale queued rows whose age grows as the id grows: a limit of two takes 9204 and 9203.
        $s['first']->table('deliveries')->insert($row(9202, 'queued', now()->subDays(300)->format('Y-m-d H:i:s.v')));
        $s['first']->table('deliveries')->insert($row(9203, 'queued', now()->subDays(400)->format('Y-m-d H:i:s.v')));
        $s['first']->table('deliveries')->insert($row(9204, 'queued', now()->subDays(450)->format('Y-m-d H:i:s.v')));
        // Fresh queued row: past the cutoff, outside the range.
        $s['first']->table('deliveries')->insert($row(9205, 'queued', now()->format('Y-m-d H:i:s.v')));

        $cutoff = now()->subDays(90)->format('Y-m-d H:i:s.v');
        $s['first']->enableQueryLog();
        $s['first']->beginTransaction();

        // Relies on the engine's record locks under REPEATABLE READ (not verified on an engine here).
        $found = notificationsEngineAs($s['firstName'], fn () => app(DeliveryRows::class)->expirableForUpdate($cutoff, 2));
        $locking = collect($s['first']->getQueryLog())->first(static fn (array $q): bool => str_contains($q['query'], 'for update'));

        expect(array_map(static fn (object $r): int => (int) $r->id, $found))->toBe([9204, 9203]);

        // The plan: the (status, created_at) index, and no sort on top of it.
        $plan = $s['first']->select('explain '.$locking['query'], $locking['bindings'])[0];
        expect($plan->key)->toBe('deliveries_status_created_at_index')
            ->and((string) ($plan->Extra ?? ''))->not->toContain('filesort');

        // The footprint: the two returned entries are locked (control) and nothing else is.
        $touch = static fn (int $id) => fn () => $s['second']->table('deliveries')->where('id', $id)->update(['attempts' => 1]);
        expect($touch(9204))->toThrow(QueryException::class)
            ->and($touch(9203))->toThrow(QueryException::class);

        foreach ([9201, 9202, 9205] as $untouched) {
            expect($touch($untouched)())->toBe(1);
        }

        $s['first']->rollBack();

        // The delete phase, the same footprint: one status's index range, ids only.
        $s['first']->table('deliveries')->where('id', 9201)->update(['created_at' => now()->subDays(600)->format('Y-m-d H:i:s.v')]);
        $s['first']->table('deliveries')->where('id', 9202)->update(['status' => 'failed']);
        $s['first']->beginTransaction();
        $ids = notificationsEngineAs($s['firstName'], fn () => app(DeliveryRows::class)->purgeableIdsForUpdate($cutoff, now()->format('Y-m-d H:i:s.v'), 1));

        expect($ids)->toBe([9201])
            ->and($touch(9201))->toThrow(QueryException::class)
            ->and($touch(9202)())->toBe(1)
            ->and($touch(9203)())->toBe(1);

        $s['first']->rollBack();
    } finally {
        DB::purge('t040_second');
        $db->drop(notificationsEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD: see Flexipos\Testing\Engine\EngineOnHold');

it('T-040b B9: a purge waits behind the shared lock LogCustomerCommunication holds on the delivery, then clears the reference and keeps the communication', function () {
    $db = EngineDatabase::engine();
    $db->recreate(notificationsEngineTenantName());

    try {
        $s = notificationsEngineSessions();
        $customer = notificationsEngineId();

        $s['first']->table('customers')->insert([
            'id' => $customer, 'created_at' => now(), 'updated_at' => now(),
            'code' => 'eng-'.strtolower(Str::random(6)), 'name' => 'Engine customer', 'currency' => 'LKR', 'version' => 1,
        ]);
        $s['first']->table('deliveries')->insert([
            'id' => 9102, 'ref' => notificationsEngineId(), 'channel' => 'email', 'template_key' => 'order.receipt', 'locale' => 'en',
            'category' => 'transactional', 'recipient_type' => 'customer', 'recipient_id' => $customer, 'status' => 'sent',
            'idempotency_key' => 'engine-key-7', 'idempotency_key_hash' => str_repeat('e', 64), 'payload_hash' => str_repeat('f', 64),
            'created_at' => now()->subDays(400), 'updated_at' => now()->subDays(400),
        ]);

        // Relies on the shared lock DeliveryRows::forShare takes (LOCK IN SHARE MODE): the purge's delete needs
        // an exclusive lock on the row, so B times out on A's lock and deletes nothing, then A commits and B's
        // retry deletes the delivery and the key's SET NULL clears the new communication's reference.
        $s['first']->beginTransaction();
        notificationsEngineAs($s['firstName'], fn () => app(LogCustomerCommunicationHandler::class)->handle(new LogCustomerCommunication(
            ['customer_id' => $customer, 'channel' => 'email', 'direction' => 'out', 'delivery_id' => 9102],
            null,
        )));

        expect(fn () => notificationsEngineAs($s['secondName'], fn () => app(PurgeDeliveriesHandler::class)->handle(new PurgeDeliveries)))
            ->toThrow(QueryException::class);

        expect($s['first']->table('deliveries')->where('id', 9102)->count())->toBe(1);

        $s['first']->commit();

        $deleted = notificationsEngineAs($s['secondName'], fn () => app(PurgeDeliveriesHandler::class)->handle(new PurgeDeliveries)->deleted);

        expect($deleted)->toBe(1)
            ->and($s['first']->table('deliveries')->where('id', 9102)->count())->toBe(0)
            ->and($s['first']->table('customer_communications')->count())->toBe(1)
            ->and($s['first']->table('customer_communications')->value('delivery_id'))->toBeNull();
    } finally {
        DB::purge('t040_second');
        $db->drop(notificationsEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD: see Flexipos\Testing\Engine\EngineOnHold');
