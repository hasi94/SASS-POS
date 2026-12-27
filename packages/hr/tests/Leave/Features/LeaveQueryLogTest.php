<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceMatrix;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceScenario;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Leave\Support\LeaveDecisionWorld as World;
use Flexipos\Hr\Tests\Leave\Support\LeaveDoorLog;
use Flexipos\Hr\Tests\Leave\Support\LeaveMatrix;
use Flexipos\Hr\Tests\Leave\Support\LeaveQueryLog;
use Flexipos\Hr\Tests\Leave\Support\LeaveScenario;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 plan step 17 - AC-2, AC-5, AC-56, AC-65: the query log over every
| operation (AC-56 and AC-65 revised by design by T-045, kind K3: a leave
| decision may write `attendance_days` through the refresh door, and
| `overtime_records` through the reaction inside it, and nothing else)
|--------------------------------------------------------------------------
|
| Every operation's refusal and success script, enumerated from the directory
| through `LeaveScenario`, is run once under one query log, against fresh
| targets, as an actor holding every key. What the log shows is then judged:
|
|   AC-2   no tenant predicate on a leave table; no leave table touched from a
|          class outside HR; no `employees` statement from HR itself (access
|          issues the identity lock), with that lock as the positive control;
|   AC-5   only `insert` and `select` on the ledger and the day rows, no
|          `delete` on a balance row;
|   AC-56  (T-045 AC-51) every write a leave operation sends to
|          `attendance_days` is inside the refresh door and every write to
|          `overtime_records` is inside the overtime reaction; no other
|          attendance table is written; no attendance operation writes a
|          leave table;
|   AC-65  no `access_log` row, no master write, `perm_version` of every
|          fixture employee and the rows of `employees` and `employee_profiles`
|          and the attendance tables the doors do not reach as they were.
|
| **Every rule is shown a violation**: a rule that has only seen a clean log is
| not known to see anything, so each has a planted statement run through the
| real connection, or a forced caller, and reported. Each check prints what it
| examined and asserts it is not nothing.
*/

uses(TestCase::class);

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');
    LeaveSeed::fixClock();
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * The tables a leave operation must leave alone, as rows keyed by their key column. `attendance_days` and `overtime_records`
 * are not here: a decision writes them through its two doors (T-045 AC-51), which the door log judges instead.
 *
 * @return array<string, array<string, array<string, mixed>>>
 */
function leaveQlUntouchedTables(): array
{
    $keys = [
        'employees' => 'id', 'employee_profiles' => 'employee_id', 'shifts' => 'id', 'shift_assignments' => 'id',
        'attendance_records' => 'id', 'attendance_corrections' => 'id',
    ];
    $tables = [];

    foreach ($keys as $table => $key) {
        $tables[$table] = [];

        foreach (LeaveSeed::connection()->table($table)->orderBy($key)->get() as $row) {
            $tables[$table][(string) $row->{$key}] = (array) $row;
        }
    }

    return $tables;
}

/**
 * Run every operation's refusal and success scripts once, recorded, against its own fresh targets.
 *
 * @return array{log: LeaveQueryLog, slices: list<string>, before: array<string, array<string, array<string, mixed>>>, after: array<string, array<string, array<string, mixed>>>, access_before: int, access_after: int}
 */
function leaveQlLoggedRun(): array
{
    $log = LeaveQueryLog::attach();
    $actor = LeaveSeed::admin();
    $slices = array_keys(LeaveScenario::scripts());
    $targets = [];

    foreach ($slices as $position => $slice) {
        $targets[$slice] = LeaveMatrix::targets('-'.$position);
    }

    $before = leaveQlUntouchedTables();
    $accessBefore = LeaveSeed::count('access_log');

    $log->during(static function () use ($slices, $targets, $actor): void {
        foreach ($slices as $slice) {
            $script = LeaveScenario::scripts()[$slice];

            try {
                $script['refusal'][1]($actor, $targets[$slice]);
            } catch (HrRefused) {
                // A refusal script is meant to be refused.
            }

            $script['success']($actor, $targets[$slice]);
        }
    });

    return [
        'log' => $log,
        'slices' => $slices,
        'before' => $before,
        'after' => leaveQlUntouchedTables(),
        'access_before' => $accessBefore,
        'access_after' => LeaveSeed::count('access_log'),
    ];
}

it('finds no tenant column and no tenant predicate on a leave table (AC-2)', function () {
    foreach (LeaveQueryLog::TABLES as $table) {
        expect(LeaveSeed::connection()->getSchemaBuilder()->getColumnListing($table))->not->toBe([])
            ->and(LeaveSeed::connection()->getSchemaBuilder()->hasColumn($table, 'tenant_id'))->toBeFalse($table);
    }

    ['log' => $log, 'slices' => $slices] = leaveQlLoggedRun();

    $onLeave = array_values(array_filter($log->entries, static fn (array $entry): bool => LeaveQueryLog::touchesLeaveTable($entry['sql'])));

    fwrite(STDOUT, "\n".count($slices).' operations, '.count($log->entries).' statements, '.count($onLeave)." on a leave table\n");

    expect($slices)->not->toBe([])
        ->and(count($onLeave))->toBeGreaterThan(50)
        ->and(LeaveQueryLog::tenantPredicates($log->entries))->toBe([]);

    // The mutation control: a statement with a tenant column on a leave table is reported, and the rule is about those tables only.
    $before = count($log->entries);
    $log->during(static fn () => LeaveSeed::connection()->select('select 1 as tenant_id from leave_balances where 1 = 0'));

    expect(LeaveQueryLog::tenantPredicates(array_slice($log->entries, $before)))->toHaveCount(1)
        ->and(LeaveQueryLog::tenantPredicates([['connection' => 'tenant', 'sql' => 'select tenant_id from tenants', 'caller' => '']]))->toBe([]);
});

it('finds no leave table touched outside HR and no employees statement from HR, with the identity lock as the positive control (AC-2)', function () {
    ['log' => $log] = leaveQlLoggedRun();

    $employees = array_values(array_filter($log->entries, static fn (array $entry): bool => LeaveQueryLog::touchesEmployees($entry['sql'])));
    $callers = array_values(array_unique(array_map(static fn (array $entry): string => $entry['caller'], $employees)));
    sort($callers);

    fwrite(STDOUT, "\nstatements on employees: ".count($employees).', by: '.implode(', ', $callers)."\n");

    expect(LeaveQueryLog::crossModuleTouches($log->entries))->toBe([])
        // The positive control: the lock read of an employee IS in the log, and access issued it.
        ->and(count($employees))->toBeGreaterThan(0)
        ->and(array_values(array_filter($callers, static fn (string $caller): bool => ! str_starts_with($caller, 'Flexipos\\Access\\'))))->toBe([]);

    // Mutation 1: a statement on `employees` from an HR frame is reported, with its caller named.
    $before = count($log->entries);
    $log->forcedCaller = 'Flexipos\\Hr\\Leave\\Rows\\ScratchRows';
    $log->during(static fn () => LeaveSeed::connection()->select('select id from employees where 1 = 0'));
    $log->forcedCaller = null;

    $reported = LeaveQueryLog::crossModuleTouches(array_slice($log->entries, $before));

    expect($reported)->toHaveCount(1)
        ->and($reported[0])->toContain('Flexipos\\Hr\\Leave\\Rows\\ScratchRows');

    // Mutation 2: a statement on a leave table from outside HR is reported.
    $before = count($log->entries);
    $log->forcedCaller = 'Flexipos\\Payroll\\Features\\Scratch\\ReadLeave';
    $log->during(static fn () => LeaveSeed::connection()->select('select id from leave_requests where 1 = 0'));
    $log->forcedCaller = null;

    $reported = LeaveQueryLog::crossModuleTouches(array_slice($log->entries, $before));

    expect($reported)->toHaveCount(1)
        ->and($reported[0])->toContain('Flexipos\\Payroll\\Features\\Scratch\\ReadLeave');
});

it('issues only insert and select on the ledger and the day rows, and never deletes a balance row, printed and not none (AC-5)', function () {
    ['log' => $log] = leaveQlLoggedRun();

    foreach (LeaveQueryLog::APPEND_ONLY as $table) {
        $onTable = array_values(array_filter($log->entries, static fn (array $entry): bool => preg_match('/\b'.$table.'\b/i', $entry['sql']) === 1));
        $kinds = [];

        foreach ($onTable as $entry) {
            $kinds[strtolower((string) strtok(ltrim($entry['sql']), " \t\n"))] = true;
        }

        $kinds = array_keys($kinds);
        sort($kinds);

        fwrite(STDOUT, "\n".count($onTable)." statements on {$table}, of kinds: ".implode(', ', $kinds));

        expect(count($onTable))->toBeGreaterThan(1)
            ->and($kinds)->toBe(['insert', 'select']);
    }

    $onBalances = array_values(array_filter($log->entries, static fn (array $entry): bool => preg_match('/\bleave_balances\b/i', $entry['sql']) === 1));
    $balanceKinds = array_values(array_unique(array_map(static fn (array $entry): string => strtolower((string) strtok(ltrim($entry['sql']), " \t\n")), $onBalances)));
    sort($balanceKinds);

    fwrite(STDOUT, "\n".count($onBalances).' statements on leave_balances, of kinds: '.implode(', ', $balanceKinds)."\n");

    expect(LeaveQueryLog::appendOnlyViolations($log->entries))->toBe([])
        // Inserted and read (each script posts once, so the update of a second post is `LeaveLedgerTest`'s), and the one kind it must never meet is a delete.
        ->and($balanceKinds)->toContain('insert')
        ->and($balanceKinds)->toContain('select')
        ->and($balanceKinds)->not->toContain('delete');

    // Mutation: an update and a delete of a ledger entry, a delete of a day row and a delete of a balance row are each reported.
    $before = count($log->entries);
    $log->during(static function (): void {
        LeaveSeed::connection()->table('leave_ledger_entries')->where('id', 'none')->update(['note' => 'x']);
        LeaveSeed::connection()->table('leave_ledger_entries')->where('id', 'none')->delete();
        LeaveSeed::connection()->table('leave_request_days')->where('leave_request_id', 'none')->delete();
        LeaveSeed::connection()->table('leave_balances')->where('id', 'none')->delete();
    });

    expect(LeaveQueryLog::appendOnlyViolations(array_slice($log->entries, $before)))->toHaveCount(4);
});

it('keeps a rejected and a cancelled request\'s day rows and its ledger entries (AC-5)', function () {
    $w = World::make();
    $rejected = World::pending($w);
    $cancelled = World::pending($w, ['from_date' => '2026-12-14', 'to_date' => '2026-12-15']);

    World::reject($rejected, $w);
    World::cancel($cancelled, $w);

    foreach ([$rejected => 3, $cancelled => 2] as $id => $days) {
        expect(LeaveSeed::connection()->table('leave_request_days')->where('leave_request_id', $id)->count())->toBe($days)
            ->and(LeaveSeed::connection()->table('leave_ledger_entries')->where('request_id', $id)->count())->toBe(2);
    }
});

/**
 * Real decisions over requests that count dates, with a long day worked on one of them (so the overtime reaction runs as well),
 * recorded by the door log: what a leave decision writes to attendance and through which door. The scenario of
 * `leaveQlLoggedRun()` cannot show it, because its fixture requests count no date and so refresh nothing.
 */
function leaveQlDoorRun(): LeaveDoorLog
{
    $log = LeaveDoorLog::attach();

    $w = World::make();
    $approved = World::pending($w);
    $later = World::pending($w, ['from_date' => '2026-12-14', 'to_date' => '2026-12-15']);
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_in', '2026-12-08T03:30:00Z', '2026-12-08');
    AttendanceSeed::punch($w['employee'], $w['branch'], 'clock_out', '2026-12-08T13:30:00Z', '2026-12-08');

    $log->during(static function () use ($w, $approved, $later): void {
        World::approve($approved, $w);
        World::approve($later, $w);
        World::revoke($later, $w);
        World::cancel($approved, $w);
    });

    return $log;
}

it('writes attendance_days only inside the refresh door and overtime_records only inside the reaction, and no other attendance table, from any leave operation; and no leave table from any attendance operation (AC-56, revised by T-045 AC-51)', function () {
    ['log' => $log] = leaveQlLoggedRun();
    $door = leaveQlDoorRun();

    $written = [];

    foreach ($log->entries as $entry) {
        if (LeaveQueryLog::isWrite($entry['sql'])) {
            $written[(string) LeaveQueryLog::writeTarget($entry['sql'])] = true;
        }
    }

    $tables = array_keys($written);
    sort($tables);

    $readsAttendance = array_values(array_filter($log->entries, static fn (array $entry): bool => LeaveQueryLog::touchesAttendanceTable($entry['sql'])));
    $doorTables = $door->writtenTables();
    $dayWrites = array_values(array_filter($door->writes(), static fn (array $write): bool => $write['table'] === 'attendance_days'));

    fwrite(STDOUT, "\nleave scenario wrote: ".implode(', ', $tables).'; read an attendance table in '.count($readsAttendance)." statements\n");
    fwrite(STDOUT, 'door run wrote: '.implode(', ', array_map(static fn (string $table, int $count): string => "{$table} x{$count}", array_keys($doorTables), $doorTables))."\n");

    // The scenario on its own sends no attendance write; the door run, which counts dates, sends them all through the door.
    expect(LeaveQueryLog::attendanceWrites($log->entries))->toBe([])
        ->and($door->leaveViolations())->toBe([])
        // Liveness: the scenario wrote the leave tables and read the shift and the day lock; the door run wrote the day table, every time inside the door.
        ->and($tables)->toContain('leave_requests')
        ->and($tables)->toContain('leave_ledger_entries')
        ->and($tables)->toContain('leave_balances')
        ->and($tables)->toContain('leave_request_days')
        ->and(count($readsAttendance))->toBeGreaterThan(0)
        ->and(count($dayWrites))->toBeGreaterThan(0)
        ->and(array_column($dayWrites, 'door'))->each->toBeTrue();

    // The other direction: run every attendance operation's success script under the same log; none writes a leave table.
    $attendance = LeaveQueryLog::attach();
    $actor = AttendanceSeed::admin('att-for-leave-log');

    foreach (array_keys(AttendanceScenario::scripts()) as $position => $slice) {
        $targets = AttendanceMatrix::targets('-l'.$position);

        $attendance->during(static function () use ($slice, $actor, $targets): void {
            AttendanceScenario::scripts()[$slice]['success']($actor, $targets);
        });
    }

    $attendanceWrites = array_values(array_filter($attendance->entries, static fn (array $entry): bool => LeaveQueryLog::isWrite($entry['sql'])));
    $leaveWrites = array_values(array_filter($attendanceWrites, static fn (array $entry): bool => in_array(LeaveQueryLog::writeTarget($entry['sql']), LeaveQueryLog::TABLES, true)));

    fwrite(STDOUT, 'attendance scenario: '.count($attendanceWrites)." writes, none on a leave table\n");

    expect(count($attendanceWrites))->toBeGreaterThan(20)
        ->and($leaveWrites)->toBe([]);

    // Mutation: a leave operation writing `attendance_days` outside the door, and one writing `attendance_records`, are each reported;
    // an attendance operation writing a leave table is reported too.
    $outside = LeaveDoorLog::attach();
    $outside->during(static fn () => LeaveSeed::connection()->table('attendance_days')->where('id', 'none')->update(['status' => 'absent']));

    $punches = LeaveDoorLog::attach();
    $punches->during(static fn () => LeaveSeed::connection()->table('attendance_records')->where('id', 'none')->update(['note' => 'x']));

    expect($outside->leaveViolations())->toHaveCount(1)
        ->and($punches->leaveViolations())->toHaveCount(1)
        ->and(LeaveQueryLog::attendanceWrites([['connection' => 'tenant', 'sql' => 'update "attendance_days" set "status" = ?', 'caller' => '']]))->toHaveCount(1);

    $before = count($attendance->entries);
    $attendance->during(static fn () => LeaveSeed::connection()->table('leave_balances')->where('id', 'none')->update(['available' => '0.0000']));

    $planted = array_values(array_filter(array_slice($attendance->entries, $before), static fn (array $entry): bool => in_array(LeaveQueryLog::writeTarget($entry['sql']), LeaveQueryLog::TABLES, true)));

    expect($planted)->toHaveCount(1);
});

it('changes no perm_version, identity or attendance row, writes no access_log row and no master row (AC-65)', function () {
    ['log' => $log, 'before' => $before, 'after' => $after, 'access_before' => $accessBefore, 'access_after' => $accessAfter] = leaveQlLoggedRun();

    $perm = static fn (array $tables): array => array_map(static fn (array $row): mixed => $row['perm_version'], $tables['employees']);

    $written = [];

    foreach ($log->entries as $entry) {
        if (LeaveQueryLog::isWrite($entry['sql'])) {
            $written[(string) LeaveQueryLog::writeTarget($entry['sql'])] = true;
        }
    }

    $tables = array_keys($written);
    sort($tables);

    fwrite(STDOUT, "\nfixture employees compared: ".count($before['employees']).', tables written: '.implode(', ', $tables)."\n");

    expect(count($before['employees']))->toBeGreaterThan(10)
        ->and($perm($after))->toBe($perm($before))
        ->and(md5((string) json_encode($after)))->toBe(md5((string) json_encode($before)))
        ->and($accessAfter)->toBe($accessBefore)
        ->and($tables)->toContain('audit_logs')
        ->and(LeaveQueryLog::masterWrites($log->entries))->toBe([]);

    // One table per assertion: a negated multi-needle contains passes as soon as any one needle is absent.
    foreach (['employees', 'employee_profiles', 'access_log', 'departments', 'designations', 'shifts'] as $untouched) {
        expect($tables)->not->toContain($untouched);
    }

    // Mutation: a bump of one employee's perm_version is seen by the comparison, and a master write is reported.
    $victim = (string) array_key_first($before['employees']);
    LeaveSeed::connection()->table('employees')->where('id', $victim)->increment('perm_version');

    expect($perm(leaveQlUntouchedTables()))->not->toBe($perm($before))
        ->and(LeaveQueryLog::masterWrites([['connection' => 'master', 'sql' => 'update "users" set "name" = ?', 'caller' => '']]))->toHaveCount(1)
        ->and(LeaveQueryLog::masterWrites([['connection' => 'master', 'sql' => 'select 1', 'caller' => '']]))->toBe([]);
});
