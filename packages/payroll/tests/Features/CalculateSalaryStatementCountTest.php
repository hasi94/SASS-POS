<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Features;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Organization\EffectiveSettings;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use Illuminate\Database\Events\QueryExecuted;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-050 step L3 - what one calculation costs (T-048 AC-59, AC-6.a, AC-58.a;
| T-050 R-4 / D-55)
|--------------------------------------------------------------------------
|
| Payroll's own statements are pinned: four with a structure, three without.
| The settings contract's statements are its own: they are separated by a
| counting decorator, checked equal across histories and only recorded.
*/

uses(TestCase::class);

beforeEach(function () {
    PayrollWorld::boot();
});

afterEach(function () {
    PayrollWorld::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * One calculation measured: the settings calls, the statements inside them, Payroll's own (everything else after the
 * permission check) and their sum.
 *
 * @return array{calls: int, settings: int, own: int, total: int, refused: ?string}
 */
function cscMeasure(string $employee, string $date): array
{
    $reader = PayrollWorld::salaryReader();
    // A request with no fields stops right after the permission check.
    $permission = count(PayrollWorld::capture(fn () => PayrollOps::refusal(fn () => PayrollOps::calculate([], $reader)))['statements']);
    $seen = new class
    {
        public int $statements = 0;

        public int $calls = 0;

        public int $inSettings = 0;

        public bool $recording = true;
    };
    $name = AccessTenantFixture::connectionName();

    app('events')->listen(QueryExecuted::class, static function (QueryExecuted $executed) use ($seen, $name): void {
        if ($seen->recording && $executed->connectionName === $name) {
            $seen->statements++;
        }
    });

    $delegate = app(EffectiveSettings::class);
    app()->instance(EffectiveSettings::class, new class($delegate, $seen) implements EffectiveSettings
    {
        public function __construct(private readonly EffectiveSettings $delegate, private readonly object $seen) {}

        public function valuesAt(array $keys, ?string $branchId, ?string $terminalId): array
        {
            $before = $this->seen->statements;
            $values = $this->delegate->valuesAt($keys, $branchId, $terminalId);
            $this->seen->calls++;
            $this->seen->inSettings += $this->seen->statements - $before;

            return $values;
        }
    });

    try {
        $refusal = PayrollOps::refusal(fn () => PayrollOps::calculate(['employee_id' => $employee, 'date' => $date], $reader));
    } finally {
        $seen->recording = false;
        app()->instance(EffectiveSettings::class, $delegate);
    }

    return [
        'calls' => $seen->calls,
        'settings' => $seen->inSettings,
        'own' => $seen->statements - $permission - $seen->inSettings,
        'total' => $seen->statements - $permission,
        'refused' => $refusal[0] ?? null,
    ];
}

/**
 * An employee with this many assignment and override rows on a structure of this many lines (none when 0).
 */
function cscEmployee(string $code, int $rows, int $lines): string
{
    $employee = PayrollSeed::employee($code);
    $structure = $lines === 0 ? null : PayrollSeed::structure(strtoupper($code));

    for ($line = 0; $line < $lines; $line++) {
        PayrollSeed::line((string) $structure, PayrollSeed::component(strtoupper($code).'-'.$line));
    }

    $override = PayrollSeed::component(strtoupper($code).'-X');

    for ($revision = 1; $revision <= $rows; $revision++) {
        PayrollSeed::assignment($employee, ['revision' => $revision, 'salary_structure_id' => $structure]);
        PayrollSeed::override($employee, $override, ['revision' => $revision]);
    }

    return $employee;
}

it('costs Payroll four statements with a structure and three without, whatever the history and the line count (AC-59, R-4)', function (bool $structured, int $expected) {
    $cases = $structured
        ? ['1 row, 1 line' => [1, 1], '200 rows, 1 line' => [200, 1], '1 row, 50 lines' => [1, 50]]
        : ['1 row' => [1, 0], '200 rows' => [200, 0]];
    $measured = [];
    $number = 0;

    foreach ($cases as $label => [$rows, $lines]) {
        $measured[$label] = cscMeasure(cscEmployee('csc'.$number++, $rows, $lines), '2026-06-30');
    }

    fwrite(STDOUT, "\ncalculation statements: ".json_encode($measured)."\n");

    expect(array_column($measured, 'own'))->toBe(array_fill(0, count($cases), $expected))
        ->and(array_unique(array_column($measured, 'total')))->toHaveCount(1)
        ->and(array_column($measured, 'calls'))->toBe(array_fill(0, count($cases), 1))
        ->and(array_filter(array_column($measured, 'refused')))->toBe([]);
})->with([
    'with a structure' => [true, 4],
    'without one' => [false, 3],
]);

it('asks no setting, and reads two statements, when no salary is in force (AC-58.a)', function () {
    $measured = cscMeasure(cscEmployee('csc-none', 1, 1), '2025-12-31');

    expect($measured)->toBe(['calls' => 0, 'settings' => 0, 'own' => 2, 'total' => 2, 'refused' => 'no_salary_in_force']);
});
