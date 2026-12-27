<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Features;

use DateTimeImmutable;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Exceptions\PayrollRefused;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use Flexipos\Payroll\Tests\Support\SalaryReference;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-050 step M2 - every past date stays reproducible (T-048 AC-57, AC-61;
| T-050 R-3 / D-54)
|--------------------------------------------------------------------------
|
| Every (employee, date) pair is compared with the independent reference, then
| recomputed after each later change and compared with what it was: every date
| after an undated change, the dates before it after a dated one. A component
| rename alone may move a line's `name`; nothing may move anything else.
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
 * @param  list<string>  $employees
 * @param  list<string>  $dates
 * @param  callable(string, string): ?array<string, mixed>  $resolve
 * @return array<string, array<string, mixed>|null> keyed by `employee date`
 */
function srsAll(array $employees, array $dates, callable $resolve): array
{
    $results = [];

    foreach ($employees as $employee) {
        foreach ($dates as $date) {
            $results[$employee.' '.$date] = $resolve($employee, $date);
        }
    }

    return $results;
}

/**
 * The keys whose two results differ; with `$exceptNames` the line names are left out of both, and nothing else is.
 *
 * @param  array<string, array<string, mixed>|null>  $expected
 * @param  array<string, array<string, mixed>|null>  $actual
 * @return list<string>
 */
function srsDifferences(array $expected, array $actual, bool $exceptNames = false): array
{
    $strip = static function (?array $result) use ($exceptNames): ?array {
        if ($result !== null && $exceptNames) {
            $result['lines'] = array_map(static function (array $line): array {
                unset($line['name']);

                return $line;
            }, $result['lines']);
        }

        return $result;
    };

    return array_values(array_filter(
        array_keys($expected),
        static fn (string $key): bool => $strip($expected[$key]) !== $strip($actual[$key] ?? null),
    ));
}

/**
 * The calculation operation as a resolver: null when no salary is in force.
 *
 * @return array<string, mixed>|null
 */
function srsOperation(string $employee, string $date): ?array
{
    try {
        return PayrollOps::calculate(['employee_id' => $employee, 'date' => $date], PayrollWorld::salaryReader())->toArray();
    } catch (PayrollRefused $refusal) {
        expect($refusal->reason->value)->toBe('no_salary_in_force');

        return null;
    }
}

/**
 * Two employees, three components and two structures, with corrections, a future raise, a structure change, a
 * cleared override and a component the structure lacks, all through the real operations.
 *
 * @return array{employees: list<string>, structures: list<string>, transport: string, meal: string, epf: string}
 */
function srsWorld(): array
{
    $actor = PayrollWorld::everything();
    $component = static fn (string $code, array $more = []): string => PayrollOps::createComponent(PayrollOps::componentBody(['code' => $code, 'name' => $code, ...$more]), $actor)->view->componentId;
    $transport = $component('TRANSPORT');
    $meal = $component('MEAL', ['is_taxable' => false]);
    $epf = $component('EPF', ['kind' => 'deduction', 'calculation' => 'percent_of_basic', 'is_taxable' => false]);
    $structures = [];

    foreach (['OFFICE' => [[$transport, 'amount', '1000.55'], [$epf, 'percent', '8']], 'FIELD' => [[$transport, 'amount', '1500'], [$epf, 'percent', '7.5']]] as $code => $lines) {
        $structure = PayrollOps::createStructure(PayrollOps::structureBody(['code' => $code]), $actor)->view->structureId;
        PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => array_map(static fn (array $line): array => ['component_id' => $line[0], $line[1] => $line[2]], $lines)], $actor);
        $structures[] = $structure;
    }

    $one = PayrollSeed::employee('srs-one');
    $two = PayrollSeed::employee('srs-two');

    foreach ([
        [$one, '2026-01-01', '100000.55', $structures[0]], [$one, '2026-01-01', '100100.55', $structures[0]],
        [$one, '2026-08-01', '100100.55', $structures[1]], [$one, '2027-04-01', '120000', $structures[1]],
        [$two, '2026-03-01', '5000.25', null], [$two, '2026-10-01', '5500', $structures[0]],
    ] as [$employee, $from, $basic, $structure]) {
        PayrollOps::assignSalary(PayrollOps::assignmentBody($employee, ['effective_from' => $from, 'basic_salary' => $basic, 'salary_structure_id' => $structure]), $actor);
    }

    foreach ([
        [$one, $transport, '2026-05-01', ['amount' => '1200']], [$one, $transport, '2026-05-01', ['amount' => '1250.25']],
        [$one, $transport, '2026-11-01', ['clear' => true]], [$one, $meal, '2026-06-01', ['amount' => '333.33']],
        [$two, $meal, '2026-04-01', ['amount' => '250']],
    ] as [$employee, $overridden, $from, $value]) {
        PayrollOps::setOverride(PayrollOps::overrideBody($employee, $overridden, ['effective_from' => $from, ...$value]), $actor);
    }

    return ['employees' => [$one, $two], 'structures' => $structures, 'transport' => $transport, 'meal' => $meal, 'epf' => $epf];
}

/**
 * The first of each month from December 2025 to January 2028, and the day before each.
 *
 * @return list<string>
 */
function srsDates(): array
{
    $dates = [];

    for ($month = new DateTimeImmutable('2025-12-01'); $month->format('Y-m') <= '2028-01'; $month = $month->modify('+1 month')) {
        $dates[] = $month->modify('-1 day')->format('Y-m-d');
        $dates[] = $month->format('Y-m-d');
    }

    return $dates;
}

it('equals the reference on every employee and date, and stays so through every later change (AC-57, AC-61)', function () {
    $world = srsWorld();
    $actor = PayrollWorld::everything();
    ['employees' => $employees, 'transport' => $transport, 'meal' => $meal, 'epf' => $epf, 'structures' => $structures] = $world;
    PayrollSeed::connection()->table('employees')->where('id', $employees[1])->update(['deleted_at' => PayrollSeed::NOW]);
    $dates = srsDates();
    $reference = static fn (string $employee, string $date): ?array => (new SalaryReference)->calculate($employee, $date);

    $baseline = srsAll($employees, $dates, srsOperation(...));
    $pairs = count($baseline);
    fwrite(STDOUT, "\nreproducibility (employee, date) pairs: {$pairs}, with a salary: ".count(array_filter($baseline))."\n");

    expect($pairs)->toBeGreaterThan(90)
        ->and(count(array_filter($baseline)))->toBeGreaterThan(60)
        ->and(srsDifferences(srsAll($employees, $dates, $reference), $baseline))->toBe([]);

    // The two changes dated 2027-10-01 may move that date and every later one; every other change moves no date at all.
    $dated = ['a later assignment', 'a later override'];
    $later = [
        'a later assignment' => fn () => PayrollOps::assignSalary(PayrollOps::assignmentBody($employees[0], ['effective_from' => '2027-10-01', 'basic_salary' => '130000']), $actor),
        'a later override' => fn () => PayrollOps::setOverride(PayrollOps::overrideBody($employees[0], $meal, ['effective_from' => '2027-10-01', 'amount' => '1']), $actor),
        'a component rename' => fn () => PayrollOps::updateComponent($transport, ['name' => 'Travel'], $actor),
        'a component deactivation' => fn () => PayrollOps::deactivateComponent($meal, $actor),
        'a new structure' => fn () => PayrollOps::createStructure(PayrollOps::structureBody(['code' => 'NEW']), $actor),
        'a clone' => fn () => PayrollOps::cloneStructure(['structure_id' => PayrollOps::ulid(), 'source_structure_id' => $structures[0], 'code' => 'SPARE', 'name' => 'Spare'], $actor),
        'a replacement of an unassigned structure' => function () use ($actor, $epf): void {
            $spare = (string) PayrollSeed::connection()->table('salary_structures')->where('code', 'SPARE')->value('id');
            PayrollOps::replaceLines(['structure_id' => $spare, 'lines' => [['component_id' => $epf, 'percent' => '1']]], $actor);
        },
        'a structure rename' => fn () => PayrollOps::updateStructure($structures[0], ['name' => 'Head office'], $actor),
        'a structure deactivation' => fn () => PayrollOps::deactivateStructure($structures[0], $actor),
    ];

    foreach ($later as $step => $change) {
        $change();
        $now = srsAll($employees, $dates, srsOperation(...));
        $renamed = $step === 'a component rename';
        $expected = in_array($step, $dated, true)
            ? array_filter($baseline, static fn (string $key): bool => substr($key, -10) < '2027-10-01', ARRAY_FILTER_USE_KEY)
            : $baseline;

        expect(srsDifferences($expected, $now, $renamed))->toBe([], $step)
            ->and(srsDifferences(srsAll($employees, $dates, $reference), $now))->toBe([], $step.': against the reference');

        if ($renamed) {
            // The exclusion is used: the names did move.
            expect(srsDifferences($expected, $now))->not->toBe([]);
        }

        $baseline = $now;
    }

    // Control: the row dated 2027-10-01 altered behind the operations. The reference reads the same altered row and
    // sees nothing; the comparison with what was, over every date, reports exactly that date onwards.
    PayrollSeed::connection()->table('employee_salary_assignments')->where('employee_id', $employees[0])->where('effective_from', '2027-10-01')->update(['basic_salary' => '1.0000']);
    $altered = srsAll($employees, $dates, srsOperation(...));
    $fromThen = array_values(array_filter(array_keys($baseline), static fn (string $key): bool => str_starts_with($key, $employees[0].' ') && substr($key, -10) >= '2027-10-01'));

    expect($fromThen)->not->toBe([])
        ->and(srsDifferences(srsAll($employees, $dates, $reference), $altered))->toBe([])
        ->and(srsDifferences($baseline, $altered))->toBe($fromThen);
});

it('reports each broken rule of a resolution, and each change the name exclusion may not hide (controls, AC-57, AC-61, R-3)', function () {
    $employees = srsWorld()['employees'];
    $dates = srsDates();
    $actual = srsAll($employees, $dates, srsOperation(...));

    $latestRow = new class extends SalaryReference
    {
        public function pickAssignment(array $rows, string $date): ?array
        {
            return parent::pickAssignment($rows, $date) === null ? null : parent::pickAssignment($rows, '9999-12-31');
        }
    };
    $noClear = new class extends SalaryReference
    {
        public function pickOverride(array $rows, string $date): ?array
        {
            return parent::pickOverride(array_values(array_filter($rows, static fn (array $row): bool => $row['amount'] !== null || $row['percent'] !== null)), $date);
        }
    };
    $added = new class extends SalaryReference
    {
        protected function applyOverride(?array $mapped, array $override): array
        {
            $value = parent::applyOverride($mapped, $override);

            if ($mapped !== null && $mapped['amount'] !== null) {
                $value['amount'] = (float) $mapped['amount'] + (float) $override['amount'];
            }

            return $value;
        }
    };
    $roundedSum = new class extends SalaryReference
    {
        protected function finish(array $result): array
        {
            $result['gross'] = sprintf('%.4F', round((float) $result['gross']));

            return $result;
        }
    };
    $clock = new class extends SalaryReference
    {
        public function pickAssignment(array $rows, string $date): ?array
        {
            return parent::pickAssignment($rows, date('Y-m-d'));
        }
    };

    foreach (['the latest row' => $latestRow, 'a cleared row ignored' => $noClear, 'an override added' => $added, 'a rounded sum' => $roundedSum, 'a clock' => $clock] as $label => $broken) {
        $resolved = srsAll($employees, $dates, static fn (string $employee, string $date): ?array => $broken->calculate($employee, $date));

        expect(srsDifferences($resolved, $actual))->not->toBe([], $label);
    }

    // R-3: after a component rename the name is left out, and a changed amount is still reported.
    $moved = $actual;
    $key = (string) array_key_last(array_filter($actual));
    $moved[$key]['lines'][0]['amount'] = '0.0001';

    expect(srsDifferences($actual, $moved, true))->toBe([$key]);

    // After any other change the whole result is compared, so a changed name is reported.
    $named = $actual;
    $named[$key]['lines'][0]['name'] = 'Another';

    expect(srsDifferences($actual, $named))->toBe([$key])
        ->and(srsDifferences($actual, $named, true))->toBe([]);
});

it('keeps the reference independent of the code under test', function () {
    $source = (string) file_get_contents(dirname(__DIR__).'/Support/SalaryReference.php');

    foreach (['Flexipos\\Payroll\\Salaries', 'Flexipos\\Payroll\\Calculation', 'Flexipos\\Payroll\\Features'] as $namespace) {
        expect($source)->not->toContain($namespace);
    }

    expect($source)->toContain('new PayrollOracle');
});
