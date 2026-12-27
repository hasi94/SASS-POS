<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Features;

use Closure;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Tests\Support\HrCapture;
use Flexipos\Hr\Tests\Support\HrDocs;
use Flexipos\Hr\Tests\Support\HrOperations;
use Flexipos\Hr\Tests\Support\HrQueryLog;
use Flexipos\Hr\Tests\Support\HrScenario;
use Flexipos\Hr\Tests\Support\HrSeed;
use Flexipos\Hr\Tests\Support\HrTempFiles;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 plan step 23 - the scripted scenario's own guard (Ruling 12, D-50)
|--------------------------------------------------------------------------
|
| The scenario is the one body of evidence three files read: the sentinel
| scan (`HrSentinelTest`, AC-59 and AC-61), the statement scan
| (`HrQueryLogTest`, AC-2, AC-91, AC-98, AC-99, AC-101) and the audit sweep
| (`HrAuditSweepTest`). This file proves the scenario is what those files
| take it for:
|
|   - every operation in the package's own `Features` directory has a script
|     with a success path and a refusal path, printed, and a scratch slice
|     with no script is reported;
|   - every script does what it says (the success succeeds, the refusal
|     refuses for the named reason), so a scan over it is a scan over a
|     scenario that ran, not over one that failed at its first call;
|   - the forced failures persisted nothing.
|
| **AC-63 (a stated note, not a test).** The sensitive columns are stored as
| plain text in the tenant database, access-controlled and redacted from
| every log, and are NOT application-encrypted (D-16). That is a decision, not
| a gap: nothing in this file or its siblings asserts encryption, and `qa`
| must not file its absence. The owner question is Open question 5.
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/hr-fixture.php';

beforeEach(function () {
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
 * @return list<string>
 */
function hrScenarioSlices(): array
{
    return array_map(static fn (array $operation): string => $operation['slice'], HrOperations::all());
}

it('has a script with a success path and a refusal path for every operation, printed (D-50)', function () {
    $world = HrScenario::world('guard');
    $scripts = HrScenario::scripts($world, HrScenario::ordinary());
    $slices = hrScenarioSlices();

    foreach (HrScenario::order($slices) as $slice) {
        $script = $scripts[$slice] ?? null;

        fwrite(STDOUT, sprintf(
            "\n%-26s success: %-3s refusal: %-3s expects %s%s",
            $slice,
            ($script['success'] ?? null) instanceof Closure ? 'yes' : 'NO',
            ($script['refusal'] ?? null) instanceof Closure ? 'yes' : 'NO',
            isset($script['reason']) ? $script['reason']->value : '(none)',
            ($script['carrier'] ?? false) ? ' [the sensitive carrier]' : '',
        ));
    }

    fwrite(STDOUT, "\n".count($slices).' operations, '.count($scripts)." scripts\n");

    expect($slices)->not->toBe([])
        ->and(HrScenario::unscripted($slices, $scripts))->toBe([])
        // And no script names a slice that is not in the directory.
        ->and(array_values(array_diff(array_keys($scripts), $slices)))->toBe([])
        // Exactly one script is the permitted carrier of the sensitive values.
        ->and(array_keys(array_filter($scripts, static fn (array $script): bool => $script['carrier'])))->toBe(['GetEmployeeProfile']);
});

it('reports a scratch slice that has no script, and a script that has no refusal path (the mutation controls)', function () {
    $world = HrScenario::world('mutation');
    $scripts = HrScenario::scripts($world, HrScenario::ordinary());

    $slices = [...hrScenarioSlices(), 'ScratchSlice'];

    expect(HrScenario::unscripted($slices, $scripts))->toBe(['ScratchSlice has no script with a success and a refusal path']);

    $broken = $scripts;
    $broken['CreateDepartment'] = ['success' => $scripts['CreateDepartment']['success']];

    expect(HrScenario::unscripted(hrScenarioSlices(), $broken))->toBe(['CreateDepartment has no script with a success and a refusal path']);
});

it('runs every script to its stated outcome, success and refusal, and prints the table', function () {
    $log = HrQueryLog::attach();
    $capture = new HrCapture;

    $run = HrScenario::run($capture, $log, HrScenario::ordinary(), 'run');

    $off = [];

    foreach ($run['records'] as $record) {
        fwrite(STDOUT, sprintf("\n%-9s %-52s %s", $record['kind'], $record['label'], $record['outcome']));

        if ($record['outcome'] !== $record['expected']) {
            $off[] = "{$record['label']}: expected {$record['expected']}, got {$record['outcome']}";
        }
    }

    fwrite(STDOUT, "\n".count($run['records']).' calls, statements recorded: '.count($log->entries)."\n");

    expect($run['records'])->not->toBe([])
        ->and($off)->toBe([])
        ->and(count($log->entries))->toBeGreaterThan(0);

    // Every operation is covered by at least one success and one refusal record.
    $labels = array_column($run['records'], 'label');

    foreach (hrScenarioSlices() as $slice) {
        expect($labels)->toContain($slice.' success', $slice.' refusal');
    }
});

it('persists nothing for the forced failures: no profile, no row and no audit row (AC-79)', function () {
    $log = HrQueryLog::attach();

    $run = HrScenario::run(new HrCapture, $log, HrScenario::ordinary(), 'forced');
    $world = $run['world'];

    expect(HrSeed::connection()->table('employee_profiles')->where('employee_id', $world['fresh2'])->count())->toBe(0)
        ->and(HrSeed::connection()->table('employee_documents')->where('title', 'Never kept')->count())->toBe(0)
        ->and(HrSeed::connection()->table('audit_logs')->where('subject_id', $world['fresh2'])->count())->toBe(0)
        // The same operations succeeded where they were not forced to fail.
        ->and(HrSeed::connection()->table('employee_profiles')->where('employee_id', $world['fresh'])->count())->toBe(1);
});
