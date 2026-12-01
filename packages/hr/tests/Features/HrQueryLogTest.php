<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Features;

use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Features\DeleteEmployeeDocument\DeleteEmployeeDocument;
use Flexipos\Hr\Features\DeleteEmployeeDocument\DeleteEmployeeDocumentHandler;
use Flexipos\Hr\Features\DownloadEmployeeDocument\DownloadEmployeeDocument;
use Flexipos\Hr\Features\DownloadEmployeeDocument\DownloadEmployeeDocumentHandler;
use Flexipos\Hr\Features\GetDepartment\GetDepartment;
use Flexipos\Hr\Features\GetDepartment\GetDepartmentHandler;
use Flexipos\Hr\Features\GetEmployeeProfile\GetEmployeeProfile;
use Flexipos\Hr\Features\GetEmployeeProfile\GetEmployeeProfileHandler;
use Flexipos\Hr\Features\UpdateDepartment\UpdateDepartment;
use Flexipos\Hr\Features\UpdateDepartment\UpdateDepartmentHandler;
use Flexipos\Hr\Tests\Support\HrCapture;
use Flexipos\Hr\Tests\Support\HrDocs;
use Flexipos\Hr\Tests\Support\HrQueryLog;
use Flexipos\Hr\Tests\Support\HrScenario;
use Flexipos\Hr\Tests\Support\HrScratchReader;
use Flexipos\Hr\Tests\Support\HrSeed;
use Flexipos\Hr\Tests\Support\HrTempFiles;
use Flexipos\Kernel\Files\DocumentStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 plan step 23 - the statement rules over the scenario
|--------------------------------------------------------------------------
|
| AC-2   no tenant column and no tenant predicate on a new table;
| AC-91  no `access_log` row, no change to any `perm_version`, no write
|        outside HR's own four tables and the audit trail;
| AC-98  fixtures A and B holding the same ids with different content, run A
|        then B then A: each answer is that tenant's own, and A's writes
|        leave B's rows untouched;
| AC-99  no master row inserted, updated or deleted;
| AC-101 no `employees` statement except access's own implementations
|        (attributed by the innermost `Flexipos\` frame of the statement's
|        backtrace), and no HR table touched by anything but HR. The D-44
|        positive control: the bulk identity read a list page needs IS in
|        the log, attributed to access.
|
| **Every rule is shown a violation.** A rule that has only ever seen a
| clean log is not known to see anything, so each has a planted statement
| run through the real connection (or, where the rule is about a caller this
| package may not name, a forced caller) and reported.
|
| **HR has no cache.** AC-98's "any cache keys by tenant" has nothing to
| apply to here: the package's source rules forbid `Cache::` altogether. The
| mis-keyed cache fixture below is the detector the criterion asks for, run
| against a scratch cache so the detection itself is proved.
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/hr-fixture.php';
require_once __DIR__.'/../../../auth/tests/Support/auth-fixture.php';

beforeEach(function () {
    authFixtureMigrateMaster();
    AccessTenantFixture::boot();
    hrEnterTenant();
    HrDocs::bind();
});

afterEach(function () {
    HrTempFiles::cleanup();
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * Run the scenario once with the statement log attached.
 *
 * @return array{run: array<string, mixed>, queries: HrQueryLog}
 */
function hrLoggedRun(): array
{
    $queries = HrQueryLog::attach();
    $path = HrScenario::redirectLog();

    try {
        $run = HrScenario::run(new HrCapture, $queries, HrScenario::ordinary(), 'qlog');
    } finally {
        HrScenario::removeLog($path);
    }

    return ['run' => $run, 'queries' => $queries];
}

it('finds no tenant column and no tenant predicate on a new table (AC-2)', function () {
    foreach (HrQueryLog::HR_TABLES as $table) {
        expect(Schema::connection(AccessTenantFixture::connectionName())->getColumnListing($table))->not->toBe([])
            ->and(Schema::connection(AccessTenantFixture::connectionName())->hasColumn($table, 'tenant_id'))->toBeFalse($table);
    }

    ['queries' => $queries] = hrLoggedRun();

    $onHr = array_values(array_filter($queries->entries, static fn (array $entry): bool => HrQueryLog::touchesHrTable($entry['sql'])));

    fwrite(STDOUT, "\n".count($queries->entries).' statements, '.count($onHr)." on a new table\n");

    expect(count($onHr))->toBeGreaterThan(50)
        ->and(HrQueryLog::tenantPredicates($queries->entries))->toBe([]);

    // The mutation control: a real statement with a tenant column, run through a scratch HR class.
    $before = count($queries->entries);
    $queries->during(static fn () => HrScratchReader::withTenantPredicate());

    expect(HrQueryLog::tenantPredicates($queries->since($before)))->toHaveCount(1)
        // and the rule is about the new tables only
        ->and(HrQueryLog::tenantPredicates([['connection' => 'tenant', 'sql' => 'select tenant_id from tenants', 'caller' => '']]))->toBe([]);
});

it('finds no employees statement outside access and no HR table touched outside HR, with the identity read as the positive control (AC-101, D-44)', function () {
    ['queries' => $queries] = hrLoggedRun();

    $employees = array_values(array_filter($queries->entries, static fn (array $entry): bool => HrQueryLog::touchesEmployees($entry['sql'])));
    $callers = array_values(array_unique(array_map(static fn (array $entry): string => $entry['caller'], $employees)));
    sort($callers);

    fwrite(STDOUT, "\nstatements on employees: ".count($employees).', by: '.implode(', ', $callers)."\n");

    expect(HrQueryLog::crossModuleTouches($queries->entries))->toBe([])
        // D-44's positive control: the identity read is in the log, and access issued it.
        ->and(count($employees))->toBeGreaterThan(0)
        ->and($callers)->not->toBe([])
        ->and(array_values(array_filter($callers, static fn (string $caller): bool => ! str_starts_with($caller, 'Flexipos\\Access\\'))))->toBe([]);

    // Mutation 1: an HR class reading `employees` itself is reported, with its caller named.
    $before = count($queries->entries);
    $queries->during(static fn () => HrScratchReader::employees());

    $reported = HrQueryLog::crossModuleTouches($queries->since($before));

    expect($reported)->toHaveCount(1)
        ->and($reported[0])->toContain(HrScratchReader::class);

    // Mutation 2: a query against `employee_profiles` from outside HR is reported.
    $before = count($queries->entries);
    $queries->forcedCaller = 'Flexipos\\Sales\\Features\\Scratch\\ReadProfiles';
    $queries->during(static fn () => HrScratchReader::profiles());
    $queries->forcedCaller = null;

    $reported = HrQueryLog::crossModuleTouches($queries->since($before));

    expect($reported)->toHaveCount(1)
        ->and($reported[0])->toContain('Flexipos\\Sales\\Features\\Scratch\\ReadProfiles');
});

it('changes no perm_version, writes no access_log row and writes nowhere outside HR and the audit trail (AC-91)', function () {
    ['run' => $run, 'queries' => $queries] = hrLoggedRun();

    $written = [];

    foreach ($queries->entries as $entry) {
        if (HrQueryLog::isWrite($entry['sql'])) {
            $written[(string) HrQueryLog::writeTarget($entry['sql'])] = true;
        }
    }

    $tables = array_keys($written);
    sort($tables);

    fwrite(STDOUT, "\nfixture employees compared: ".count($run['perm_before']).', tables written: '.implode(', ', $tables)."\n");

    expect(count($run['perm_before']))->toBeGreaterThan(5)
        ->and($run['perm_after'])->toBe($run['perm_before'])
        ->and($run['access_log_after'])->toBe($run['access_log_before'])
        ->and(HrQueryLog::writesOutsideHr($queries->entries))->toBe([])
        // The liveness of the write scan: the scenario did write, in the four tables and the audit trail.
        ->and($tables)->toContain('audit_logs', 'departments', 'designations', 'employee_profiles', 'employee_documents');

    // Mutation 1: a real bump of one fixture employee is seen by the comparison and by the write scan.
    $victim = (string) array_key_first($run['perm_before']);
    $before = count($queries->entries);

    $queries->during(static fn () => HrSeed::connection()->table('employees')->where('id', $victim)->increment('perm_version'));

    expect(HrScenario::permVersions())->not->toBe($run['perm_before'])
        ->and(HrQueryLog::writesOutsideHr($queries->since($before)))->toHaveCount(1);

    // Mutation 2: a write to `access_log` is reported by the write scan.
    expect(HrQueryLog::writesOutsideHr([['connection' => 'tenant', 'sql' => 'insert into "access_log" ("id") values (?)', 'caller' => '']]))->toHaveCount(1);
});

it('inserts, updates and deletes no master row (AC-99)', function () {
    ['run' => $run, 'queries' => $queries] = hrLoggedRun();

    $onMaster = array_values(array_filter($queries->entries, static fn (array $entry): bool => $entry['connection'] === 'master'));

    fwrite(STDOUT, "\nmaster tables compared: ".count($run['master_before']).', master statements: '.count($onMaster)."\n");

    expect(count($run['master_before']))->toBeGreaterThan(30)
        ->and($run['master_after'])->toBe($run['master_before'])
        ->and(HrQueryLog::masterWrites($queries->entries))->toBe([]);

    // Liveness: a master read IS recorded (so zero master statements is a reading), and a master write is reported.
    $before = count($queries->entries);
    $queries->during(static fn () => DB::connection('master')->select('select 1'));

    expect($queries->since($before))->toHaveCount(1)
        ->and(HrQueryLog::masterWrites($queries->since($before)))->toBe([]);

    $before = count($queries->entries);
    $queries->during(static fn () => DB::connection('master')->table('users')->where('id', '0')->delete());

    expect(HrQueryLog::masterWrites($queries->since($before)))->toHaveCount(1);
});

/**
 * Two tenants holding the same ids with different content.
 *
 * @return array{ids: array{department: string, employee: string, document: string}, actors: array<string, string>}
 */
function hrSameIdWorld(): array
{
    $ids = [
        'department' => strtoupper((string) Str::ulid()),
        'employee' => strtoupper((string) Str::ulid()),
        'document' => strtoupper((string) Str::ulid()),
    ];

    $actors = [];

    foreach (['tenant-a' => 'A', 'tenant-b' => 'B'] as $tenant => $label) {
        AccessTenantFixture::switchTo($tenant);

        $actors[$tenant] = HrSeed::admin('same-admin');

        HrSeed::department('SAME', ['id' => $ids['department'], 'name' => "Department of {$label}"]);
        AccessSeed::employee('same-emp', ['id' => $ids['employee']]);
        HrSeed::profile($ids['employee'], ['work_email' => strtolower($label).'@example.test']);
        HrDocs::seed(app(DocumentStore::class), $ids['employee'], ['id' => $ids['document'], 'bytes' => "bytes of {$label}", 'title' => "Document of {$label}"]);
    }

    return ['ids' => $ids, 'actors' => $actors];
}

/**
 * What one tenant answers for the shared ids.
 *
 * @param  array{department: string, employee: string, document: string}  $ids
 * @param  array<string, string>  $actors
 * @return array{department: string, work_email: string, bytes: string, title: string}
 */
function hrSameIdAnswer(string $tenant, array $ids, array $actors): array
{
    AccessTenantFixture::switchTo($tenant);

    $actor = $actors[$tenant];

    $department = app(GetDepartmentHandler::class)->handle(new GetDepartment($ids['department'], $actor));
    $profile = app(GetEmployeeProfileHandler::class)->handle(new GetEmployeeProfile($ids['employee'], false, $actor));
    $download = app(DownloadEmployeeDocumentHandler::class)->handle(new DownloadEmployeeDocument($ids['document'], $actor));

    $bytes = is_resource($download->stream) ? (string) stream_get_contents($download->stream) : '';

    if (is_resource($download->stream)) {
        fclose($download->stream);
    }

    return [
        'department' => (string) $department['name'],
        'work_email' => (string) $profile['work_email'],
        'bytes' => $bytes,
        'title' => (string) HrSeed::connection()->table('employee_documents')->where('id', $ids['document'])->value('title'),
    ];
}

it('answers each tenant from its own rows when two tenants hold the same ids, A then B then A (AC-98)', function () {
    ['ids' => $ids, 'actors' => $actors] = hrSameIdWorld();

    $expected = [
        'tenant-a' => ['department' => 'Department of A', 'work_email' => 'a@example.test', 'bytes' => 'bytes of A', 'title' => 'Document of A'],
        'tenant-b' => ['department' => 'Department of B', 'work_email' => 'b@example.test', 'bytes' => 'bytes of B', 'title' => 'Document of B'],
    ];

    $first = hrSameIdAnswer('tenant-a', $ids, $actors);
    $second = hrSameIdAnswer('tenant-b', $ids, $actors);
    $third = hrSameIdAnswer('tenant-a', $ids, $actors);

    fwrite(STDOUT, "\nA: ".json_encode($first)."\nB: ".json_encode($second)."\nA: ".json_encode($third)."\n");

    expect($first)->toBe($expected['tenant-a'])
        ->and($second)->toBe($expected['tenant-b'])
        ->and($third)->toBe($expected['tenant-a']);
});

it('leaves the other tenant\'s rows untouched when one tenant writes with the same ids (AC-2 cross-tenant control)', function () {
    ['ids' => $ids, 'actors' => $actors] = hrSameIdWorld();

    $snapshot = static function (): array {
        $rows = [];

        foreach (['departments', 'employee_profiles', 'employee_documents', 'audit_logs'] as $table) {
            $rows[$table] = HrSeed::connection()->table($table)->orderBy(Schema::connection(AccessTenantFixture::connectionName())->hasColumn($table, 'id') ? 'id' : 'employee_id')->get()->map(static fn (object $row): array => (array) $row)->all();
        }

        return $rows;
    };

    AccessTenantFixture::switchTo('tenant-b');
    $before = $snapshot();

    AccessTenantFixture::switchTo('tenant-a');
    app(UpdateDepartmentHandler::class)->handle(new UpdateDepartment($ids['department'], ['name' => 'Renamed in A'], $actors['tenant-a']));
    app(DeleteEmployeeDocumentHandler::class)->handle(new DeleteEmployeeDocument($ids['document'], $actors['tenant-a']));

    expect(HrSeed::connection()->table('departments')->where('id', $ids['department'])->value('name'))->toBe('Renamed in A')
        ->and(HrSeed::connection()->table('employee_documents')->where('id', $ids['document'])->value('deleted_at'))->not->toBeNull();

    AccessTenantFixture::switchTo('tenant-b');

    expect($snapshot())->toBe($before)
        ->and(HrSeed::connection()->table('departments')->where('id', $ids['department'])->value('name'))->toBe('Department of B')
        ->and(HrSeed::connection()->table('employee_documents')->where('id', $ids['document'])->value('deleted_at'))->toBeNull();
});

it('detects a cache that is not keyed by tenant, and passes one that is (AC-98 mis-keyed cache fixture)', function () {
    ['ids' => $ids, 'actors' => $actors] = hrSameIdWorld();

    $own = [
        'tenant-a' => hrSameIdAnswer('tenant-a', $ids, $actors)['department'],
        'tenant-b' => hrSameIdAnswer('tenant-b', $ids, $actors)['department'],
    ];

    $sequence = ['tenant-a', 'tenant-b', 'tenant-a'];

    $through = static function (bool $keyedByTenant) use ($ids, $actors, $sequence): array {
        $cache = [];
        $answers = [];

        foreach ($sequence as $tenant) {
            AccessTenantFixture::switchTo($tenant);

            $key = ($keyedByTenant ? $tenant.':' : '').$ids['department'];

            $cache[$key] ??= (string) app(GetDepartmentHandler::class)->handle(new GetDepartment($ids['department'], $actors[$tenant]))['name'];
            $answers[] = $cache[$key];
        }

        return $answers;
    };

    $wanted = array_map(static fn (string $tenant): string => $own[$tenant], $sequence);

    expect($through(true))->toBe($wanted)
        // The mis-keyed cache answers B with A's department, and the comparison sees it.
        ->and($through(false))->not->toBe($wanted)
        ->and($through(false)[1])->toBe('Department of A');
});
