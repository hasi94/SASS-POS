<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Support;

use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Registry\HrPermissions;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;

/**
 * Rows in a fixture tenant's HR tables, written directly (T-038 plan step 9,
 * the `FinanceSeed` shape).
 *
 * **Direct inserts, deliberately, and not this task's own handlers**: a
 * handler test seeded through another handler would be answering two
 * questions at once. Foreign keys are enforced on the fixture connection
 * ({@see AccessTenantFixture::enter()}), so a seed naming a missing target
 * fails here rather than producing a row production could not hold.
 *
 * The fixture tenant holds no department and no designation (D-26), so
 * every helper starts from an empty set.
 */
final class HrSeed
{
    public const NOW = '2026-11-10 09:00:00.000';

    public static function connection(): Connection
    {
        /** @var Connection $connection */
        $connection = DB::connection(AccessTenantFixture::connectionName());

        return $connection;
    }

    /**
     * The ten HR keys as `permissions` rows, the way the registry sync would
     * have written them. Idempotent.
     */
    public static function registerPermissions(): void
    {
        foreach (HrPermissions::declarations() as $declaration) {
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
     * An employee holding exactly these HR keys (and so none of the others).
     */
    public static function actor(string $code, string ...$keys): string
    {
        self::registerPermissions();

        return AccessSeed::actorHolding($code, array_values($keys));
    }

    /**
     * An employee holding every HR key.
     */
    public static function admin(string $code = 'hr-admin'): string
    {
        return self::actor($code, ...HrPermissions::KEYS);
    }

    /**
     * An employee holding no HR key at all.
     */
    public static function nobody(string $code = 'hr-nobody'): string
    {
        return self::actor($code);
    }

    /**
     * An employee holding every HR key except this one.
     */
    public static function allExcept(string $code, string $key): string
    {
        return self::actor($code, ...array_values(array_diff(HrPermissions::KEYS, [$key])));
    }

    /**
     * One employee per HR key, each holding that key alone.
     *
     * @return array<string, string> key to employee id
     */
    public static function perKey(): array
    {
        $actors = [];

        foreach (HrPermissions::KEYS as $key) {
            $actors[$key] = self::actor('only-'.str_replace('.', '-', $key), $key);
        }

        return $actors;
    }

    public static function branch(bool $active = true): string
    {
        return AccessSeed::branch($active);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    public static function employee(string $code, array $overrides = []): string
    {
        return AccessSeed::employee($code, $overrides);
    }

    /**
     * One department row.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function department(string $code, array $overrides = []): string
    {
        $id = (string) ($overrides['id'] ?? strtoupper((string) Str::ulid()));

        self::connection()->table('departments')->insert(array_merge([
            'id' => $id,
            'code' => $code,
            'name' => 'Department '.$code,
            'parent_id' => null,
            'manager_employee_id' => null,
            'branch_id' => null,
            'is_active' => true,
            'created_at' => self::NOW,
            'updated_at' => self::NOW,
            'deleted_at' => null,
        ], $overrides));

        return $id;
    }

    /**
     * One designation row.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function designation(string $code, array $overrides = []): string
    {
        $id = (string) ($overrides['id'] ?? strtoupper((string) Str::ulid()));

        self::connection()->table('designations')->insert(array_merge([
            'id' => $id,
            'code' => $code,
            'name' => 'Designation '.$code,
            'department_id' => null,
            'level' => 1,
            'is_active' => true,
            'created_at' => self::NOW,
            'updated_at' => self::NOW,
            'deleted_at' => null,
        ], $overrides));

        return $id;
    }

    /**
     * One profile row for an existing employee (a fresh branch unless one is
     * named).
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function profile(string $employeeId, array $overrides = []): string
    {
        self::connection()->table('employee_profiles')->insert(array_merge([
            'employee_id' => $employeeId,
            'branch_id' => self::branch(),
            'employment_type' => 'permanent',
            'joining_date' => '2024-01-01',
            'created_at' => self::NOW,
            'updated_at' => self::NOW,
        ], $overrides));

        return $employeeId;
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
     * The one audit row an operation wrote, without the three columns that
     * differ run to run (`id`, `created_at`, `ip`), with `before`, `after`
     * and `changed_fields` decoded.
     *
     * @return array<string, mixed>
     */
    public static function onlyAuditRow(): array
    {
        $rows = self::audit();

        Assert::assertCount(1, $rows, 'Exactly one audit row was expected.');

        $row = $rows[0];
        unset($row['id'], $row['created_at'], $row['ip']);

        foreach (['before', 'after', 'changed_fields'] as $json) {
            $row[$json] = $row[$json] === null ? null : json_decode((string) $row[$json], true);
        }

        return $row;
    }
}
