<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Attendance\Features\RecordClockEvent\RecordClockEvent;
use Flexipos\Hr\Attendance\Features\RecordClockEvent\RecordClockEventHandler;
use Flexipos\Hr\Attendance\Features\RecordClockEvent\RecordClockEventResult;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceMatrix;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceQueryLog;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceScenario;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 20 - the statement rules over the scenario (AC-2, AC-5,
| AC-74, AC-62's neighbours)
|--------------------------------------------------------------------------
|
| Every operation's success script and refusal script is run once, recorded,
| in one tenant:
|
|   AC-2   no tenant column and no tenant predicate on an attendance table; no
|          statement naming an attendance table from a frame outside HR; no
|          `employees` statement from an HR frame, with the identity lock read
|          as the positive control (attributed to access); no master write; two
|          tenants holding the same ids, settings and zones each answer their
|          own;
|   AC-5   only `insert` and `select` on `attendance_records` and
|          `attendance_record_voids`: the statements are printed and are not
|          none;
|   AC-74  no `access_log` row, and every employee's `perm_version` and a hash
|          of `employees` and `employee_profiles` as they were.
|
| **Every rule is shown a violation.** A rule that has only ever seen a clean
| log is not known to see anything, so each has a planted statement run through
| the real connection, or a forced caller, and reported.
*/

uses(TestCase::class);

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');
    AttendanceSeed::fixClock();
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * The tables an employee's identity lives in; a hash of them is AC-74's comparison.
 *
 * @return array<string, array<string, array<string, mixed>>>
 */
function attIdentityTables(): array
{
    $tables = [];

    foreach (['employees', 'employee_profiles'] as $table) {
        $tables[$table] = [];
        $key = $table === 'employees' ? 'id' : 'employee_id';

        foreach (AttendanceSeed::connection()->table($table)->orderBy($key)->get() as $row) {
            $tables[$table][(string) $row->{$key}] = (array) $row;
        }
    }

    return $tables;
}

/**
 * Run every operation's refusal and success scripts once, recorded, against its own fresh targets.
 *
 * @return array{log: AttendanceQueryLog, slices: list<string>, identity_before: string, identity_after: string, perm_before: array<string, mixed>, perm_after: array<string, mixed>, access_before: int, access_after: int}
 */
function attLoggedRun(): array
{
    $log = AttendanceQueryLog::attach();
    $actor = AttendanceSeed::admin();
    $slices = array_keys(AttendanceScenario::scripts());
    $targets = [];

    foreach ($slices as $position => $slice) {
        $targets[$slice] = AttendanceMatrix::targets('-'.$position);
    }

    $identityBefore = attIdentityTables();
    $accessBefore = AttendanceSeed::count('access_log');

    $log->during(static function () use ($slices, $targets, $actor): void {
        foreach ($slices as $slice) {
            $script = AttendanceScenario::scripts()[$slice];

            try {
                $script['refusal'][1]($actor, $targets[$slice]);
            } catch (HrRefused) {
                // A refusal script is meant to be refused.
            }

            $script['success']($actor, $targets[$slice]);
        }
    });

    $identityAfter = attIdentityTables();

    return [
        'log' => $log,
        'slices' => $slices,
        'identity_before' => md5((string) json_encode($identityBefore)),
        'identity_after' => md5((string) json_encode($identityAfter)),
        'perm_before' => array_map(static fn (array $row): mixed => $row['perm_version'], $identityBefore['employees']),
        'perm_after' => array_map(static fn (array $row): mixed => $row['perm_version'], $identityAfter['employees']),
        'access_before' => $accessBefore,
        'access_after' => AttendanceSeed::count('access_log'),
    ];
}

it('finds no tenant column and no tenant predicate on an attendance table (AC-2)', function () {
    foreach (AttendanceQueryLog::TABLES as $table) {
        expect(AttendanceSeed::connection()->getSchemaBuilder()->getColumnListing($table))->not->toBe([])
            ->and(AttendanceSeed::connection()->getSchemaBuilder()->hasColumn($table, 'tenant_id'))->toBeFalse($table);
    }

    ['log' => $log] = attLoggedRun();

    $onAttendance = array_values(array_filter($log->entries, static fn (array $entry): bool => AttendanceQueryLog::touchesAttendanceTable($entry['sql'])));

    fwrite(STDOUT, "\n".count($log->entries).' statements, '.count($onAttendance)." on an attendance table\n");

    expect(count($onAttendance))->toBeGreaterThan(100)
        ->and(AttendanceQueryLog::tenantPredicates($log->entries))->toBe([]);

    // The mutation control: a statement with a tenant column on an attendance table is reported, and the rule is about those tables only.
    $before = count($log->entries);
    $log->during(static fn () => AttendanceSeed::connection()->select('select 1 as tenant_id from attendance_days where 1 = 0'));

    expect(AttendanceQueryLog::tenantPredicates(array_slice($log->entries, $before)))->toHaveCount(1)
        ->and(AttendanceQueryLog::tenantPredicates([['connection' => 'tenant', 'sql' => 'select tenant_id from tenants', 'caller' => '']]))->toBe([]);
});

it('finds no attendance table touched outside HR and no employees statement from HR, with the identity lock as the positive control (AC-2)', function () {
    ['log' => $log] = attLoggedRun();

    $employees = array_values(array_filter($log->entries, static fn (array $entry): bool => AttendanceQueryLog::touchesEmployees($entry['sql'])));
    $callers = array_values(array_unique(array_map(static fn (array $entry): string => $entry['caller'], $employees)));
    sort($callers);

    fwrite(STDOUT, "\nstatements on employees: ".count($employees).', by: '.implode(', ', $callers)."\n");

    expect(AttendanceQueryLog::crossModuleTouches($log->entries))->toBe([])
        // The positive control: the lock read of an employee IS in the log, and access issued it.
        ->and(count($employees))->toBeGreaterThan(0)
        ->and(array_values(array_filter($callers, static fn (string $caller): bool => ! str_starts_with($caller, 'Flexipos\\Access\\'))))->toBe([]);

    // Mutation 1: a statement on `employees` from an HR frame is reported, with its caller named.
    $before = count($log->entries);
    $log->forcedCaller = 'Flexipos\\Hr\\Attendance\\Rows\\ScratchRows';
    $log->during(static fn () => AttendanceSeed::connection()->select('select id from employees where 1 = 0'));
    $log->forcedCaller = null;

    $reported = AttendanceQueryLog::crossModuleTouches(array_slice($log->entries, $before));

    expect($reported)->toHaveCount(1)
        ->and($reported[0])->toContain('Flexipos\\Hr\\Attendance\\Rows\\ScratchRows');

    // Mutation 2: a statement on an attendance table from outside HR is reported.
    $before = count($log->entries);
    $log->forcedCaller = 'Flexipos\\Sales\\Features\\Scratch\\ReadPunches';
    $log->during(static fn () => AttendanceSeed::connection()->select('select id from attendance_records where 1 = 0'));
    $log->forcedCaller = null;

    $reported = AttendanceQueryLog::crossModuleTouches(array_slice($log->entries, $before));

    expect($reported)->toHaveCount(1)
        ->and($reported[0])->toContain('Flexipos\\Sales\\Features\\Scratch\\ReadPunches');
});

it('issues only insert and select on the punch and void tables, printed and not none (AC-5)', function () {
    ['log' => $log] = attLoggedRun();

    $onAppendOnly = array_values(array_filter($log->entries, static fn (array $entry): bool => preg_match('/\b('.implode('|', AttendanceQueryLog::APPEND_ONLY).')\b/i', $entry['sql']) === 1));
    $kinds = [];

    foreach ($onAppendOnly as $entry) {
        $kinds[strtolower((string) strtok(ltrim($entry['sql']), " \t\n"))] = true;
    }

    $kinds = array_keys($kinds);
    sort($kinds);

    fwrite(STDOUT, "\n".count($onAppendOnly).' statements on the punch and void tables, of kinds: '.implode(', ', $kinds)."\n");

    expect(count($onAppendOnly))->toBeGreaterThan(40)
        ->and($kinds)->toBe(['insert', 'select'])
        ->and(AttendanceQueryLog::appendOnlyViolations($log->entries))->toBe([]);

    // Mutation: an update, and a delete, of a punch are each reported.
    $before = count($log->entries);
    $log->during(static function (): void {
        AttendanceSeed::connection()->table('attendance_records')->where('id', 'none')->update(['note' => 'x']);
        AttendanceSeed::connection()->table('attendance_record_voids')->where('record_id', 'none')->delete();
    });

    expect(AttendanceQueryLog::appendOnlyViolations(array_slice($log->entries, $before)))->toHaveCount(2);
});

it('changes no perm_version or identity row, writes no access_log row, and writes no master row (AC-74, AC-2)', function () {
    ['log' => $log, 'perm_before' => $permBefore, 'perm_after' => $permAfter, 'identity_before' => $before, 'identity_after' => $after, 'access_before' => $accessBefore, 'access_after' => $accessAfter] = attLoggedRun();

    $written = [];

    foreach ($log->entries as $entry) {
        if (AttendanceQueryLog::isWrite($entry['sql'])) {
            $written[(string) AttendanceQueryLog::writeTarget($entry['sql'])] = true;
        }
    }

    $tables = array_keys($written);
    sort($tables);

    fwrite(STDOUT, "\nfixture employees compared: ".count($permBefore).', tables written: '.implode(', ', $tables)."\n");

    expect(count($permBefore))->toBeGreaterThan(10)
        ->and($permAfter)->toBe($permBefore)
        ->and($after)->toBe($before)
        ->and($accessAfter)->toBe($accessBefore)
        // The liveness of the write scan: the scenario did write, to attendance and the audit trail.
        ->and($tables)->toContain('audit_logs', 'attendance_records', 'attendance_days', 'attendance_corrections', 'overtime_records', 'shifts')
        ->and(AttendanceQueryLog::masterWrites($log->entries))->toBe([]);

    // One table per assertion: a negated multi-needle contains passes as soon as any one needle is absent.
    foreach (['employees', 'employee_profiles', 'access_log', 'departments', 'designations'] as $identityTable) {
        expect($tables)->not->toContain($identityTable);
    }

    // Mutation: a bump of one employee's perm_version is seen by the comparison, and a master write is reported.
    $victim = (string) array_key_first($permBefore);
    AttendanceSeed::connection()->table('employees')->where('id', $victim)->increment('perm_version');

    expect(array_map(static fn (array $row): mixed => $row['perm_version'], attIdentityTables()['employees']))->not->toBe($permBefore)
        ->and(AttendanceQueryLog::masterWrites([['connection' => 'master', 'sql' => 'update "users" set "name" = ?', 'caller' => '']]))->toHaveCount(1)
        ->and(AttendanceQueryLog::masterWrites([['connection' => 'master', 'sql' => 'select 1', 'caller' => '']]))->toBe([]);
});

/**
 * A branch holding a given id, in a given zone, in the current tenant.
 */
function attSharedBranch(string $id, string $timezone): string
{
    $branch = AttendanceSeed::branch($timezone);

    AttendanceSeed::connection()->table('branches')->where('id', $branch)->update(['id' => $id]);

    return $id;
}

/**
 * Two tenants holding the same branch and employee ids, with different zones and settings; a worker who may clock themselves.
 *
 * @return array{branch: string, employee: string}
 */
function attSameIdWorld(): array
{
    $ids = ['branch' => strtoupper((string) Str::ulid()), 'employee' => strtoupper((string) Str::ulid())];

    foreach (['tenant-a' => ['Asia/Colombo', 16], 'tenant-b' => ['America/New_York', 20]] as $tenant => [$zone, $hours]) {
        AccessTenantFixture::switchTo($tenant);
        AttendanceSeed::fixClock('2026-03-02 19:00:00.000');
        AttendanceSeed::registerSettings();

        attSharedBranch($ids['branch'], $zone);
        AttendanceSeed::employee('same-worker', ['id' => $ids['employee']]);
        AttendanceSeed::grant($ids['employee'], ['hr.attendance.clock']);
        AttendanceSeed::setting('company', null, 'hr.attendance.max_session_hours', $hours);
    }

    return $ids;
}

/**
 * What one tenant answers to the same clock-in.
 *
 * @param  array{branch: string, employee: string}  $ids
 */
function attSameIdAnswer(string $tenant, array $ids): RecordClockEventResult
{
    AccessTenantFixture::switchTo($tenant);
    AttendanceSeed::fixClock('2026-03-02 19:00:00.000');

    return app(RecordClockEventHandler::class)->handle(new RecordClockEvent(
        ['employee_id' => $ids['employee'], 'type' => 'clock_in', 'source' => 'web', 'branch_id' => $ids['branch']],
        null,
        $ids['employee'],
    ));
}

it('answers each tenant from its own zone, settings and rows when two hold the same ids, A then B then A (AC-2)', function () {
    $ids = attSameIdWorld();

    // 19:00Z is 00:30 on the 3rd at Colombo and 14:00 on the 2nd at New York: the business date is the tenant's own.
    $first = attSameIdAnswer('tenant-a', $ids);

    AccessTenantFixture::switchTo('tenant-a');
    $stored = AttendanceSeed::count('attendance_records');

    $second = attSameIdAnswer('tenant-b', $ids);

    AccessTenantFixture::switchTo('tenant-a');
    $aAfterB = AttendanceSeed::count('attendance_records');

    expect($first->businessDate)->toBe('2026-03-03')
        ->and($second->businessDate)->toBe('2026-03-02')
        // B's write did not touch A: A held one punch before and after.
        ->and([$stored, $aAfterB])->toBe([1, 1]);

    AccessTenantFixture::switchTo('tenant-b');

    expect(AttendanceSeed::count('attendance_records'))->toBe(1)
        ->and(AttendanceSeed::connection()->table('attendance_days')->value('business_date'))->toBe('2026-03-02');

    AccessTenantFixture::switchTo('tenant-a');

    expect(AttendanceSeed::connection()->table('attendance_days')->value('business_date'))->toBe('2026-03-03');
});
