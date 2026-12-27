<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Support;

use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Flexipos\Payroll\Registry\PayrollPermissions;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;

/**
 * Rows in a fixture tenant for the payroll tests, written directly (T-048 plan
 * step A3; the `LeaveSeed` shape).
 *
 * **Direct inserts, deliberately**: a slice's test seeded through another slice
 * would answer two questions at once, and a state a refusal needs (a structure
 * that is assigned, a component an override names) is built here by fixture and
 * not by a run of handlers that would have to be correct to reach it. Foreign
 * keys are enforced on the fixture connection, so a seed naming a missing target
 * fails here rather than producing a row production could not hold.
 *
 * Money values are exact decimal strings within fifteen significant digits (the
 * stand-in stores DECIMAL as a binary number; Ruling 4).
 */
final class PayrollSeed
{
    /** The instant the fixture clock stands at: Tuesday 2026-11-10, 09:00 UTC. */
    public const NOW = '2026-11-10 09:00:00.000';

    public static function connection(): Connection
    {
        return AccessSeed::connection();
    }

    /**
     * The tables this package owns, in creation order.
     *
     * @return list<string>
     */
    public static function tables(): array
    {
        return ['pay_components', 'salary_structures', 'salary_structure_components', 'employee_salary_assignments', 'employee_salary_components'];
    }

    /**
     * Stand the injected clock still at an instant (UTC, `Y-m-d H:i:s.v`).
     */
    public static function fixClock(string $at = self::NOW): RunnerClock
    {
        $clock = RunnerClock::fixedAt($at);

        app()->instance(RunnerClock::class, $clock);

        return $clock;
    }

    /**
     * The four payroll keys as `permissions` rows, the way the registry sync would have written them. Idempotent.
     */
    public static function registerPermissions(): void
    {
        foreach (PayrollPermissions::declarations() as $declaration) {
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
     * An employee holding exactly these keys, company-wide, through a role of their own (upper-case id).
     *
     * @param  list<string>  $keys
     */
    public static function actor(string $code, array $keys): string
    {
        self::registerPermissions();

        return strtoupper(AccessSeed::actorHolding($code, $keys));
    }

    /**
     * An employee (a live, active one unless overridden).
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function employee(string $code, array $overrides = []): string
    {
        return strtoupper(AccessSeed::employee($code, $overrides));
    }

    /**
     * The employee every seeded row names as its creator, made once per tenant database.
     */
    public static function creator(): string
    {
        $row = self::connection()->table('employees')->where('code', 'payroll-seed-creator')->first();

        return $row === null ? self::employee('payroll-seed-creator') : (string) $row->id;
    }

    /**
     * One pay component: a fixed taxable earning, active, unless overridden.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function component(string $code, array $overrides = []): string
    {
        $id = strtoupper((string) ($overrides['id'] ?? Str::ulid()));

        self::connection()->table('pay_components')->insert(array_merge([
            'id' => $id,
            'code' => $code,
            'name' => 'Component '.$code,
            'kind' => 'earning',
            'calculation' => 'fixed',
            'is_taxable' => true,
            'is_active' => true,
            'created_by' => self::creator(),
            'created_at' => self::NOW,
            'updated_at' => self::NOW,
            'deleted_at' => null,
        ], $overrides, ['id' => $id]));

        return $id;
    }

    /**
     * One salary structure with no lines, active, unless overridden.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function structure(string $code, array $overrides = []): string
    {
        $id = strtoupper((string) ($overrides['id'] ?? Str::ulid()));

        self::connection()->table('salary_structures')->insert(array_merge([
            'id' => $id,
            'code' => $code,
            'name' => 'Structure '.$code,
            'description' => null,
            'cloned_from_id' => null,
            'is_active' => true,
            'created_by' => self::creator(),
            'created_at' => self::NOW,
            'updated_at' => self::NOW,
            'deleted_at' => null,
        ], $overrides, ['id' => $id]));

        return $id;
    }

    /**
     * One structure line: a fixed `1000.0000` amount unless overridden (a percent line sets `amount` null).
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function line(string $structureId, string $componentId, array $overrides = []): string
    {
        $id = strtoupper((string) ($overrides['id'] ?? Str::ulid()));

        self::connection()->table('salary_structure_components')->insert(array_merge([
            'id' => $id,
            'structure_id' => $structureId,
            'component_id' => $componentId,
            'amount' => '1000.0000',
            'percent' => null,
        ], $overrides, ['id' => $id]));

        return $id;
    }

    /**
     * One assignment row: revision 1 from 2026-01-01, basic `5000.0000`, monthly, no structure, unless overridden.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function assignment(string $employeeId, array $overrides = []): string
    {
        $id = strtoupper((string) ($overrides['id'] ?? Str::ulid()));

        self::connection()->table('employee_salary_assignments')->insert(array_merge([
            'id' => $id,
            'employee_id' => $employeeId,
            'effective_from' => '2026-01-01',
            'revision' => 1,
            'salary_structure_id' => null,
            'basic_salary' => '5000.0000',
            'pay_frequency' => 'monthly',
            'reason' => null,
            'created_by' => self::creator(),
            'created_at' => self::NOW,
        ], $overrides, ['id' => $id]));

        return $id;
    }

    /**
     * One override row: revision 1 from 2026-01-01, amount `2000.0000` (a cleared row sets both value columns null).
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function override(string $employeeId, string $componentId, array $overrides = []): string
    {
        $id = strtoupper((string) ($overrides['id'] ?? Str::ulid()));

        self::connection()->table('employee_salary_components')->insert(array_merge([
            'id' => $id,
            'employee_id' => $employeeId,
            'component_id' => $componentId,
            'effective_from' => '2026-01-01',
            'revision' => 1,
            'amount' => '2000.0000',
            'percent' => null,
            'reason' => null,
            'created_by' => self::creator(),
            'created_at' => self::NOW,
        ], $overrides, ['id' => $id]));

        return $id;
    }

    public static function count(string $table): int
    {
        return self::connection()->table($table)->count();
    }

    /**
     * One row by id as a plain array; a missing row is a test error.
     *
     * @return array<string, mixed>
     */
    public static function row(string $table, string $id): array
    {
        $row = self::connection()->table($table)->where('id', $id)->first();

        if ($row === null) {
            throw new \RuntimeException('No row '.$id.' in '.$table.'.');
        }

        return (array) $row;
    }

    /**
     * Every row of a table, ordered by id, as plain arrays (for a row-for-row comparison).
     *
     * @return list<array<string, mixed>>
     */
    public static function rows(string $table): array
    {
        return self::connection()->table($table)->orderBy('id')->get()->map(static fn ($row): array => (array) $row)->all();
    }
}
