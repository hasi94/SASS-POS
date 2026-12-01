<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Support;

use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Contracts\Organization\SettingsRegistrySync;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\Attendance\Rules\WallClock;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Tests\Support\HrSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use PHPUnit\Framework\Assert;

/**
 * Rows in a fixture tenant for the attendance tests, written directly (T-041
 * plan step 10, the {@see HrSeed} shape).
 *
 * **Direct inserts, deliberately**: a slice's test seeded through another
 * slice would answer two questions at once. Foreign keys are enforced on the
 * fixture connection, so a seed naming a missing target fails here rather than
 * producing a row production could not hold.
 *
 * The twenty HR keys (T-038's ten and attendance's ten) are registered as
 * `permissions` rows the way the registry sync would have written them; the
 * eight attendance settings are registered through the real
 * {@see SettingsRegistrySync}, never by a copied insert.
 */
final class AttendanceSeed
{
    /** The instant the fixture clock stands at: Tuesday 2026-11-10, 09:00 UTC. */
    public const NOW = '2026-11-10 09:00:00.000';

    public static function connection(): Connection
    {
        return HrSeed::connection();
    }

    /**
     * Every key an HR holder can hold: T-038's and attendance's.
     *
     * @return list<string>
     */
    public static function allKeys(): array
    {
        return [...HrPermissions::KEYS, ...AttendancePermissions::KEYS];
    }

    /**
     * All twenty keys as `permissions` rows. Idempotent.
     */
    public static function registerPermissions(): void
    {
        HrSeed::registerPermissions();

        foreach (AttendancePermissions::declarations() as $declaration) {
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
     * The eight attendance settings, registered through the real sync.
     */
    public static function registerSettings(): void
    {
        Assert::assertSame([], app(SettingsRegistrySync::class)->sync(), 'The settings registry sync refused a key.');
    }

    /**
     * An ISO 8601 UTC instant as the epoch milliseconds the pure core works in.
     */
    public static function ms(string $iso): int
    {
        $instant = WallClock::parseUtc($iso);

        Assert::assertNotNull($instant, "The instant [{$iso}] is not an ISO 8601 UTC instant.");

        return (int) $instant;
    }

    /**
     * A setting override written directly (the write path's own validation is not what is under test),
     * at company or branch level. The key must be registered first.
     *
     * @param  'company'|'branch'  $scopeType
     */
    public static function setting(string $scopeType, ?string $scopeId, string $key, mixed $value): string
    {
        $id = strtoupper((string) Str::ulid());

        self::connection()->table('settings')->insert([
            'id' => $id, 'scope_type' => $scopeType, 'scope_id' => $scopeId, 'key' => $key,
            'value' => json_encode($value), 'updated_by' => null, 'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);

        return $id;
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

        $role = AccessSeed::role('grant_'.strtolower($employeeId).'_'.uniqid(), $keys);

        if ($branchId !== null) {
            self::connection()->table('employee_branches')->insertOrIgnore([
                'employee_id' => $employeeId, 'branch_id' => $branchId, 'is_default' => false, 'created_at' => self::NOW, 'updated_at' => self::NOW,
            ]);
        }

        AccessSeed::assign($employeeId, $role, $branchId);
    }

    /**
     * An employee holding every attendance and HR key, company-wide.
     */
    public static function admin(string $code = 'att-admin'): string
    {
        return self::actor($code, self::allKeys());
    }

    public static function nobody(string $code = 'att-nobody'): string
    {
        return self::actor($code, []);
    }

    /**
     * An employee holding every key except this one, company-wide.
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
        $id = AccessSeed::branch($active);

        self::connection()->table('branches')->where('id', $id)->update(['timezone' => $timezone]);

        return $id;
    }

    /**
     * An employee (a fresh code unless one is named).
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function employee(string $code, array $overrides = []): string
    {
        return AccessSeed::employee($code, $overrides);
    }

    /**
     * A terminal at a branch, `active` unless asked otherwise, with the location it needs.
     */
    public static function terminal(string $branchId, string $status = 'active'): string
    {
        static $counter = 0;

        $counter++;

        $location = (string) Str::ulid();
        $terminal = (string) Str::ulid();

        self::connection()->table('locations')->insert([
            'id' => $location, 'branch_id' => $branchId, 'code' => 'ATL'.$counter, 'name' => 'Location '.$counter,
            'type' => 'branch_store', 'allow_negative_stock' => false, 'is_sellable_from' => true,
            'is_purchasable_to' => true, 'is_active' => true, 'sort_order' => 0,
            'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);

        self::connection()->table('terminals')->insert([
            'id' => $terminal, 'branch_id' => $branchId, 'location_id' => $location, 'code' => 'T'.$counter,
            'name' => 'Terminal '.$counter, 'status' => $status, 'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);

        // The terminal authority also asks for an active credential: a revoked terminal's credential is revoked.
        self::connection()->table('terminal_credentials')->insert([
            'terminal_id' => $terminal, 'device_fingerprint' => null, 'status' => $status === 'revoked' ? 'revoked' : 'active',
            'activated_at' => self::NOW, 'activated_by' => null, 'revoked_at' => $status === 'revoked' ? self::NOW : null, 'revoked_by' => null,
        ]);

        return $terminal;
    }

    /**
     * Stand the injected clock still at an instant (UTC, `Y-m-d H:i:s.v`); the handlers
     * resolve it from the container on every call.
     */
    public static function fixClock(string $at = self::NOW): RunnerClock
    {
        $clock = RunnerClock::fixedAt($at);

        app()->instance(RunnerClock::class, $clock);

        return $clock;
    }

    /**
     * A valid `CreateShift` body: 09:00 to 17:00, a 30-minute break, 5 minutes' grace, half and full day at 4 and 8 hours.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function shiftBody(array $overrides = []): array
    {
        return array_merge([
            'code' => 'day-1',
            'name' => 'Day shift',
            'start_time' => '09:00',
            'end_time' => '17:00',
            'break_minutes' => 30,
            'grace_minutes' => 5,
            'half_day_hours' => 4,
            'full_day_hours' => 8,
        ], $overrides);
    }

    /**
     * One shift row, `09:00` to `17:00` with a one-hour break unless overridden.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function shift(string $code, array $overrides = []): string
    {
        $id = (string) ($overrides['id'] ?? strtoupper((string) Str::ulid()));

        self::connection()->table('shifts')->insert(array_merge([
            'id' => $id,
            'code' => $code,
            'name' => 'Shift '.$code,
            'start_time' => '09:00:00',
            'end_time' => '17:00:00',
            'crosses_midnight' => false,
            'break_minutes' => 60,
            'grace_minutes' => 10,
            'half_day_hours' => '4.0000',
            'full_day_hours' => '8.0000',
            'overtime_after_minutes' => 480,
            'branch_id' => null,
            'is_active' => true,
            'created_at' => self::NOW,
            'updated_at' => self::NOW,
            'deleted_at' => null,
        ], $overrides));

        return $id;
    }

    /**
     * One shift assignment row: all seven weekdays, open-ended, from 2026-01-01, unless overridden.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function assignment(string $employeeId, string $shiftId, array $overrides = []): string
    {
        $id = (string) ($overrides['id'] ?? strtoupper((string) Str::ulid()));

        if (isset($overrides['weekdays']) && is_array($overrides['weekdays'])) {
            $overrides['weekdays'] = json_encode($overrides['weekdays']);
        }

        self::connection()->table('shift_assignments')->insert(array_merge([
            'id' => $id,
            'employee_id' => $employeeId,
            'shift_id' => $shiftId,
            'effective_from' => '2026-01-01',
            'effective_to' => null,
            'weekdays' => json_encode([1, 2, 3, 4, 5, 6, 7]),
            'branch_id' => null,
            'created_at' => self::NOW,
            'updated_at' => self::NOW,
        ], $overrides));

        return $id;
    }

    /**
     * One punch row, written directly: a web punch by the server clock unless overridden.
     *
     * @param  string  $at  the instant as an ISO 8601 UTC string with a `Z`
     * @param  array<string, mixed>  $overrides
     */
    public static function punch(string $employeeId, string $branchId, string $type, string $at, string $businessDate, array $overrides = []): string
    {
        $instant = WallClock::parseUtc($at);

        Assert::assertNotNull($instant, "The instant [{$at}] is not an ISO 8601 UTC instant.");

        $id = (string) ($overrides['id'] ?? strtoupper((string) Str::ulid()));

        self::connection()->table('attendance_records')->insert(array_merge([
            'id' => $id,
            'employee_id' => $employeeId,
            'branch_id' => $branchId,
            'type' => $type,
            'punched_at' => WallClock::formatStorage((int) $instant),
            'business_date' => $businessDate,
            'source' => 'web',
            'terminal_id' => null,
            'time_source' => 'server',
            'is_manual' => false,
            'entered_by' => null,
            'note' => null,
            'created_at' => self::NOW,
        ], $overrides));

        return $id;
    }

    /**
     * A valid run of punches for one session: a clock-in, then break starts and ends alternating,
     * one a minute apart from an instant. After an odd count the employee is on a break, after an
     * even count at work.
     *
     * @return list<string> the ids, in order
     */
    public static function punchRun(string $employeeId, string $branchId, string $businessDate, string $startIso, int $count): array
    {
        $start = self::ms($startIso);
        $ids = [];

        for ($i = 0; $i < $count; $i++) {
            $type = $i === 0 ? 'clock_in' : ($i % 2 === 1 ? 'break_start' : 'break_end');
            $ids[] = self::punch($employeeId, $branchId, $type, WallClock::formatIso($start + $i * 60_000), $businessDate);
        }

        return $ids;
    }

    /**
     * One pending correction row, written directly (a void row needs one to point at).
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function correction(string $employeeId, string $branchId, string $requestedBy, string $businessDate, array $overrides = []): string
    {
        $id = (string) ($overrides['id'] ?? strtoupper((string) Str::ulid()));

        if (isset($overrides['changes']) && is_array($overrides['changes'])) {
            $overrides['changes'] = json_encode($overrides['changes']);
        }

        self::connection()->table('attendance_corrections')->insert(array_merge([
            'id' => $id,
            'employee_id' => $employeeId,
            'branch_id' => $branchId,
            'business_date' => $businessDate,
            'reason' => 'A fixture correction.',
            'changes' => json_encode([]),
            'status' => 'pending',
            'requested_by' => $requestedBy,
            'requested_at' => self::NOW,
            'decided_by' => null,
            'decided_at' => null,
            'decision_note' => null,
            'created_at' => self::NOW,
            'updated_at' => self::NOW,
        ], $overrides));

        return $id;
    }

    /**
     * A void row cancelling one punch.
     */
    public static function void(string $recordId, string $correctionId, string $voidedBy): void
    {
        self::connection()->table('attendance_record_voids')->insert([
            'record_id' => $recordId,
            'correction_id' => $correctionId,
            'voided_by' => $voidedBy,
            'voided_at' => self::NOW,
        ]);
    }

    /**
     * One overtime record, written directly: pending, 90 minutes at 1.5 unless overridden.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function overtime(string $employeeId, string $businessDate, string $dayId, string $branchId, array $overrides = []): string
    {
        $id = (string) ($overrides['id'] ?? strtoupper((string) Str::ulid()));

        self::connection()->table('overtime_records')->insert(array_merge([
            'id' => $id,
            'employee_id' => $employeeId,
            'business_date' => $businessDate,
            'attendance_day_id' => $dayId,
            'branch_id' => $branchId,
            'minutes' => 90,
            'rate_multiplier' => '1.5000',
            'type' => 'normal',
            'status' => 'pending',
            'approved_by' => null,
            'approved_at' => null,
            'rejected_by' => null,
            'rejected_at' => null,
            'decision_note' => null,
            'note' => null,
            'created_at' => self::NOW,
            'updated_at' => self::NOW,
        ], $overrides));

        return $id;
    }

    /**
     * One attendance day row (a derived row, written directly as a fixture). **Insert only**: a second seed on the
     * same (employee, date) fails at the unique key, so a fixture that names a date twice is found, not absorbed.
     * To change a row a decision already wrote, use {@see self::dayUpdate()}.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function day(string $employeeId, string $businessDate, array $overrides = []): string
    {
        $id = (string) ($overrides['id'] ?? strtoupper((string) Str::ulid()));

        self::connection()->table('attendance_days')->insert(array_merge([
            'id' => $id,
            'employee_id' => $employeeId,
            'business_date' => $businessDate,
            'shift_id' => null,
            'first_in' => null,
            'last_out' => null,
            'worked_minutes' => 0,
            'break_minutes' => 0,
            'late_minutes' => 0,
            'early_leave_minutes' => 0,
            'overtime_minutes' => 0,
            'status' => 'absent',
            'needs_review' => false,
            'review_reason' => null,
            'is_locked' => false,
            'locked_at' => null,
            'locked_ref' => null,
            'recalculated_at' => self::NOW,
        ], $overrides));

        return $id;
    }

    /**
     * Change the day row that already exists for an (employee, date), and nothing else of it: the way a fixture edits
     * or locks "the day an approval wrote" (T-045), where {@see self::day()} would fail at the unique key. It asserts
     * the row is there, so a date no decision wrote is found, not silently inserted. Returns the row's id.
     *
     * @param  array<string, mixed>  $overrides  the columns to change; never `id`, `employee_id` or `business_date`
     */
    public static function dayUpdate(string $employeeId, string $businessDate, array $overrides): string
    {
        Assert::assertNotSame([], $overrides, 'dayUpdate changes something; name the columns.');
        Assert::assertSame([], array_intersect(['id', 'employee_id', 'business_date'], array_keys($overrides)), 'dayUpdate never moves a row: id, employee_id and business_date are its key.');

        $present = self::connection()->table('attendance_days')->where('employee_id', $employeeId)->where('business_date', $businessDate)->first();

        Assert::assertNotNull($present, "dayUpdate found no day row for [{$employeeId}] on [{$businessDate}].");

        self::connection()->table('attendance_days')->where('id', $present->id)->update($overrides);

        return (string) $present->id;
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
     * The count of rows in a table.
     */
    public static function count(string $table): int
    {
        return self::connection()->table($table)->count();
    }
}
