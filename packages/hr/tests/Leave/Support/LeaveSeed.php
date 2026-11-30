<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Support;

use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Support\HrSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;

/**
 * Rows in a fixture tenant for the leave tests, written directly (T-044 plan
 * step 9, the {@see AttendanceSeed} shape).
 *
 * **Direct inserts, deliberately**: a slice's test seeded through another slice
 * would answer two questions at once, and a refusal state (a request already
 * approved, a ledger that holds a take) is built here by fixture and not by a
 * run of the handlers that would have to be correct to reach it. Foreign keys
 * are enforced on the fixture connection, so a seed naming a missing target
 * fails here rather than producing a row production could not hold.
 *
 * Employees, branches with zones, shifts, assignments and attendance days are
 * **delegated to {@see AttendanceSeed}**, not copied. The twenty-six HR keys
 * (T-038's ten, attendance's ten and leave's six) are registered as
 * `permissions` rows the way the registry sync would have written them; the
 * nine settings are registered through the real sync, never by a copied insert.
 */
final class LeaveSeed
{
    /** The instant the fixture clock stands at: Tuesday 2026-11-10, 09:00 UTC. */
    public const NOW = AttendanceSeed::NOW;

    public static function connection(): Connection
    {
        return HrSeed::connection();
    }

    /**
     * Every key an HR holder can hold: T-038's, attendance's and leave's.
     *
     * @return list<string>
     */
    public static function allKeys(): array
    {
        return [...AttendanceSeed::allKeys(), ...LeavePermissions::KEYS];
    }

    /**
     * All twenty-six keys as `permissions` rows. Idempotent.
     */
    public static function registerPermissions(): void
    {
        AttendanceSeed::registerPermissions();

        foreach (LeavePermissions::declarations() as $declaration) {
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
     * The nine HR settings, registered through the real sync.
     */
    public static function registerSettings(): void
    {
        AttendanceSeed::registerSettings();
    }

    /**
     * An employee holding exactly these keys, company-wide or at one branch.
     *
     * @param  list<string>  $keys
     */
    public static function actor(string $code, array $keys, ?string $branchId = null): string
    {
        self::registerPermissions();

        return AccessSeed::actorHolding($code, $keys, $branchId);
    }

    /**
     * Give an existing employee these keys, company-wide or at one branch, through a role of their own.
     *
     * @param  list<string>  $keys
     */
    public static function grant(string $employeeId, array $keys, ?string $branchId = null): void
    {
        self::registerPermissions();
        AttendanceSeed::grant($employeeId, $keys, $branchId);
    }

    /**
     * An employee holding every HR key, company-wide.
     */
    public static function admin(string $code = 'lv-admin'): string
    {
        return self::actor($code, self::allKeys());
    }

    public static function nobody(string $code = 'lv-nobody'): string
    {
        return self::actor($code, []);
    }

    /**
     * An employee holding every key except these, company-wide.
     */
    public static function allExcept(string $code, string ...$keys): string
    {
        return self::actor($code, array_values(array_diff(self::allKeys(), $keys)));
    }

    /**
     * A branch (active unless asked otherwise) in a given IANA zone.
     */
    public static function branch(string $timezone = 'Asia/Colombo', bool $active = true): string
    {
        return AttendanceSeed::branch($timezone, $active);
    }

    /**
     * An employee (a fresh code unless one is named).
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function employee(string $code, array $overrides = []): string
    {
        return AttendanceSeed::employee($code, $overrides);
    }

    /**
     * Stand the injected clock still at an instant (UTC, `Y-m-d H:i:s.v`).
     */
    public static function fixClock(string $at = self::NOW): RunnerClock
    {
        return AttendanceSeed::fixClock($at);
    }

    /**
     * One leave type: a paid, balance-drawing, working-day type that allows half days, unless overridden.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function type(string $code, array $overrides = []): string
    {
        $id = (string) ($overrides['id'] ?? strtoupper((string) Str::ulid()));

        self::connection()->table('leave_types')->insert(array_merge([
            'id' => $id,
            'code' => $code,
            'name' => 'Type '.$code,
            'is_paid' => true,
            'requires_balance' => true,
            'counts_as' => 'working_day',
            'allows_half_day' => true,
            'allows_negative_balance' => false,
            'annual_entitlement' => '0.0000',
            'max_consecutive_days' => null,
            'is_active' => true,
            'created_at' => self::NOW,
            'updated_at' => self::NOW,
            'deleted_at' => null,
        ], $overrides));

        return $id;
    }

    /**
     * One leave request row, pending, two calendar days from 2026-12-07 unless overridden. No day row and no ledger
     * entry: those are separate fixtures.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function request(string $employeeId, string $typeId, string $branchId, array $overrides = []): string
    {
        $id = (string) ($overrides['id'] ?? strtoupper((string) Str::ulid()));

        self::connection()->table('leave_requests')->insert(array_merge([
            'id' => $id,
            'employee_id' => $employeeId,
            'leave_type_id' => $typeId,
            'branch_id' => $branchId,
            'period_year' => 2026,
            'from_date' => '2026-12-07',
            'to_date' => '2026-12-08',
            'days' => '2.0000',
            'is_half_day' => false,
            'half_day_period' => null,
            'reason' => null,
            'status' => 'pending',
            'requested_by' => $employeeId,
            'decided_by' => null,
            'decided_at' => null,
            'decision_note' => null,
            'cancelled_by' => null,
            'cancelled_at' => null,
            'cancel_note' => null,
            'created_at' => self::NOW,
            'updated_at' => self::NOW,
        ], $overrides));

        return $id;
    }

    /**
     * One counted date of a request.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function requestDay(string $requestId, string $employeeId, string $date, array $overrides = []): void
    {
        self::connection()->table('leave_request_days')->insert(array_merge([
            'leave_request_id' => $requestId,
            'leave_date' => $date,
            'employee_id' => $employeeId,
            'quantity' => '1.0000',
        ], $overrides));
    }

    /**
     * One ledger entry written directly, **without** the balance row: the fixture of a refusal state, or of a ledger
     * a test deliberately leaves out of step with its balance.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function entry(string $employeeId, string $typeId, string $kind, string $days, array $overrides = []): string
    {
        $id = (string) ($overrides['id'] ?? strtoupper((string) Str::ulid()));

        self::connection()->table('leave_ledger_entries')->insert(array_merge([
            'id' => $id,
            'employee_id' => $employeeId,
            'leave_type_id' => $typeId,
            'period_year' => 2026,
            'kind' => $kind,
            'days' => $days,
            'request_id' => null,
            'note' => null,
            'created_by' => $employeeId,
            'created_at' => self::NOW,
        ], $overrides));

        return $id;
    }

    /**
     * One balance row written directly.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function balance(string $employeeId, string $typeId, array $overrides = []): string
    {
        $id = (string) ($overrides['id'] ?? strtoupper((string) Str::ulid()));

        self::connection()->table('leave_balances')->insert(array_merge([
            'id' => $id,
            'employee_id' => $employeeId,
            'leave_type_id' => $typeId,
            'period_year' => 2026,
            'entitled' => '0.0000',
            'adjusted' => '0.0000',
            'taken' => '0.0000',
            'pending' => '0.0000',
            'available' => '0.0000',
            'created_at' => self::NOW,
            'updated_at' => self::NOW,
        ], $overrides));

        return $id;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function row(string $table, string $id): ?array
    {
        return HrSeed::row($table, $id);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function snapshot(string $table): array
    {
        return HrSeed::snapshot($table);
    }

    /**
     * Whether a refusal names a field, as the field it is about or among the fields of a rejected body.
     */
    public static function names(HrRefused $refused, string $field): bool
    {
        return $refused->field === $field || in_array($field, (array) ($refused->context['fields'] ?? []), true);
    }

    /**
     * The count of rows in a table.
     */
    public static function count(string $table): int
    {
        return self::connection()->table($table)->count();
    }
}
