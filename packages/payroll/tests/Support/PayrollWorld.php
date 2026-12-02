<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Support;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Contracts\Audit\RedactingAuditTrail;
use Flexipos\Payroll\Registry\PayrollPermissions;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use RuntimeException;

/**
 * The fixture tenant and the actors the slice tests share (T-048 plan step D1;
 * the `LeaveSeed` shape): one `boot()` per test, then lazy named actors.
 *
 * `definer` holds `payroll.structures.manage`, `reader` holds
 * `payroll.structures.view`, `salaryReader` and `salaryManager` hold the two salary
 * keys, `everything` holds all four and `nobody` holds none. Each is an employee
 * of the booted tenant with a role of its own.
 */
final class PayrollWorld
{
    /** @var array<string, string> */
    private static array $actors = [];

    /** @var list<string> */
    private static array $statements = [];

    /** @var list<array<int, mixed>> */
    private static array $bindings = [];

    private static int $begins = 0;

    private static bool $recording = false;

    private static ?int $attachedTo = null;

    public static function boot(): void
    {
        self::$actors = [];

        AccessTenantFixture::boot();
        AccessTenantFixture::enter('tenant-a');
        PayrollSeed::fixClock();
    }

    public static function forget(): void
    {
        self::$actors = [];

        AccessTenantFixture::forget();
    }

    public static function definer(): string
    {
        return self::actor('definer', [PayrollPermissions::STRUCTURES_MANAGE]);
    }

    public static function reader(): string
    {
        return self::actor('reader', [PayrollPermissions::STRUCTURES_VIEW]);
    }

    public static function salaryReader(): string
    {
        return self::actor('salary-reader', [PayrollPermissions::SALARIES_VIEW]);
    }

    public static function salaryManager(): string
    {
        return self::actor('salary-manager', [PayrollPermissions::SALARIES_MANAGE]);
    }

    public static function everything(): string
    {
        return self::actor('everything', PayrollPermissions::KEYS);
    }

    public static function nobody(): string
    {
        return self::actor('nobody', []);
    }

    /**
     * @param  list<string>  $keys
     */
    public static function actor(string $name, array $keys): string
    {
        return self::$actors[$name] ??= PayrollSeed::actor('w-'.$name, $keys);
    }

    /**
     * Run work and report every statement of the tenant connection and every transaction opened.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return array{result: T, statements: list<string>, bindings: list<array<int, mixed>>, begins: int}
     */
    public static function capture(callable $work): array
    {
        self::attach();
        self::$statements = [];
        self::$bindings = [];
        self::$begins = 0;
        self::$recording = true;

        try {
            $result = $work();
        } finally {
            self::$recording = false;
        }

        return ['result' => $result, 'statements' => self::$statements, 'bindings' => self::$bindings, 'begins' => self::$begins];
    }

    /**
     * The listeners are attached once to the current application's dispatcher and record only while `capture` runs.
     */
    private static function attach(): void
    {
        $events = app('events');

        if (self::$attachedTo === spl_object_id($events)) {
            return;
        }

        self::$attachedTo = spl_object_id($events);
        $connection = AccessTenantFixture::connectionName();

        $events->listen(QueryExecuted::class, static function (QueryExecuted $executed) use ($connection): void {
            if (self::$recording && $executed->connectionName === $connection) {
                self::$statements[] = $executed->sql;
                self::$bindings[] = $executed->bindings;
            }
        });
        $events->listen(TransactionBeginning::class, static function (TransactionBeginning $event) use ($connection): void {
            if (self::$recording && $event->connectionName === $connection) {
                self::$begins++;
            }
        });
    }

    /**
     * Every row of the five payroll tables and the audit table, for a row-for-row comparison.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public static function snapshot(): array
    {
        $snapshot = [];

        foreach ([...PayrollSeed::tables(), 'audit_logs'] as $table) {
            $snapshot[$table] = PayrollSeed::rows($table);
        }

        return $snapshot;
    }

    /**
     * The audit rows written for a module, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public static function auditRows(string $module = 'payroll'): array
    {
        return PayrollSeed::connection()->table('audit_logs')->where('module', $module)->orderBy('id')->get()
            ->map(static fn ($row): array => (array) $row)->all();
    }

    /**
     * Run work with an audit trail that records the row and then throws: nothing may persist.
     */
    public static function withFailingAudit(callable $work): mixed
    {
        $audit = app(AuditTrail::class);
        $redacting = app(RedactingAuditTrail::class);

        $failing = new class($audit, $redacting) implements AuditTrail, RedactingAuditTrail
        {
            public function __construct(private readonly AuditTrail $inner, private readonly RedactingAuditTrail $redacting) {}

            public function record(string $module, ?string $actorId, string $action, string $subjectType, string $subjectId, ?array $before, ?array $after, ?string $branchId = null): void
            {
                $this->inner->record($module, $actorId, $action, $subjectType, $subjectId, $before, $after, $branchId);

                throw new RuntimeException('forced failure after the change and the audit row');
            }

            public function recordRedacted(string $module, ?string $actorId, string $action, string $subjectType, string $subjectId, ?array $before, ?array $after, array $redact, ?string $branchId = null): void
            {
                $this->redacting->recordRedacted($module, $actorId, $action, $subjectType, $subjectId, $before, $after, $redact, $branchId);

                throw new RuntimeException('forced failure after the change and the audit row');
            }
        };

        app()->instance(AuditTrail::class, $failing);
        app()->instance(RedactingAuditTrail::class, $failing);

        try {
            return $work();
        } finally {
            app()->instance(AuditTrail::class, $audit);
            app()->instance(RedactingAuditTrail::class, $redacting);
        }
    }
}
