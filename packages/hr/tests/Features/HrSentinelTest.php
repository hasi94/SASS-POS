<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Features;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Features\GetDepartment\GetDepartment;
use Flexipos\Hr\Features\GetDepartment\GetDepartmentHandler;
use Flexipos\Hr\Tests\Support\HrCapture;
use Flexipos\Hr\Tests\Support\HrDocs;
use Flexipos\Hr\Tests\Support\HrQueryLog;
use Flexipos\Hr\Tests\Support\HrScenario;
use Flexipos\Hr\Tests\Support\HrSeed;
use Flexipos\Hr\Tests\Support\HrTempFiles;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 plan step 23 - AC-59 and AC-61: the sentinel capture harness
|--------------------------------------------------------------------------
|
| **Nothing here is a textual search of source.** Every claim is about bytes a
| running scenario actually produced: rows read back out of both live
| databases, a log file the framework's own LogManager wrote, the messages of
| exceptions the handlers really threw, the values the operations really
| returned and the statements the connections really executed.
|
| **The baseline run comes first** (control ii): the whole scenario runs once
| with ordinary values, every sink is captured, and the sentinels are chosen as
| the first candidate set that appears nowhere in that capture, in any form.
| The baseline is kept and asserted, so "the sentinel is absent" is known to
| mean something. Nothing is reset between the two runs: the baseline's rows
| stay and are scanned again.
|
| **Six sink kinds, each with its own positive control** (control i), each
| planted through a real writer and found in exactly its own sink: a real
| audit row (the deliberate leak into `audit_logs.after` is control iv), a real
| `Log::error()`, a real thrown exception, a real read of a row holding the
| value, a real statement on a token table, and a refusal that echoes a
| filter value.
|
| **The single exception.** The sixteen sensitive `employee_profiles` columns
| store the values by design; they are not scanned but checked, and each
| sentinel must be there (so the scenario provably wrote them) and in the one
| permitted carrier, the sensitive detail result.
|
| **Stated and not tested** (AC-59's residuals): URL, query-string and
| web-server logging belong to the route task, and a short value that equals
| other legitimate digits cannot be told apart, which the 12-character
| sentinel mitigates.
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
 * Run the scenario and fill every sink of one capture, including the log and
 * the databases as they stand afterwards.
 *
 * @param  array<string, string>  $values
 * @return array{world: array<string, string>, records: list<array{label: string, kind: string, expected: string, outcome: string, hr_statements: int}>, log: string, scan: array{tables: list<string>, columns: int, cells: int, text: array<string, string>, exempt: string}}
 */
function hrSentinelRun(HrCapture $capture, HrQueryLog $queries, array $values, string $suffix): array
{
    $path = HrScenario::redirectLog();

    try {
        $run = HrScenario::run($capture, $queries, $values, $suffix);
        $log = HrScenario::readLog($path);
    } finally {
        HrScenario::removeLog($path);
    }

    $capture->add('log', $log);

    $scan = HrScenario::scanDatabases();

    foreach ($scan['text'] as $table => $text) {
        $capture->add('db.'.$table, $text);
    }

    return ['world' => $run['world'], 'records' => $run['records'], 'log' => $log, 'scan' => $scan];
}

/**
 * The sinks a sentinel must be absent from: everything but the one permitted carrier.
 *
 * @return list<string>
 */
function hrScannedSinks(HrCapture $capture): array
{
    return array_values(array_diff($capture->sinkNames(), ['carrier']));
}

it('finds no sentinel in any sink, over values the baseline run proved free (AC-59)', function () {
    $queries = HrQueryLog::attach();

    // ---- the baseline run, first, with no sentinel in it at all ----
    $baseline = new HrCapture;
    hrSentinelRun($baseline, $queries, HrScenario::ordinary(), 'base');

    $baselineText = '';

    foreach ($baseline->sinkNames() as $sink) {
        $baselineText .= $baseline->text($sink);
    }

    $sentinels = [];

    for ($attempt = 0; $attempt < 50; $attempt++) {
        $candidate = HrScenario::sentinels($attempt);

        if (HrCapture::labelsIn($baselineText, $candidate) === []) {
            $sentinels = $candidate;

            break;
        }
    }

    expect($sentinels)->not->toBe([])
        ->and(array_keys($sentinels))->toBe(HrScenario::FIELDS)
        ->and(count(array_unique($sentinels)))->toBe(8)
        ->and(HrCapture::labelsIn($baselineText, $sentinels))->toBe([])
        ->and($baseline->find($sentinels))->toBe([]);

    foreach ($sentinels as $value) {
        expect(strlen($value))->toBeGreaterThanOrEqual(12);
    }

    // ---- the real run, on the same two databases ----
    $outboxBefore = HrSeed::connection()->table('outbox_events')->count();

    $capture = new HrCapture;
    $run = hrSentinelRun($capture, $queries, $sentinels, 'real');

    $scan = $run['scan'];

    // The domain, printed: an empty scan reports no hits just as convincingly.
    fwrite(STDOUT, "\nscanned ".count($scan['tables']).' tables, '.$scan['columns'].' columns, '.$scan['cells'].' cells'
        ."\nsinks: ".implode(', ', array_filter(hrScannedSinks($capture), static fn (string $sink): bool => ! str_starts_with($sink, 'db.'))).' and the tables above'
        ."\ncalls: ".count($run['records']).', log bytes: '.strlen($run['log'])."\n");

    expect(count($scan['tables']))->toBeGreaterThan(40)
        ->and($scan['columns'])->toBeGreaterThan(200)
        ->and($scan['cells'])->toBeGreaterThan(100)
        ->and($scan['tables'])->toContain('tenant.employee_profiles', 'tenant.audit_logs', 'tenant.outbox_events', 'tenant.access_log', 'master.refresh_tokens', 'master.login_history', 'master.security_events');

    // Every call did what the scenario says it does, so the scan is over a run that happened.
    $off = [];

    foreach ($run['records'] as $record) {
        if ($record['outcome'] !== $record['expected']) {
            $off[] = "{$record['label']}: expected {$record['expected']}, got {$record['outcome']}";
        }
    }

    expect($off)->toBe([]);

    // Sinks 1 to 4: the databases, the log, the exceptions and the returned values.
    expect($capture->find($sentinels, hrScannedSinks($capture)))->toBe([]);

    // The liveness of those scans: the sinks are not empty, and the values did flow.
    expect(strlen($capture->text('returned')))->toBeGreaterThan(1000)
        ->and(strlen($capture->text('exceptions')))->toBeGreaterThan(500)
        ->and(strtoupper($run['log']))->toContain('ERROR')
        ->and(HrCapture::labelsIn($capture->text('carrier'), $sentinels))->toBe(HrScenario::FIELDS)
        // The sixteen sensitive columns hold them: the one expected exception, checked, not scanned.
        ->and(HrCapture::labelsIn($scan['exempt'], $sentinels))->toBe(HrScenario::FIELDS);

    // Sink 5: no token, session or key table was read or written, and the log saw statements.
    expect(count($queries->entries))->toBeGreaterThan(500)
        ->and(HrQueryLog::tokenTouches($queries->entries))->toBe([]);

    // Sink 6: a sensitive value offered as a filter is refused `validation` before any HR statement and not echoed.
    $filters = array_values(array_filter($run['records'], static fn (array $record): bool => $record['kind'] === 'filter'));

    expect(count($filters))->toBe(10);

    foreach ($filters as $record) {
        expect($record['outcome'])->toBe('refused:validation', $record['label'])
            ->and($record['hr_statements'])->toBe(0, $record['label']);
    }

    expect(strlen($capture->text('filter_refusals')))->toBeGreaterThan(300)
        ->and($capture->find($sentinels, ['filter_refusals']))->toBe([]);

    // AC-61: the scenario wrote no event at all, so none can carry a sensitive value.
    expect(HrSeed::connection()->table('outbox_events')->count())->toBe($outboxBefore)
        ->and($outboxBefore)->toBe(0);

    // The forced failures left nothing behind.
    expect(HrSeed::connection()->table('employee_profiles')->where('employee_id', $run['world']['fresh2'])->count())->toBe(0);
});

it('detects a planted value in each of the six sink kinds, and in no other sink (the controls)', function () {
    $s = HrScenario::sentinels(7)['nic'];
    $actor = HrSeed::admin('control-admin');
    $department = HrSeed::department('CTL-1');

    $queries = HrQueryLog::attach();

    $databases = static function (HrCapture $capture): void {
        foreach (HrScenario::scanDatabases()['text'] as $table => $text) {
            $capture->add('db.'.$table, $text);
        }
    };

    // 1 + control iv: a deliberate leak into audit_logs.after, written by the real audit writer.
    $capture = new HrCapture;
    app(AuditTrail::class)->record('hr', $actor, 'department_updated', 'department', $department, null, ['leak' => $s]);
    $databases($capture);

    expect($capture->find(['nic' => $s]))->toBe(['db.tenant.audit_logs<-nic']);

    // 2: a real error-level log line.
    $capture = new HrCapture;
    $path = HrScenario::redirectLog();

    try {
        Log::error('a handler logged '.$s);
        $capture->add('log', HrScenario::readLog($path));
    } finally {
        HrScenario::removeLog($path);
    }

    expect($capture->find(['nic' => $s]))->toBe(['log<-nic']);

    // 3: a real thrown exception's message.
    $capture = new HrCapture;

    try {
        throw new RuntimeException('failed for '.$s);
    } catch (RuntimeException $thrown) {
        $capture->add('exceptions', HrScenario::describe($thrown));
    }

    expect($capture->find(['nic' => $s]))->toBe(['exceptions<-nic']);

    // 4: a value returned by an operation, read from a row that holds it.
    $capture = new HrCapture;
    $leaky = HrSeed::department('CTL-2', ['name' => $s]);

    $capture->add('returned', HrScenario::flatten(app(GetDepartmentHandler::class)->handle(new GetDepartment($leaky, $actor))));

    expect($capture->find(['nic' => $s]))->toBe(['returned<-nic']);

    // 5: a statement on a token table, on the master connection, in the statement log.
    $before = count($queries->entries);
    $queries->during(static fn () => DB::connection('master')->table('refresh_tokens')->count());

    expect(HrQueryLog::tokenTouches($queries->since($before)))->toHaveCount(1);

    // 6: a refusal that echoes the filter value it was offered.
    $capture = new HrCapture;
    $capture->add('filter_refusals', HrScenario::describe(HrRefused::validation('nic', 'No employee has the nic '.$s.'.')));

    expect($capture->find(['nic' => $s]))->toBe(['filter_refusals<-nic']);
});

it('also finds the URL-encoded, JSON-escaped and reversed forms of a value (control iii)', function () {
    $plain = 'SNTL/NIC 7F3A91C2BD@x.test';
    $forms = HrCapture::forms($plain);

    expect($forms)->toContain($plain)
        ->and($forms)->toContain(rawurlencode($plain))
        ->and($forms)->toContain(urlencode($plain))
        ->and($forms)->toContain(strrev($plain))
        ->and($forms)->toContain('SNTL\\/NIC 7F3A91C2BD@x.test');

    foreach ($forms as $form) {
        $capture = new HrCapture;
        $capture->add('somewhere', 'prefix '.$form.' suffix');

        expect($capture->find(['value' => $plain]))->toBe(['somewhere<-value']);
    }

    // And a value shorter than twelve characters is not a sentinel at all.
    expect(fn () => HrCapture::forms('short'))->toThrow(InvalidArgumentException::class);
});

it('detects a scratch event carrying a sentinel in outbox_events (AC-61)', function () {
    $s = HrScenario::sentinels(9)['passport_no'];

    HrSeed::connection()->table('outbox_events')->insert([
        'id' => strtoupper((string) Str::ulid()),
        'type' => 'hr.scratch',
        'aggregate_type' => 'employee_profile',
        'aggregate_id' => strtoupper((string) Str::ulid()),
        'payload' => json_encode(['passport_no' => $s]),
        'occurred_at' => HrSeed::NOW,
    ]);

    $capture = new HrCapture;

    foreach (HrScenario::scanDatabases()['text'] as $table => $text) {
        $capture->add('db.'.$table, $text);
    }

    expect($capture->find(['passport_no' => $s]))->toBe(['db.tenant.outbox_events<-passport_no']);
});
