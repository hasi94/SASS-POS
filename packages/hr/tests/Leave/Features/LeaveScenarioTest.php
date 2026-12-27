<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Features;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Tests\Leave\Support\LeaveMatrix;
use Flexipos\Hr\Tests\Leave\Support\LeaveOperations;
use Flexipos\Hr\Tests\Leave\Support\LeaveScenario;
use Flexipos\Hr\Tests\Leave\Support\LeaveSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-044 plan step 9 (grown at step 17) - the scenario that runs every leave
| operation to success and to a refusal
|--------------------------------------------------------------------------
|
| The query-log, audit and no-side-effect sweeps of step 17 run these scripts.
| Before any of them can be trusted, the scripts must cover the operations
| directory exactly (a slice added without a script, and a script with no slice,
| are both reported), each success script must succeed, and each refusal script
| must be refused for the reason it names and write nothing.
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
 * Row counts of the five leave tables and the audit table.
 *
 * @return array<string, int>
 */
function leaveScenarioCounts(): array
{
    $counts = [];

    foreach (['leave_types', 'leave_requests', 'leave_request_days', 'leave_ledger_entries', 'leave_balances', 'audit_logs'] as $table) {
        $counts[$table] = LeaveSeed::count($table);
    }

    return $counts;
}

it('scripts every operation in the directory and no other (AC-2)', function () {
    $scripts = LeaveScenario::scripts();

    fwrite(STDOUT, "\nscripted operations (".count($scripts).'): '.implode(', ', array_keys($scripts))."\n");

    expect($scripts)->not->toBe([])
        ->and(LeaveScenario::missing(LeaveOperations::all(), $scripts))->toBe([]);
});

it('reports a scratch operation with no script and a script with no operation (the mutation control)', function () {
    $scratch = LeaveOperations::describe('ScratchNoScript', new class
    {
        public const PERMISSION = 'hr.leave.view';
    });

    $problems = LeaveScenario::missing([...LeaveOperations::all(), $scratch], LeaveScenario::scripts());

    expect($problems)->toBe(['ScratchNoScript has no scenario script'])
        ->and(LeaveScenario::missing(LeaveOperations::all(), LeaveScenario::scripts() + ['ScratchOrphan' => []]))->toBe(['ScratchOrphan is scripted but is no operation']);
});

it('runs each success script to success, as an actor holding every key', function (string $slice) {
    $actor = LeaveSeed::admin();
    $targets = LeaveMatrix::targets();

    LeaveScenario::scripts()[$slice]['success']($actor, $targets);

    expect(true)->toBeTrue();
})->with(fn () => array_keys(LeaveScenario::scripts()));

it('runs each refusal script to the reason it names, writing nothing', function (string $slice) {
    $actor = LeaveSeed::admin();
    $targets = LeaveMatrix::targets();

    [$reason, $script] = LeaveScenario::scripts()[$slice]['refusal'];

    $before = leaveScenarioCounts();

    HrRefusals::expect($reason, fn () => $script($actor, $targets), $slice);

    expect(leaveScenarioCounts())->toBe($before);
})->with(fn () => array_keys(LeaveScenario::scripts()));

it('names, for every operation, the refusal its script is expected to raise among the refusals its handler declares', function () {
    foreach (LeaveOperations::all() as $operation) {
        [$reason] = LeaveScenario::scripts()[$operation['slice']]['refusal'];

        expect([$operation['slice'] => in_array($reason, $operation['refusals'], true)])->toBe([$operation['slice'] => true]);
    }
});
