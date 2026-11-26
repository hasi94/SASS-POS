<?php

declare(strict_types=1);

namespace Flexipos\Notifications\Tests\Support;

use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Notifications\Registry\NotificationsPermissions;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;

/**
 * Rows in a fixture tenant's notification tables, written directly (T-040
 * plan section 3, the `FinanceSeed` shape).
 *
 * **Direct inserts, deliberately, and not this task's own handlers**: a
 * handler test seeded through another handler would be answering two
 * questions at once. Foreign keys are enforced on the fixture connection
 * ({@see AccessTenantFixture::enter()}).
 *
 * The fixture tenant holds no template, channel config or consent at the
 * start of a test (AC-111): every helper here adds one explicitly.
 */
final class NotificationsSeed
{
    public const NOW = '2026-11-10 09:00:00.000';

    public static function connection(): Connection
    {
        /** @var Connection $connection */
        $connection = DB::connection(AccessTenantFixture::connectionName());

        return $connection;
    }

    /**
     * The ten notification keys as `permissions` rows, the way the registry
     * sync would have written them. Idempotent.
     */
    public static function registerPermissions(): void
    {
        foreach (NotificationsPermissions::declarations() as $declaration) {
            self::connection()->table('permissions')->insertOrIgnore([
                'key' => $declaration->key,
                'module' => $declaration->module,
                'group' => $declaration->group,
                'description' => $declaration->description,
                'is_branch_scoped' => $declaration->isBranchScoped,
            ]);
        }
    }

    /**
     * An employee holding exactly these notification keys (and so none of
     * the others). Registers the keys first.
     */
    public static function actor(string $code, string ...$keys): string
    {
        self::registerPermissions();

        return strtoupper(AccessSeed::actorHolding($code, array_values($keys)));
    }

    /**
     * An employee holding every notification key.
     */
    public static function admin(string $code = 'notifications-admin'): string
    {
        return self::actor($code, ...NotificationsPermissions::KEYS);
    }

    /**
     * An employee holding no notification key at all.
     */
    public static function nobody(string $code = 'notifications-nobody'): string
    {
        return self::actor($code);
    }

    public static function ulid(): string
    {
        return strtoupper((string) Str::ulid());
    }

    /**
     * One channel config row.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function config(string $channel = 'email', string $provider = 'log', array $overrides = []): string
    {
        $id = (string) ($overrides['id'] ?? self::ulid());

        self::connection()->table('channel_configs')->insert(array_merge([
            'id' => $id,
            'created_at' => self::NOW,
            'updated_at' => self::NOW,
            'channel' => $channel,
            'provider' => $provider,
            'credentials' => null,
            'credentials_updated_at' => null,
            'settings' => null,
            'from_address' => null,
            'is_active' => false,
            'daily_limit' => null,
            'sent_today' => 0,
            'sent_today_date' => null,
        ], $overrides));

        return $id;
    }

    /**
     * One template row (a valid e-mail template unless overridden).
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function template(string $key = 'order.receipt', string $channel = 'email', string $locale = 'en', array $overrides = []): string
    {
        $id = (string) ($overrides['id'] ?? self::ulid());

        self::connection()->table('notification_templates')->insert(array_merge([
            'id' => $id,
            'created_at' => self::NOW,
            'updated_at' => self::NOW,
            'key' => $key,
            'channel' => $channel,
            'locale' => $locale,
            'subject' => in_array($channel, ['email', 'in_app'], true) ? 'Hello {{name}}' : null,
            'body' => 'Dear {{name}}, thank you.',
            'variables' => json_encode(['name' => ['type' => 'string', 'required' => true, 'max_length' => 200]]),
            'is_active' => true,
            'plugin_name' => null,
        ], $overrides));

        return $id;
    }

    /**
     * A minimal, valid customer (the customers package's own seed is not
     * reachable from here: deptrac keeps the two packages apart).
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function customer(string $name = 'Jane Doe', array $overrides = []): string
    {
        $id = (string) ($overrides['id'] ?? self::ulid());

        self::connection()->table('customers')->insert(array_merge([
            'id' => $id,
            'created_at' => self::NOW,
            'updated_at' => self::NOW,
            'deleted_at' => null,
            'created_by' => null,
            'updated_by' => null,
            'origin' => 'online',
            'terminal_id' => null,
            'device_id' => null,
            'client_seq' => null,
            'client_created_at' => null,
            'sync_status' => 'synced',
            'synced_at' => null,
            'group_id' => null,
            'code' => null,
            'name' => $name,
            'phone' => null,
            'email' => null,
            'address' => null,
            'dob' => null,
            'gender' => null,
            'tax_no' => null,
            'company_name' => null,
            'currency' => 'USD',
            'credit_allowed' => true,
            'credit_limit' => '1000.0000',
            'credit_balance' => '0.0000',
            'payment_terms_days' => null,
            'loyalty_points' => '0.0000',
            'loyalty_tier' => null,
            'opening_balance' => '0.0000',
            'status' => 'active',
            'blocked_reason' => null,
            'possible_duplicate_of' => null,
            'merged_into_id' => null,
            'first_sale_at' => null,
            'last_sale_at' => null,
            'lifetime_value' => '0.0000',
            'notes' => null,
            'client_updated_at' => null,
            'version' => 1,
        ], $overrides));

        return $id;
    }

    /**
     * One consent row.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function consent(string $customerId, string $channel, string $category, string $status, string $recordedBy, array $overrides = []): string
    {
        $id = (string) ($overrides['id'] ?? self::ulid());

        self::connection()->table('notification_consents')->insert(array_merge([
            'id' => $id,
            'created_at' => self::NOW,
            'updated_at' => self::NOW,
            'customer_id' => $customerId,
            'channel' => $channel,
            'category' => $category,
            'status' => $status,
            'source' => 'staff',
            'note' => null,
            'recorded_by' => $recordedBy,
        ], $overrides));

        return $id;
    }

    /**
     * An employee with no role (a recipient, not an actor), in any status.
     * Returns the upper-case id every handler folds to.
     */
    public static function employee(string $code, string $status = 'active'): string
    {
        return strtoupper(AccessSeed::employee($code, ['status' => $status]));
    }

    /**
     * One delivery row, written directly (a valid queued e-mail to a customer
     * unless overridden). Returns its BIGINT id.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function delivery(array $overrides = []): int
    {
        static $sequence = 0;
        $sequence++;

        $key = (string) ($overrides['idempotency_key'] ?? 'seed-'.$sequence);

        return (int) self::connection()->table('deliveries')->insertGetId(array_merge([
            'ref' => self::ulid(),
            'channel' => 'email',
            'template_key' => 'order.receipt',
            'locale' => 'en',
            'category' => 'transactional',
            'recipient_type' => 'customer',
            'recipient_id' => self::ulid(),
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
            'idempotency_key' => $key,
            'idempotency_key_hash' => hash('sha256', $key),
            'payload_hash' => str_repeat('a', 64),
            'source_event_id' => null,
            'next_attempt_at' => self::NOW,
            'last_attempt_at' => null,
            'dispatched_at' => self::NOW,
            'sent_at' => null,
            'delivered_at' => null,
            'created_at' => self::NOW,
            'updated_at' => self::NOW,
        ], $overrides));
    }

    /**
     * One in-app inbox row, written directly (unread, for the given employee,
     * unless overridden). Returns its ULID.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function notification(string $employeeId, array $overrides = []): string
    {
        $id = (string) ($overrides['id'] ?? self::ulid());

        self::connection()->table('notifications')->insert(array_merge([
            'id' => $id,
            'created_at' => self::NOW,
            'updated_at' => self::NOW,
            'recipient_employee_id' => $employeeId,
            'type' => 'order.receipt',
            'title' => 'Hello',
            'body' => 'Your order is ready.',
            'data' => null,
            'priority' => 'normal',
            'read_at' => null,
            'action_url' => null,
            'delivery_id' => null,
        ], $overrides));

        return $id;
    }

    /**
     * Every outbox row, oldest first, with the payload decoded.
     *
     * @return list<array<string, mixed>>
     */
    public static function outbox(): array
    {
        $rows = [];

        foreach (self::connection()->table('outbox_events')->orderBy('id')->get() as $row) {
            $row = (array) $row;
            $row['payload'] = $row['payload'] === null ? null : json_decode((string) $row['payload'], true);
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function row(string $table, string $id): ?array
    {
        $row = self::connection()->table($table)->where('id', $id)->first();

        return $row === null ? null : (array) $row;
    }

    /**
     * Every row of a table, keyed by id, for before-and-after comparisons.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function snapshot(string $table): array
    {
        $rows = [];

        foreach (self::connection()->table($table)->orderBy('id')->get() as $row) {
            $rows[(string) $row->id] = (array) $row;
        }

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function audit(): array
    {
        return self::connection()->table('audit_logs')->orderBy('id')->get()
            ->map(static fn (object $row): array => (array) $row)
            ->all();
    }

    /**
     * Every audit row written, without the three columns that differ run to
     * run (`id`, `created_at`, `ip`), with `before`, `after` and
     * `changed_fields` decoded: compared as whole rows.
     *
     * @return list<array<string, mixed>>
     */
    public static function auditRows(): array
    {
        $rows = [];

        foreach (self::audit() as $row) {
            unset($row['id'], $row['created_at'], $row['ip']);

            foreach (['before', 'after', 'changed_fields'] as $json) {
                $row[$json] = $row[$json] === null ? null : json_decode((string) $row[$json], true);
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * The one audit row an operation wrote.
     *
     * @return array<string, mixed>
     */
    public static function onlyAuditRow(): array
    {
        $rows = self::auditRows();

        Assert::assertCount(1, $rows, 'Exactly one audit row was expected.');

        return $rows[0];
    }
}
