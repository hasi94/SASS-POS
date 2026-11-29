<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Features;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceMatrix;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceOperations;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceScenario;
use Flexipos\Hr\Tests\Attendance\Support\AttendanceSeed;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan steps 10 and 20 - the scenario scripts (AC-2, AC-72, AC-75)
|--------------------------------------------------------------------------
|
| Every operation has a success script and a refusal script. This test proves
| the scripts are what they say: each success succeeds, each refusal is the
| reason it names and leaves no audit row and no row of any attendance table
| behind, and the directory and the scripts name the same operations (a scratch
| operation with no script is reported).
*/

uses(TestCase::class);

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * Row counts of the seven attendance tables.
 *
 * @return array<string, int>
 */
function attScenarioCounts(): array
{
    $counts = [];

    foreach (['shifts', 'shift_assignments', 'attendance_records', 'attendance_record_voids', 'attendance_corrections', 'attendance_days', 'overtime_records', 'audit_logs'] as $table) {
        $counts[$table] = AttendanceSeed::count($table);
    }

    return $counts;
}

it('scripts every operation in the directory and no other (AC-2, AC-75)', function () {
    $scripts = AttendanceScenario::scripts();

    fwrite(STDOUT, "\nscripted operations (".count($scripts).'): '.implode(', ', array_keys($scripts))."\n");

    expect($scripts)->not->toBe([])
        ->and(AttendanceScenario::missing(AttendanceOperations::all(), $scripts))->toBe([]);
});

it('reports a scratch operation with no script and a script with no operation (the mutation control)', function () {
    $scratch = AttendanceOperations::describe('ScratchNoScript', new class
    {
        public const PERMISSION = 'hr.shifts.view';
    });

    $problems = AttendanceScenario::missing([...AttendanceOperations::all(), $scratch], AttendanceScenario::scripts());

    expect($problems)->toBe(['ScratchNoScript has no scenario script'])
        ->and(AttendanceScenario::missing(AttendanceOperations::all(), AttendanceScenario::scripts() + ['ScratchOrphan' => []]))->toBe(['ScratchOrphan is scripted but is no operation']);
});

it('runs each success script to success, as an actor holding every key', function (string $slice) {
    $actor = AttendanceSeed::admin();
    $targets = AttendanceMatrix::targets();

    AttendanceScenario::scripts()[$slice]['success']($actor, $targets);

    expect(true)->toBeTrue();
})->with(fn () => array_keys(AttendanceScenario::scripts()));

it('runs each refusal script to the reason it names, writing nothing', function (string $slice) {
    $actor = AttendanceSeed::admin();
    $targets = AttendanceMatrix::targets();

    [$reason, $script] = AttendanceScenario::scripts()[$slice]['refusal'];

    $before = attScenarioCounts();

    HrRefusals::expect($reason, fn () => $script($actor, $targets), $slice);

    expect(attScenarioCounts())->toBe($before);
})->with(fn () => array_keys(AttendanceScenario::scripts()));
