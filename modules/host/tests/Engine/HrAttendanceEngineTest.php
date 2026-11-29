<?php

use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Contracts\Access\EmployeeStandings;
use Flexipos\Hr\Attendance\Rows\AssignmentRows;
use Flexipos\Hr\Attendance\Rows\DayRows;
use Flexipos\Hr\Attendance\Rows\PunchRows;
use Flexipos\Hr\Attendance\Rules\AssignmentRules;
use Flexipos\Hr\Attendance\Rules\AssignmentSpan;
use Flexipos\Hr\Attendance\Rules\Punch;
use Flexipos\Hr\Attendance\Rules\PunchSequence;
use Flexipos\Hr\Attendance\Support\PunchType;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Testing\Engine\EngineConnection;
use Flexipos\Testing\Engine\EngineDatabase;
use Flexipos\Testing\Engine\EngineOnHold;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| T-041 step 22 - the seven attendance tables and their concurrency guards,
| against a real MySQL/MariaDB connection. EVERY [ENGINE] CLAUSE BELOW IS NOT
| VERIFIED while ENGINE_HOLD is set and gate G-1 is unmet: only the first case
| runs, and it proves the hold. The code to verify the rest is written and
| ready, in the shape HrSchemaEngineTest already carries.
|
| NO ATTENDANCE GUARD RELIES ON A GAP LOCK (FP-468). "No open session exists" is
| a read over a range of the employee's punches that may be empty, and an
| InnoDB locking read over an empty range takes only gap locks, which do not
| exclude a second transaction taking the same gap (T-038 review W-4). So the
| guard is the one row that always exists: every attendance write opens by
| locking the subject employee's `employees` row exclusively (and the actor's, in
| ascending id order), and every other attendance read inside the transaction is
| a locking read made under it. The cases below therefore all have one shape:
| session B takes that row lock first, does the first half of its work
| WITHOUT committing, and session A runs the same first statement the real
| handler runs (`EmployeeStandings::lockStandingOf`): it must wait on B's lock
| and time out, which is the claim "two simultaneous writers of one employee's
| attendance cannot both pass". After B commits, A's retry sees B's committed
| row, and the application refuses for the reason the criterion names. A gateway
| method or a pure rule is called, not a copy of its SQL, so these cases follow
| the code when it changes.
|
| Deadlock behaviour (two managers clocking each other in at once, a payroll
| lock against a clock event) rests on the lock order argued in the plan's Ruling
| 4 (employees ascending, then attendance rows) and on InnoDB's detection plus
| the one transaction retry. NOT VERIFIED either.
|
| The database is created and dropped by EXACT name, through EngineDatabase, in
| the same run: never a sweep, never a LIKE (the shared engine holds other
| projects' databases). This file never connects to anything under the hold:
| every case but the first is skipped before its body runs.
*/

function hrAttEngineTenantName(): string
{
    return 'flexipos_t8test_t041_tenant';
}

/**
 * Migrate the fixture tenant, point the tenant connection name at it (so the
 * HR gateways, access's identity reads and the seed helpers use it), and return
 * its connection name.
 */
function hrAttEngineMigrate(): string
{
    $tenantName = hrAttEngineTenantName();
    $connectionName = EngineConnection::connectionName($tenantName);
    EngineConnection::connection($tenantName);

    expect(Artisan::call('migrate', [
        '--database' => $connectionName,
        '--path' => (string) config('schema.tenant_migration_path'),
        '--force' => true,
    ]))->toBe(0);

    Config::set('tenancy.connection', $connectionName);

    return $connectionName;
}

/**
 * A second, independent session onto the same database, with its own connection name.
 */
function hrAttEngineSecondConnection(): Connection
{
    $name = 'flexipos_t8test_t041_tenant_session_b';

    Config::set('database.connections.'.$name, EngineConnection::stanza(hrAttEngineTenantName()));
    DB::purge($name);

    return DB::connection($name);
}

function hrAttEngineGateway(): TenantConnection
{
    return new TenantConnection(app('db'), app('config'));
}

/**
 * Take the row lock every attendance write takes first, on session B, and keep it.
 */
function hrAttEngineHoldEmployee(Connection $b, string $employeeId): void
{
    $b->beginTransaction();
    $b->table('employees')->where('id', $employeeId)->lockForUpdate()->first();
}

/**
 * What session A does first in every attendance write: the real employee lock, under its own transaction.
 */
function hrAttEngineLockAsHandler(Connection $a, string $employeeId): void
{
    $a->beginTransaction();
    app(EmployeeStandings::class)->lockStandingOf($employeeId);
}

/**
 * The tables attendance adds.
 *
 * @return list<string>
 */
function hrAttEngineTables(): array
{
    return ['shifts', 'shift_assignments', 'attendance_records', 'attendance_record_voids', 'attendance_corrections', 'attendance_days', 'overtime_records'];
}

it('refuses to reach the engine at all while the hold is set', function () {
    expect(fn () => EngineConnection::connection(hrAttEngineTenantName()))->toThrow(EngineOnHold::class);
})->skip(fn (): bool => ! EngineConnection::onHold(), 'the ENGINE_HOLD suspension has been cleared');

it('[ENGINE] AC-1: the live listing holds the seven attendance tables', function () {
    $db = EngineDatabase::engine();
    $db->recreate(hrAttEngineTenantName());

    try {
        $connection = hrAttEngineMigrate();
        $tables = Schema::connection($connection)->getTableListing();
        $short = array_map(static fn (string $table): string => str_contains($table, '.') ? substr($table, (int) strrpos($table, '.') + 1) : $table, $tables);

        foreach (hrAttEngineTables() as $table) {
            expect($short)->toContain($table);
        }
    } finally {
        $db->drop(hrAttEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-3: the information_schema types and collations of the attendance tables', function () {
    $db = EngineDatabase::engine();
    $tenantName = hrAttEngineTenantName();
    $db->recreate($tenantName);

    try {
        $connection = hrAttEngineMigrate();
        $placeholders = implode(', ', array_fill(0, count(hrAttEngineTables()), '?'));

        /** @var array<int, object{table_name: string, column_name: string, column_type: string, collation_name: ?string}> $columns */
        $columns = DB::connection($connection)->select(
            "select table_name as table_name, column_name as column_name, column_type as column_type, collation_name as collation_name
             from information_schema.columns
             where table_schema = ? and table_name in ({$placeholders})",
            [$tenantName, ...hrAttEngineTables()],
        );

        $seen = [];

        foreach ($columns as $column) {
            $seen[$column->table_name.'.'.$column->column_name] = [strtolower($column->column_type), $column->collation_name === null ? null : strtolower($column->collation_name)];
        }

        // Identifier columns: CHAR(26), ascii_bin, through the one helper.
        foreach ([
            'shifts.id', 'shifts.branch_id', 'shift_assignments.employee_id', 'shift_assignments.shift_id', 'attendance_records.id', 'attendance_records.employee_id',
            'attendance_records.terminal_id', 'attendance_records.entered_by', 'attendance_corrections.requested_by', 'attendance_record_voids.record_id',
            'attendance_days.employee_id', 'overtime_records.attendance_day_id',
        ] as $key) {
            expect($seen[$key] ?? null)->toBe(['char(26)', 'ascii_bin'], $key);
        }

        $expected = [
            'attendance_records.punched_at' => 'datetime(3)',
            'attendance_records.business_date' => 'date',
            'attendance_days.first_in' => 'datetime(3)',
            'shifts.start_time' => 'time',
            'shifts.half_day_hours' => 'decimal(9,4)',
            'shifts.full_day_hours' => 'decimal(9,4)',
            'overtime_records.rate_multiplier' => 'decimal(9,4)',
            'attendance_corrections.reason' => 'varchar(500)',
            'shifts.code' => 'varchar(20)',
        ];

        foreach ($expected as $key => $type) {
            expect($seen[$key][0] ?? 'absent')->toBe($type, $key);
        }

        // JSON is a JSON column on MySQL and a checked LONGTEXT on MariaDB.
        expect($seen['shift_assignments.weekdays'][0] ?? null)->toBeIn(['json', 'longtext'])
            ->and($seen['attendance_corrections.changes'][0] ?? null)->toBeIn(['json', 'longtext']);

        // No native enum anywhere in the seven tables.
        foreach ($seen as $key => [$type]) {
            expect($type)->not->toStartWith('enum(', $key);
        }
    } finally {
        $db->drop($tenantName);
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-4: the engine and the SQLite stand-in agree on the seven tables\' columns, nullability and foreign keys', function () {
    $db = EngineDatabase::engine();
    $db->recreate(hrAttEngineTenantName());

    try {
        $engine = hrAttEngineMigrate();

        Config::set('database.connections.hr_att_standin', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]);
        DB::purge('hr_att_standin');

        expect(Artisan::call('migrate', ['--database' => 'hr_att_standin', '--path' => (string) config('schema.tenant_migration_path'), '--force' => true]))->toBe(0);

        foreach (hrAttEngineTables() as $table) {
            $shape = static function (string $name) use ($table): array {
                $columns = [];

                foreach (Schema::connection($name)->getColumns($table) as $column) {
                    $columns[(string) $column['name']] = (bool) $column['nullable'];
                }

                ksort($columns);

                $keys = [];

                foreach (Schema::connection($name)->getForeignKeys($table) as $key) {
                    $keys[] = implode(',', $key['columns']).'->'.$key['foreign_table'].'('.implode(',', $key['foreign_columns']).')';
                }

                sort($keys);

                return [$columns, $keys];
            };

            expect($shape($engine))->toBe($shape('hr_att_standin'), $table);
        }
    } finally {
        DB::purge('hr_att_standin');
        $db->drop(hrAttEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-22: two overlapping assignments of one employee cannot both pass the employee lock', function () {
    $db = EngineDatabase::engine();
    $db->recreate(hrAttEngineTenantName());

    try {
        $connectionName = hrAttEngineMigrate();
        $a = DB::connection($connectionName);
        $b = hrAttEngineSecondConnection();

        try {
            $a->statement('set session innodb_lock_wait_timeout = 1');

            $employee = AccessSeed::employee('eng-roster');
            $shift = AttendanceSeed::shift('ENG-SH');
            $assignments = new AssignmentRows(hrAttEngineGateway());

            // B assigns the shift for all of March, holding the employee row, uncommitted.
            hrAttEngineHoldEmployee($b, $employee);
            $b->table('shift_assignments')->insert([
                'id' => Str::upper(Str::ulid()), 'employee_id' => $employee, 'shift_id' => $shift, 'effective_from' => '2026-03-01', 'effective_to' => '2026-03-31',
                'weekdays' => json_encode([1, 2, 3, 4, 5]), 'branch_id' => null, 'created_at' => now()->format('Y-m-d H:i:s.v'), 'updated_at' => now()->format('Y-m-d H:i:s.v'),
            ]);

            // A starts the same way the AssignShift handler does: the employee lock first. It waits and times out.
            expect(fn () => hrAttEngineLockAsHandler($a, $employee))->toThrow(QueryException::class);
            $a->rollBack();

            $b->commit();

            // After B commits, A's locked read of the employee's assignments sees it, and the overlap rule refuses.
            hrAttEngineLockAsHandler($a, $employee);

            try {
                $existing = array_map($assignments->spanOf(...), $assignments->ofEmployeeForUpdate($employee));

                try {
                    AssignmentRules::assertNoOverlap(new AssignmentSpan('2026-03-10', '2026-03-20', [3]), $existing);

                    $reason = null;
                } catch (HrRefused $refused) {
                    $reason = $refused->reason;
                }

                expect($existing)->toHaveCount(1)
                    ->and($reason)->toBe(HrRefusal::Overlap);
            } finally {
                $a->rollBack();
            }
        } finally {
            DB::purge('flexipos_t8test_t041_tenant_session_b');
        }
    } finally {
        $db->drop(hrAttEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-43: two clock-ins of one employee cannot both pass; the second is already_clocked_in', function () {
    $db = EngineDatabase::engine();
    $db->recreate(hrAttEngineTenantName());

    try {
        $connectionName = hrAttEngineMigrate();
        $a = DB::connection($connectionName);
        $b = hrAttEngineSecondConnection();

        try {
            $a->statement('set session innodb_lock_wait_timeout = 1');

            $employee = AccessSeed::employee('eng-clock');
            $branch = AccessSeed::branch();
            $punches = new PunchRows(hrAttEngineGateway());
            $first = Str::upper(Str::ulid());

            // B's clock-in, holding the employee row, uncommitted. The table is empty for A: only the row lock stops A.
            hrAttEngineHoldEmployee($b, $employee);
            $b->table('attendance_records')->insert([
                'id' => $first, 'employee_id' => $employee, 'branch_id' => $branch, 'type' => 'clock_in', 'punched_at' => '2026-03-02 03:30:00.000',
                'business_date' => '2026-03-02', 'source' => 'web', 'terminal_id' => null, 'time_source' => 'server', 'is_manual' => false,
                'entered_by' => null, 'note' => null, 'created_at' => '2026-03-02 03:30:00.000',
            ]);

            expect(fn () => hrAttEngineLockAsHandler($a, $employee))->toThrow(QueryException::class);
            $a->rollBack();

            $b->commit();

            // After B commits, A's neighbours read finds the open session, and the sequence refuses a second clock-in.
            hrAttEngineLockAsHandler($a, $employee);

            try {
                $at = AttendanceSeed::ms('2026-03-02T04:00:00Z');
                $known = array_map($punches->punchOf(...), $punches->effectiveAtOrBeforeShared($employee, $at));
                $decision = PunchSequence::judge($known, new Punch(PunchType::ClockIn, $at, $branch), 16);

                expect($known)->toHaveCount(1)
                    ->and($decision->accepted)->toBeFalse()
                    ->and($decision->refusal)->toBe(HrRefusal::AlreadyClockedIn);
            } finally {
                $a->rollBack();
            }
        } finally {
            DB::purge('flexipos_t8test_t041_tenant_session_b');
        }
    } finally {
        $db->drop(hrAttEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-43: two sends of one punch id leave one row, and the second is a replay (the key is a backstop)', function () {
    $db = EngineDatabase::engine();
    $db->recreate(hrAttEngineTenantName());

    try {
        $connectionName = hrAttEngineMigrate();
        $a = DB::connection($connectionName);
        $b = hrAttEngineSecondConnection();

        try {
            $a->statement('set session innodb_lock_wait_timeout = 1');

            $employee = AccessSeed::employee('eng-replay');
            $branch = AccessSeed::branch();
            $punches = new PunchRows(hrAttEngineGateway());
            $id = Str::upper(Str::ulid());
            $row = [
                'id' => $id, 'employee_id' => $employee, 'branch_id' => $branch, 'type' => 'clock_in', 'punched_at' => '2026-03-02 03:30:00.000',
                'business_date' => '2026-03-02', 'source' => 'web', 'terminal_id' => null, 'time_source' => 'server', 'is_manual' => false,
                'entered_by' => null, 'note' => null, 'created_at' => '2026-03-02 03:30:00.000',
            ];

            hrAttEngineHoldEmployee($b, $employee);
            $b->table('attendance_records')->insert($row);

            expect(fn () => hrAttEngineLockAsHandler($a, $employee))->toThrow(QueryException::class);
            $a->rollBack();

            $b->commit();

            // A's second look at the id finds B's committed row: answered as a replay, nothing written.
            hrAttEngineLockAsHandler($a, $employee);

            try {
                expect($punches->byIdShared($id))->not->toBeNull()
                    // And the primary key is the backstop of a race that slipped past the lock.
                    ->and(fn () => $a->table('attendance_records')->insert($row))->toThrow(UniqueConstraintViolationException::class);
            } finally {
                $a->rollBack();
            }

            expect($a->table('attendance_records')->where('id', $id)->count())->toBe(1);
        } finally {
            DB::purge('flexipos_t8test_t041_tenant_session_b');
        }
    } finally {
        $db->drop(hrAttEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-43: a clock event waits on a payroll lock of the same employee, then finds the day locked', function () {
    $db = EngineDatabase::engine();
    $db->recreate(hrAttEngineTenantName());

    try {
        $connectionName = hrAttEngineMigrate();
        $a = DB::connection($connectionName);
        $b = hrAttEngineSecondConnection();

        try {
            $a->statement('set session innodb_lock_wait_timeout = 1');

            $employee = AccessSeed::employee('eng-payroll');
            $day = AttendanceSeed::day($employee, '2026-03-02');
            $days = new DayRows(hrAttEngineGateway());

            // B is the payroll lock's second phase: the employee row, then the day row stamped, uncommitted.
            hrAttEngineHoldEmployee($b, $employee);
            $b->table('attendance_days')->where('id', $day)->update(['is_locked' => true, 'locked_ref' => 'ENG-PAY', 'locked_at' => '2026-03-10 03:00:00.000']);

            expect(fn () => hrAttEngineLockAsHandler($a, $employee))->toThrow(QueryException::class);
            $a->rollBack();

            $b->commit();

            // After B commits, the clock event's own read of the day (FOR UPDATE, as the recompute takes it) sees the lock.
            hrAttEngineLockAsHandler($a, $employee);

            try {
                $row = $days->forUpdate($employee, '2026-03-02');

                expect($row)->not->toBeNull()
                    ->and((bool) $row->is_locked)->toBeTrue();
            } finally {
                $a->rollBack();
            }
        } finally {
            DB::purge('flexipos_t8test_t041_tenant_session_b');
        }
    } finally {
        $db->drop(hrAttEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] AC-43: a clock event waits on a correction approval of the same employee, then reads the corrected punches', function () {
    $db = EngineDatabase::engine();
    $db->recreate(hrAttEngineTenantName());

    try {
        $connectionName = hrAttEngineMigrate();
        $a = DB::connection($connectionName);
        $b = hrAttEngineSecondConnection();

        try {
            $a->statement('set session innodb_lock_wait_timeout = 1');

            $employee = AccessSeed::employee('eng-correct');
            $approver = AccessSeed::employee('eng-approver');
            $branch = AccessSeed::branch();
            $wrong = AttendanceSeed::punch($employee, $branch, 'clock_in', '2026-03-02T03:30:00Z', '2026-03-02');
            $correction = AttendanceSeed::correction($employee, $branch, $approver, '2026-03-02');
            $punches = new PunchRows(hrAttEngineGateway());

            // B approves the correction: the employee row, then the void row, uncommitted.
            hrAttEngineHoldEmployee($b, $employee);
            $b->table('attendance_record_voids')->insert(['record_id' => $wrong, 'correction_id' => $correction, 'voided_by' => $approver, 'voided_at' => '2026-03-10 03:00:00.000']);

            expect(fn () => hrAttEngineLockAsHandler($a, $employee))->toThrow(QueryException::class);
            $a->rollBack();

            $b->commit();

            // After B commits, the voided clock-in is no longer effective, so a clock-in is not refused as a second one.
            hrAttEngineLockAsHandler($a, $employee);

            try {
                $at = AttendanceSeed::ms('2026-03-02T04:00:00Z');
                $known = array_map($punches->punchOf(...), $punches->effectiveAtOrBeforeShared($employee, $at));

                expect($known)->toBe([])
                    ->and(PunchSequence::judge($known, new Punch(PunchType::ClockIn, $at, $branch), 16)->accepted)->toBeTrue();
            } finally {
                $a->rollBack();
            }
        } finally {
            DB::purge('flexipos_t8test_t041_tenant_session_b');
        }
    } finally {
        $db->drop(hrAttEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');

it('[ENGINE] W-1: the punch neighbour reads follow the (employee_id, punched_at) index, and the version-88 file is the one that adds it', function () {
    $db = EngineDatabase::engine();
    $db->recreate(hrAttEngineTenantName());

    try {
        $connectionName = hrAttEngineMigrate();
        $a = DB::connection($connectionName);

        // The plan the neighbour reads take, written as the gateway writes them (PunchRows::effectiveOutsideDateAtOrBeforeShared
        // and its twin after the instant), with the instants as bindings: the index named is the one the file added.
        $before = 'select r.* from attendance_records as r left join attendance_record_voids as v on v.record_id = r.id'
            .' where v.record_id is null and r.employee_id = ? and r.business_date <> ? and r.punched_at <= ?'
            .' order by r.punched_at desc limit 8';
        $after = 'select r.* from attendance_records as r left join attendance_record_voids as v on v.record_id = r.id'
            .' where v.record_id is null and r.employee_id = ? and r.business_date <> ? and r.punched_at >= ?'
            .' order by r.punched_at asc limit 8';

        foreach ([$before, $after] as $sql) {
            $plan = $a->select('explain '.$sql, ['01HZZZZZZZZZZZZZZZZZZZZZZZ', '2026-03-02', '2026-03-02 03:30:00.000']);
            $punches = array_values(array_filter($plan, static fn (object $row): bool => $row->table === 'r'));

            expect($punches)->toHaveCount(1)
                // A range on the instant under one employee reads through the index, not the whole employee's rows or the table.
                ->and($punches[0]->key)->toBe('attendance_records_employee_id_punched_at_index');
        }

        // The files that make the index: version 88 is an index file and creates no table.
        $row = $a->table('migrations')->where('migration', '2026_11_29_004108_add_punched_at_index_to_attendance_records_table')->first();

        expect($row)->not->toBeNull();
    } finally {
        $db->drop(hrAttEngineTenantName());
    }
})->skip(fn (): bool => EngineConnection::onHold(), 'ENGINE_HOLD (G-1)');
