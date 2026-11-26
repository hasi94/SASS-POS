<?php

namespace Flexipos\Notifications\Tests\Schema;

use Flexipos\Kernel\Schema\Support\MigrationTree;
use Flexipos\Kernel\Schema\Support\SourceRules;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

uses(TestCase::class);

/*
|--------------------------------------------------------------------------
| The five notification tables, applied to a SQLite stand-in (T-040 plan
| step 2, the T-032 shape)
|--------------------------------------------------------------------------
|
| The schema halves of AC-12, AC-17, AC-26, AC-54, AC-56, AC-61, AC-86,
| AC-107, AC-108 and AC-117.
|
| No lengths are asserted here: SQLite reports bare types.
| `NotificationsWidthsTest` handles those statically. What the engine does
| with a signed foreign-key column, a generated marker over a case-insensitive
| comparison and a lost race is `[ENGINE]`, plan step 20, and is not claimed
| by this file. Foreign keys ARE enforced on this stand-in, so the key halves
| are real.
*/

function notifSchemaConnection(): string
{
    return 'notifications_schema_stand_in';
}

function notifSchemaApplyTenantTree(): void
{
    config()->set('database.connections.'.notifSchemaConnection(), [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
        'foreign_key_constraints' => true,
    ]);

    DB::purge(notifSchemaConnection());

    expect(Artisan::call('migrate', [
        '--database' => notifSchemaConnection(),
        '--path' => (string) config('schema.tenant_migration_path'),
        '--force' => true,
    ]))->toBe(0);
}

/**
 * @return list<string>
 */
function notifSchemaColumns(string $table): array
{
    $names = array_column(Schema::connection(notifSchemaConnection())->getColumns($table), 'name');
    sort($names);

    return $names;
}

/**
 * @return list<string>
 */
function notifSchemaNullable(string $table): array
{
    $names = array_column(
        array_filter(Schema::connection(notifSchemaConnection())->getColumns($table), static fn (array $column): bool => $column['nullable']),
        'name'
    );
    sort($names);

    return $names;
}

function notifSchemaId(string $seed): string
{
    return str_pad($seed, 26, 'x');
}

function notifSchemaNow(): string
{
    return '2026-11-20 00:00:00.000';
}

function notifSchemaInsertEmployee(string $seed): string
{
    $now = notifSchemaNow();

    DB::connection(notifSchemaConnection())->table('employees')->insert([
        'id' => notifSchemaId($seed), 'code' => 'E'.$seed, 'first_name' => 'First', 'display_name' => 'Employee '.$seed,
        'status' => 'active', 'created_at' => $now, 'updated_at' => $now,
    ]);

    return notifSchemaId($seed);
}

function notifSchemaInsertCustomer(string $seed): string
{
    $now = notifSchemaNow();

    DB::connection(notifSchemaConnection())->table('customers')->insert([
        'id' => notifSchemaId($seed), 'name' => 'Customer '.$seed, 'created_at' => $now, 'updated_at' => $now,
    ]);

    return notifSchemaId($seed);
}

function notifSchemaInsertTemplate(string $seed, string $key, string $channel = 'email', string $locale = 'en'): void
{
    $now = notifSchemaNow();

    DB::connection(notifSchemaConnection())->table('notification_templates')->insert([
        'id' => notifSchemaId($seed), 'created_at' => $now, 'updated_at' => $now,
        'key' => $key, 'channel' => $channel, 'locale' => $locale, 'body' => 'Hello', 'variables' => '[]',
    ]);
}

function notifSchemaInsertConfig(string $seed, string $channel, string $provider, bool $active = false): void
{
    $now = notifSchemaNow();

    DB::connection(notifSchemaConnection())->table('channel_configs')->insert([
        'id' => notifSchemaId($seed), 'created_at' => $now, 'updated_at' => $now,
        'channel' => $channel, 'provider' => $provider, 'is_active' => $active,
    ]);
}

/**
 * One raw `deliveries` row; returns its BIGINT id.
 */
function notifSchemaInsertDelivery(string $seed, string $key, ?string $hash = null): int
{
    $now = notifSchemaNow();

    return (int) DB::connection(notifSchemaConnection())->table('deliveries')->insertGetId([
        'ref' => notifSchemaId($seed), 'channel' => 'email', 'template_key' => 'welcome', 'locale' => 'en',
        'category' => 'transactional', 'recipient_type' => 'customer', 'recipient_id' => notifSchemaId('cust'),
        'status' => 'queued', 'idempotency_key' => $key, 'idempotency_key_hash' => $hash ?? hash('sha256', $key),
        'payload_hash' => hash('sha256', 'payload'), 'created_at' => $now, 'updated_at' => $now,
    ]);
}

function notifSchemaInsertNotification(string $seed, string $employeeId, ?int $deliveryId): void
{
    $now = notifSchemaNow();

    DB::connection(notifSchemaConnection())->table('notifications')->insert([
        'id' => notifSchemaId($seed), 'created_at' => $now, 'updated_at' => $now,
        'recipient_employee_id' => $employeeId, 'type' => 'alert', 'title' => 'Title', 'body' => 'Body',
        'delivery_id' => $deliveryId,
    ]);
}

function notifSchemaInsertConsent(string $seed, string $customerId, string $recordedBy, string $channel = 'email', string $category = 'marketing'): void
{
    $now = notifSchemaNow();

    DB::connection(notifSchemaConnection())->table('notification_consents')->insert([
        'id' => notifSchemaId($seed), 'created_at' => $now, 'updated_at' => $now,
        'customer_id' => $customerId, 'channel' => $channel, 'category' => $category, 'status' => 'opted_in',
        'source' => 'counter', 'recorded_by' => $recordedBy,
    ]);
}

/**
 * The AC-117 declaration half, read from source: what is wrong, by name. The
 * SQLite stand-in does not report signedness, so this reads the two files.
 *
 * @return list<string>
 */
function notifSchemaSignednessProblems(string $deliveriesSource, string $notificationsSource): array
{
    $deliveries = SourceRules::codeOnly($deliveriesSource);
    $notifications = SourceRules::codeOnly($notificationsSource);
    $problems = [];

    if (preg_match('/\$table\s*->\s*id\s*\(\s*\)/', $deliveries) !== 1) {
        $problems[] = 'deliveries: id is not declared with $table->id()';
    }

    if (preg_match('/->\s*(?:bigInteger|bigIncrements|increments|integer|unsignedBigInteger|unsignedInteger)\s*\(\s*[\'"]id[\'"]/', $deliveries) === 1) {
        $problems[] = 'deliveries: id is declared a second way';
    }

    if (preg_match('/->\s*unsignedBigInteger\s*\(\s*[\'"]delivery_id[\'"]\s*\)/', $notifications) !== 1) {
        $problems[] = 'notifications: delivery_id is not declared unsignedBigInteger';
    }

    if (preg_match('/->\s*(?:bigInteger|integer|unsignedInteger|foreignId)\s*\(\s*[\'"]delivery_id[\'"]/', $notifications) === 1) {
        $problems[] = 'notifications: delivery_id is declared a signed or narrower type';
    }

    if (preg_match('/->\s*nullOnDelete\s*\(\s*\)/', $notifications) !== 1) {
        $problems[] = 'notifications: the delivery_id key is not nullOnDelete()';
    }

    return $problems;
}

function notifSchemaMigration(string $name): string
{
    $path = base_path((string) config('schema.tenant_migration_path')).'/'.$name;

    expect(file_exists($path))->toBeTrue();

    return (string) file_get_contents($path);
}

it('creates the five tables with exactly the documented columns and nullability (AC-107)', function () {
    notifSchemaApplyTenantTree();

    expect(notifSchemaColumns('notification_templates'))->toBe([
        'body', 'channel', 'created_at', 'id', 'is_active', 'key', 'locale', 'plugin_name', 'subject', 'updated_at', 'variables',
    ])->and(notifSchemaNullable('notification_templates'))->toBe(['plugin_name', 'subject']);

    expect(notifSchemaColumns('channel_configs'))->toBe([
        'active_channel', 'channel', 'created_at', 'credentials', 'credentials_updated_at', 'daily_limit', 'from_address',
        'id', 'is_active', 'provider', 'sent_today', 'sent_today_date', 'settings', 'updated_at',
    ])->and(notifSchemaNullable('channel_configs'))->toBe([
        'active_channel', 'credentials', 'credentials_updated_at', 'daily_limit', 'from_address', 'sent_today_date', 'settings',
    ]);

    expect(notifSchemaColumns('deliveries'))->toBe([
        'attempts', 'body', 'category', 'channel', 'created_at', 'delivered_at', 'dispatched_at', 'error', 'error_code',
        'id', 'idempotency_key', 'idempotency_key_hash', 'in_app', 'last_attempt_at', 'locale', 'next_attempt_at',
        'payload_hash', 'provider', 'provider_ref', 'recipient', 'recipient_id', 'recipient_type', 'ref', 'sent_at',
        'source_event_id', 'status', 'subject', 'template_key', 'updated_at',
    ])->and(notifSchemaNullable('deliveries'))->toBe([
        'body', 'delivered_at', 'dispatched_at', 'error', 'error_code', 'in_app', 'last_attempt_at', 'next_attempt_at',
        'provider', 'provider_ref', 'recipient', 'sent_at', 'source_event_id', 'subject',
    ]);

    expect(notifSchemaColumns('notifications'))->toBe([
        'action_url', 'body', 'created_at', 'data', 'delivery_id', 'id', 'priority', 'read_at', 'recipient_employee_id',
        'title', 'type', 'updated_at',
    ])->and(notifSchemaNullable('notifications'))->toBe(['action_url', 'data', 'delivery_id', 'read_at']);

    expect(notifSchemaColumns('notification_consents'))->toBe([
        'category', 'channel', 'created_at', 'customer_id', 'id', 'note', 'recorded_by', 'source', 'status', 'updated_at',
    ])->and(notifSchemaNullable('notification_consents'))->toBe(['note']);
});

it('holds notification_templates unique on (key, channel, locale) and no narrower (AC-26)', function () {
    notifSchemaApplyTenantTree();

    notifSchemaInsertTemplate('t1', 'welcome');

    expect(fn () => notifSchemaInsertTemplate('t2', 'welcome'))->toThrow(QueryException::class);

    // Each element of the triple, changed alone, is a different template.
    notifSchemaInsertTemplate('t3', 'welcome', 'sms');
    notifSchemaInsertTemplate('t4', 'welcome', 'email', 'si');
    notifSchemaInsertTemplate('t5', 'goodbye');

    expect(DB::connection(notifSchemaConnection())->table('notification_templates')->count())->toBe(4);
});

it('holds channel_configs unique on (channel, provider) (AC-12)', function () {
    notifSchemaApplyTenantTree();

    notifSchemaInsertConfig('c1', 'email', 'log');

    expect(fn () => notifSchemaInsertConfig('c2', 'email', 'log'))->toThrow(QueryException::class);

    notifSchemaInsertConfig('c3', 'email', 'null');
    notifSchemaInsertConfig('c4', 'sms', 'log');

    expect(DB::connection(notifSchemaConnection())->table('channel_configs')->count())->toBe(3);
});

it('holds at most one ACTIVE config per channel through active_channel, and lets every other shape coexist (AC-17)', function () {
    notifSchemaApplyTenantTree();
    $connection = DB::connection(notifSchemaConnection());

    notifSchemaInsertConfig('a1', 'email', 'log', true);

    // A second active email refuses, whatever its provider.
    expect(fn () => notifSchemaInsertConfig('a2', 'email', 'null', true))->toThrow(QueryException::class);

    // An inactive email beside it, and an active sms beside it, both coexist.
    notifSchemaInsertConfig('a3', 'email', 'null', false);
    notifSchemaInsertConfig('a4', 'sms', 'log', true);
    notifSchemaInsertConfig('a5', 'sms', 'null', false);

    // The marker is the active holder only: the channel name, else null.
    expect($connection->table('channel_configs')->whereNotNull('active_channel')->pluck('active_channel')->sort()->values()->all())
        ->toBe(['email', 'sms'])
        ->and($connection->table('channel_configs')->whereNull('active_channel')->count())->toBe(2);

    // Deactivating the holder frees the channel for another.
    $connection->table('channel_configs')->where('id', notifSchemaId('a1'))->update(['is_active' => false]);
    $connection->table('channel_configs')->where('id', notifSchemaId('a3'))->update(['is_active' => true]);

    expect($connection->table('channel_configs')->where('channel', 'email')->where('is_active', true)->pluck('id')->all())
        ->toBe([notifSchemaId('a3')]);
});

it('holds deliveries.ref and deliveries.idempotency_key_hash unique, and tells keys that differ only in case apart (AC-54, AC-56)', function () {
    notifSchemaApplyTenantTree();

    notifSchemaInsertDelivery('d1', 'order-1');

    // The same ref, a different key.
    expect(fn () => notifSchemaInsertDelivery('d1', 'order-2'))->toThrow(QueryException::class);

    // The same key (so the same digest), a different ref.
    expect(fn () => notifSchemaInsertDelivery('d2', 'order-1'))->toThrow(QueryException::class);

    // A key that differs only in case hashes differently, so it is another key
    // on any collation: that is why the unique index is on the digest.
    notifSchemaInsertDelivery('d3', 'ORDER-1');

    expect(hash('sha256', 'order-1'))->not->toBe(hash('sha256', 'ORDER-1'))
        ->and(DB::connection(notifSchemaConnection())->table('deliveries')->count())->toBe(2);
});

it('indexes deliveries exactly as AC-108 names them, and leaves the raw idempotency_key unindexed', function () {
    notifSchemaApplyTenantTree();

    $byName = [];

    foreach (Schema::connection(notifSchemaConnection())->getIndexes('deliveries') as $index) {
        // The primary key is reported as an index too; it is not one of the six.
        if ($index['primary']) {
            continue;
        }

        $byName[$index['name']] = ['columns' => $index['columns'], 'unique' => $index['unique']];
    }

    $expected = [
        'deliveries_ref_unique' => ['columns' => ['ref'], 'unique' => true],
        'deliveries_idempotency_key_hash_unique' => ['columns' => ['idempotency_key_hash'], 'unique' => true],
        'deliveries_created_at_index' => ['columns' => ['created_at'], 'unique' => false],
        'deliveries_status_created_at_index' => ['columns' => ['status', 'created_at'], 'unique' => false],
        'deliveries_status_next_attempt_at_index' => ['columns' => ['status', 'next_attempt_at'], 'unique' => false],
        'deliveries_recipient_type_recipient_id_created_at_index' => ['columns' => ['recipient_type', 'recipient_id', 'created_at'], 'unique' => false],
    ];

    foreach ($expected as $name => $shape) {
        expect($byName)->toHaveKey($name);
        expect($byName[$name])->toBe($shape);
    }

    // No index of any kind has the raw key as a column (AC-108: the key is
    // not indexed, and the digest carries the uniqueness).
    $touchingRawKey = array_keys(array_filter($byName, static fn (array $index): bool => in_array('idempotency_key', $index['columns'], true)));

    expect($touchingRawKey)->toBe([])
        ->and(array_keys($byName))->toHaveCount(6);
});

it('holds notifications.delivery_id unique, so a delivery writes at most one in-app row, while many rows may carry none (AC-86)', function () {
    notifSchemaApplyTenantTree();

    $employee = notifSchemaInsertEmployee('emp1');
    $delivery = notifSchemaInsertDelivery('d1', 'k1');

    notifSchemaInsertNotification('n1', $employee, $delivery);

    expect(fn () => notifSchemaInsertNotification('n2', $employee, $delivery))->toThrow(QueryException::class);

    // NULLs are distinct in a unique index: any number of rows with no delivery.
    notifSchemaInsertNotification('n3', $employee, null);
    notifSchemaInsertNotification('n4', $employee, null);

    expect(DB::connection(notifSchemaConnection())->table('notifications')->count())->toBe(3);
});

it('holds notification_consents unique on (customer, channel, category) (AC-61)', function () {
    notifSchemaApplyTenantTree();

    $employee = notifSchemaInsertEmployee('emp1');
    $customer = notifSchemaInsertCustomer('cust1');
    $other = notifSchemaInsertCustomer('cust2');

    notifSchemaInsertConsent('s1', $customer, $employee);

    expect(fn () => notifSchemaInsertConsent('s2', $customer, $employee))->toThrow(QueryException::class);

    // Each element of the triple, changed alone, is another consent.
    notifSchemaInsertConsent('s3', $customer, $employee, 'sms');
    notifSchemaInsertConsent('s4', $customer, $employee, 'email', 'transactional');
    notifSchemaInsertConsent('s5', $other, $employee);

    expect(DB::connection(notifSchemaConnection())->table('notification_consents')->count())->toBe(4);
});

it('holds exactly the four documented foreign keys on the five tables', function () {
    notifSchemaApplyTenantTree();

    $keys = [];

    foreach (['channel_configs', 'deliveries', 'notification_consents', 'notification_templates', 'notifications'] as $table) {
        foreach (DB::connection(notifSchemaConnection())->select('pragma foreign_key_list("'.$table.'")') as $key) {
            $key = (array) $key;
            $keys[] = $table.'.'.$key['from'].' -> '.$key['table'].'.'.$key['to'].' ('.$key['on_delete'].')';
        }
    }

    sort($keys);

    // deliveries.recipient_id carries no key: it is polymorphic.
    expect($keys)->toBe([
        'notification_consents.customer_id -> customers.id (NO ACTION)',
        'notification_consents.recorded_by -> employees.id (NO ACTION)',
        'notifications.delivery_id -> deliveries.id (SET NULL)',
        'notifications.recipient_employee_id -> employees.id (NO ACTION)',
    ]);
});

it('sets notifications.delivery_id to null when its delivery is deleted, and keeps the in-app row (AC-117, the purge)', function () {
    notifSchemaApplyTenantTree();
    $connection = DB::connection(notifSchemaConnection());

    $employee = notifSchemaInsertEmployee('emp1');
    $delivery = notifSchemaInsertDelivery('d1', 'k1');
    $kept = notifSchemaInsertDelivery('d2', 'k2');

    notifSchemaInsertNotification('n1', $employee, $delivery);
    notifSchemaInsertNotification('n2', $employee, $kept);

    $connection->table('deliveries')->where('id', $delivery)->delete();

    expect($connection->table('notifications')->count())->toBe(2)
        ->and($connection->table('notifications')->where('id', notifSchemaId('n1'))->value('delivery_id'))->toBeNull()
        ->and((int) $connection->table('notifications')->where('id', notifSchemaId('n2'))->value('delivery_id'))->toBe($kept);
});

it('refuses to delete an employee or a customer that a notification table still names', function () {
    notifSchemaApplyTenantTree();
    $connection = DB::connection(notifSchemaConnection());

    $employee = notifSchemaInsertEmployee('emp1');
    $customer = notifSchemaInsertCustomer('cust1');

    notifSchemaInsertNotification('n1', $employee, null);
    notifSchemaInsertConsent('s1', $customer, $employee);

    expect(fn () => $connection->table('customers')->where('id', $customer)->delete())->toThrow(QueryException::class)
        ->and(fn () => $connection->table('employees')->where('id', $employee)->delete())->toThrow(QueryException::class);
});

it('declares deliveries.id with id() and notifications.delivery_id as unsignedBigInteger with nullOnDelete (AC-117, declaration half)', function () {
    expect(notifSchemaSignednessProblems(
        notifSchemaMigration('2026_11_20_004003_create_deliveries_table.php'),
        notifSchemaMigration('2026_11_20_004004_create_notifications_table.php'),
    ))->toBe([]);
});

it('red-first: a notifications file declaring bigInteger for delivery_id is reported (AC-117)', function () {
    $good = notifSchemaMigration('2026_11_20_004004_create_notifications_table.php');
    $bad = str_replace("unsignedBigInteger('delivery_id')", "bigInteger('delivery_id')", $good);

    // The fixture really differs, so the control is not a no-op.
    expect($bad)->not->toBe($good);

    expect(notifSchemaSignednessProblems(notifSchemaMigration('2026_11_20_004003_create_deliveries_table.php'), $bad))->toBe([
        'notifications: delivery_id is not declared unsignedBigInteger',
        'notifications: delivery_id is declared a signed or narrower type',
    ]);
});

it('red-first: a deliveries file declaring its id as bigInteger, and a key with no nullOnDelete, are each reported (AC-117)', function () {
    $deliveries = notifSchemaMigration('2026_11_20_004003_create_deliveries_table.php');
    $notifications = notifSchemaMigration('2026_11_20_004004_create_notifications_table.php');

    $badDeliveries = str_replace('$table->id();', "\$table->bigInteger('id');", $deliveries);
    $badNotifications = str_replace('->nullOnDelete()', '', $notifications);

    expect($badDeliveries)->not->toBe($deliveries)
        ->and($badNotifications)->not->toBe($notifications);

    expect(notifSchemaSignednessProblems($badDeliveries, $notifications))->toBe([
        'deliveries: id is not declared with $table->id()',
        'deliveries: id is declared a second way',
    ])->and(notifSchemaSignednessProblems($deliveries, $badNotifications))->toBe([
        'notifications: the delivery_id key is not nullOnDelete()',
    ]);
});

it('runs cleanly twice as a no-op, and no notification table file declares a down()', function () {
    notifSchemaApplyTenantTree();

    $before = Schema::connection(notifSchemaConnection())->getTableListing();

    expect(Artisan::call('migrate', [
        '--database' => notifSchemaConnection(),
        '--path' => (string) config('schema.tenant_migration_path'),
        '--force' => true,
    ]))->toBe(0);

    expect(Schema::connection(notifSchemaConnection())->getTableListing())->toBe($before);

    $files = glob(base_path((string) config('schema.tenant_migration_path')).'/2026_11_20_00400[1-5]_*.php');

    expect($files)->toHaveCount(5);

    foreach ($files as $file) {
        expect(file_get_contents($file))->not->toContain('function down(');
    }
});

it('reports no SourceRules violation across the five notification table migrations', function () {
    $violations = [];
    $files = glob(base_path((string) config('schema.tenant_migration_path')).'/2026_11_20_00400[1-5]_*.php');

    // Five files scanned, so an empty result is evidence and not an empty glob.
    expect($files)->toHaveCount(5);

    foreach ($files as $file) {
        $violations = array_merge($violations, SourceRules::inspect((string) file_get_contents($file), MigrationTree::Tenant));
    }

    expect($violations)->toBe([]);
});
