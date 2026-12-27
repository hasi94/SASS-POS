<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Rows;

use Brick\Math\BigDecimal;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Salaries\SalaryAssignmentRows;
use Flexipos\Payroll\Salaries\SalaryAssignmentView;
use Flexipos\Payroll\Salaries\SalaryAssignmentWriter;
use Flexipos\Payroll\Salaries\SalaryOverrideRows;
use Flexipos\Payroll\Salaries\SalaryOverrideView;
use Flexipos\Payroll\Salaries\SalaryOverrideWriter;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-050 step J1 - the salary rows, views and writers on the stand-in (T-048
| AC-4 and AC-69 for the two append-only tables, AC-35 resolution, AC-36 and
| AC-43 order, AC-59 index use on the stand-in, AC-60; R-6 / D-57)
|--------------------------------------------------------------------------
|
| Rows are seeded raw (`PayrollSeed`): a read is judged against stored rows, not
| against rows a handler wrote. The engine's plan is held; only the stand-in's
| plan is looked at here.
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
 * One employee with a history: 2026-01-01 revisions 1 and 2, 2026-07-01 revision 1, 2027-01-01 revision 1 (the future).
 *
 * @return array{employee: string, ids: array<string, string>}
 */
function srHistory(): array
{
    $employee = PayrollSeed::employee('sr-employee');
    $structure = PayrollSeed::structure('OFFICE');

    $ids = [
        'jan1' => PayrollSeed::assignment($employee, ['effective_from' => '2026-01-01', 'revision' => 1, 'basic_salary' => '5000.0000']),
        'jan2' => PayrollSeed::assignment($employee, ['effective_from' => '2026-01-01', 'revision' => 2, 'basic_salary' => '5100.0000', 'salary_structure_id' => $structure]),
        'jul1' => PayrollSeed::assignment($employee, ['effective_from' => '2026-07-01', 'revision' => 1, 'basic_salary' => '6000.5000']),
        'next' => PayrollSeed::assignment($employee, ['effective_from' => '2027-01-01', 'revision' => 1, 'basic_salary' => '7000.0000']),
    ];

    return ['employee' => $employee, 'ids' => $ids];
}

/**
 * One column of a row as text, null when there is no row or the column is null.
 */
function srValue(?object $row, string $column): ?string
{
    $value = $row === null ? null : ((array) $row)[$column];

    return is_scalar($value) ? (string) $value : null;
}

/**
 * The ids of rows, in the order given.
 *
 * @param  list<object>  $rows
 * @return list<string>
 */
function srIds(array $rows): array
{
    return array_map(static fn (object $row): string => (string) $row->id, $rows);
}

it('latestUnlocked picks the greatest date and then the greatest revision, with a future row and a superseded row present', function () {
    ['employee' => $employee, 'ids' => $ids] = srHistory();
    $other = PayrollSeed::employee('sr-other');
    PayrollSeed::assignment($other, ['effective_from' => '2030-01-01']);

    $rows = app(SalaryAssignmentRows::class);

    expect(srValue($rows->latestUnlocked($employee), 'id'))->toBe($ids['next'])
        ->and($rows->latestUnlocked(PayrollSeed::employee('sr-empty')))->toBeNull();

    PayrollSeed::connection()->table('employee_salary_assignments')->where('id', $ids['next'])->delete();

    expect(srValue($rows->latestUnlocked($employee), 'id'))->toBe($ids['jul1']);
});

it('inForceUnlocked is the greatest revision at the greatest date not after the date: on it, the day before, after a future row, with a correction (N10, N11)', function () {
    ['employee' => $employee, 'ids' => $ids] = srHistory();
    $rows = app(SalaryAssignmentRows::class);

    $at = static fn (string $date): ?string => ($row = $rows->inForceUnlocked($employee, $date)) === null ? null : (string) $row->id;

    expect($at('2025-12-31'))->toBeNull()
        ->and($at('2026-01-01'))->toBe($ids['jan2'])
        ->and($at('2026-06-30'))->toBe($ids['jan2'])
        ->and($at('2026-07-01'))->toBe($ids['jul1'])
        ->and($at('2026-12-31'))->toBe($ids['jul1'])
        ->and($at('2027-01-01'))->toBe($ids['next'])
        ->and($at('2099-12-31'))->toBe($ids['next']);
});

it('flags superseded only for a lower revision at the same date, never for another date (N12)', function () {
    ['ids' => $ids] = srHistory();
    $rows = app(SalaryAssignmentRows::class);

    $flag = static fn (string $id): bool => (bool) $rows->byIdUnlocked($id)?->superseded;

    expect($flag($ids['jan1']))->toBeTrue()
        ->and($flag($ids['jan2']))->toBeFalse()
        ->and($flag($ids['jul1']))->toBeFalse()
        ->and($flag($ids['next']))->toBeFalse();

    expect($rows->byIdUnlocked(str_repeat('0', 26)))->toBeNull();
});

it('carries the structure code, null when no structure is named, and keeps a soft-deleted structure\'s code', function () {
    ['ids' => $ids] = srHistory();
    $rows = app(SalaryAssignmentRows::class);

    expect(srValue($rows->byIdUnlocked($ids['jan2']), 'salary_structure_code'))->toBe('OFFICE')
        ->and(srValue($rows->byIdUnlocked($ids['jul1']), 'salary_structure_code'))->toBeNull();

    PayrollSeed::connection()->table('salary_structures')->update(['deleted_at' => PayrollSeed::NOW]);

    expect(srValue($rows->byIdUnlocked($ids['jan2']), 'salary_structure_code'))->toBe('OFFICE');
});

it('pages newest date first, then newest revision, with an exclusive keyset at size 2 over five rows', function () {
    ['employee' => $employee, 'ids' => $ids] = srHistory();
    $fifth = PayrollSeed::assignment($employee, ['effective_from' => '2026-07-01', 'revision' => 2, 'basic_salary' => '6500.0000']);
    $rows = app(SalaryAssignmentRows::class);

    $first = $rows->pageUnlocked($employee, null, null, 2, null);

    expect(srIds($first))->toBe([$ids['next'], $fifth, $ids['jul1']]);

    $second = $rows->pageUnlocked($employee, null, null, 2, ['effective_from' => '2026-07-01', 'revision' => 2]);

    expect(srIds($second))->toBe([$ids['jul1'], $ids['jan2'], $ids['jan1']]);

    $third = $rows->pageUnlocked($employee, null, null, 2, ['effective_from' => '2026-01-01', 'revision' => 1]);

    expect($third)->toBe([]);
});

it('makes the window inclusive at both ends (N32)', function () {
    ['employee' => $employee, 'ids' => $ids] = srHistory();
    $rows = app(SalaryAssignmentRows::class);

    expect(srIds($rows->pageUnlocked($employee, '2026-01-01', '2026-07-01', 50, null)))->toBe([$ids['jul1'], $ids['jan2'], $ids['jan1']])
        ->and(srIds($rows->pageUnlocked($employee, '2026-01-02', '2026-12-31', 50, null)))->toBe([$ids['jul1']])
        ->and(srIds($rows->pageUnlocked($employee, null, '2025-12-31', 50, null)))->toBe([])
        ->and(srIds($rows->pageUnlocked($employee, '2027-01-01', null, 50, null)))->toBe([$ids['next']]);
});

it('caps the page at the maximum plus the one extra row the caller uses to see another page follows', function () {
    $employee = PayrollSeed::employee('sr-many');

    for ($revision = 1; $revision <= 205; $revision++) {
        PayrollSeed::assignment($employee, ['effective_from' => '2026-01-01', 'revision' => $revision]);
    }

    $rows = app(SalaryAssignmentRows::class);

    expect($rows->pageUnlocked($employee, null, null, 200, null))->toHaveCount(201)
        ->and($rows->pageUnlocked($employee, null, null, 5000, null))->toHaveCount(201);
});

/**
 * Overrides: employee E has TRANSPORT (2027-01-01 r1 amount, r2 correction; 2027-07-01 r1 clear) and PERSONAL (2027-03-01 amount).
 *
 * @return array{employee: string, transport: string, personal: string, ids: array<string, string>}
 */
function srOverrides(): array
{
    $employee = PayrollSeed::employee('sr-override-employee');
    $transport = PayrollSeed::component('TRANSPORT');
    $personal = PayrollSeed::component('PERSONAL', ['kind' => 'earning', 'calculation' => 'fixed']);

    $ids = [
        't1' => PayrollSeed::override($employee, $transport, ['effective_from' => '2027-01-01', 'revision' => 1, 'amount' => '12000.0000']),
        't2' => PayrollSeed::override($employee, $transport, ['effective_from' => '2027-01-01', 'revision' => 2, 'amount' => '11500.0000']),
        't3' => PayrollSeed::override($employee, $transport, ['effective_from' => '2027-07-01', 'revision' => 1, 'amount' => null]),
        'p1' => PayrollSeed::override($employee, $personal, ['effective_from' => '2027-03-01', 'revision' => 1, 'amount' => '2500.0000']),
    ];

    return ['employee' => $employee, 'transport' => $transport, 'personal' => $personal, 'ids' => $ids];
}

it('latestOfKeyUnlocked is per key and independent of the other components (N13)', function () {
    ['employee' => $employee, 'transport' => $transport, 'personal' => $personal, 'ids' => $ids] = srOverrides();
    $rows = app(SalaryOverrideRows::class);

    expect(srValue($rows->latestOfKeyUnlocked($employee, $transport), 'id'))->toBe($ids['t3'])
        ->and(srValue($rows->latestOfKeyUnlocked($employee, $personal), 'id'))->toBe($ids['p1'])
        ->and($rows->latestOfKeyUnlocked($employee, PayrollSeed::component('UNUSED')))->toBeNull();
});

it('inForceWithComponentsUnlocked returns one row per component, newest revision at the newest date not after the date, cleared rows included (N13)', function () {
    ['employee' => $employee, 'ids' => $ids] = srOverrides();
    $rows = app(SalaryOverrideRows::class);

    $byCode = static function (array $found): array {
        $codes = [];

        foreach ($found as $row) {
            // One row per component: a second row of the same component is a defect, not a value to overwrite.
            expect($codes)->not->toHaveKey((string) $row->code);

            $codes[(string) $row->code] = (string) $row->id;
        }

        ksort($codes);

        return $codes;
    };

    expect($byCode($rows->inForceWithComponentsUnlocked($employee, '2026-12-31')))->toBe([])
        ->and($byCode($rows->inForceWithComponentsUnlocked($employee, '2027-01-01')))->toBe(['TRANSPORT' => $ids['t2']])
        ->and($byCode($rows->inForceWithComponentsUnlocked($employee, '2027-03-01')))->toBe(['PERSONAL' => $ids['p1'], 'TRANSPORT' => $ids['t2']])
        ->and($byCode($rows->inForceWithComponentsUnlocked($employee, '2027-06-30')))->toBe(['PERSONAL' => $ids['p1'], 'TRANSPORT' => $ids['t2']])
        ->and($byCode($rows->inForceWithComponentsUnlocked($employee, '2027-07-01')))->toBe(['PERSONAL' => $ids['p1'], 'TRANSPORT' => $ids['t3']]);

    $cleared = array_values(array_filter($rows->inForceWithComponentsUnlocked($employee, '2027-07-01'), static fn (object $row): bool => (string) $row->code === 'TRANSPORT'))[0];

    expect(srValue($cleared, 'amount'))->toBeNull()
        ->and(srValue($cleared, 'percent'))->toBeNull()
        ->and((string) $cleared->name)->toBe('Component TRANSPORT')
        ->and((string) $cleared->kind)->toBe('earning')
        ->and((string) $cleared->calculation)->toBe('fixed')
        ->and((bool) $cleared->is_taxable)->toBeTrue()
        ->and((bool) $cleared->is_active)->toBeTrue();
});

it('flags a superseded override only for a lower revision of the same key and date, and carries the component code', function () {
    ['ids' => $ids] = srOverrides();
    $rows = app(SalaryOverrideRows::class);

    $flag = static fn (string $id): bool => (bool) $rows->byIdUnlocked($id)?->superseded;

    expect($flag($ids['t1']))->toBeTrue()
        ->and($flag($ids['t2']))->toBeFalse()
        ->and($flag($ids['t3']))->toBeFalse()
        ->and($flag($ids['p1']))->toBeFalse()
        ->and(srValue($rows->byIdUnlocked($ids['p1']), 'component_code'))->toBe('PERSONAL');
});

it('pages overrides by component code first, then newest date, then newest revision; filters by component and window', function () {
    ['employee' => $employee, 'transport' => $transport, 'ids' => $ids] = srOverrides();
    $rows = app(SalaryOverrideRows::class);

    expect(srIds($rows->pageUnlocked($employee, null, null, null, 50, null)))->toBe([$ids['p1'], $ids['t3'], $ids['t2'], $ids['t1']])
        ->and(srIds($rows->pageUnlocked($employee, $transport, null, null, 50, null)))->toBe([$ids['t3'], $ids['t2'], $ids['t1']])
        ->and(srIds($rows->pageUnlocked($employee, null, '2027-03-01', '2027-07-01', 50, null)))->toBe([$ids['p1'], $ids['t3']])
        ->and(srIds($rows->pageUnlocked($employee, null, null, '2026-12-31', 50, null)))->toBe([]);

    $first = $rows->pageUnlocked($employee, null, null, null, 2, null);
    $next = $rows->pageUnlocked($employee, null, null, null, 2, ['code' => 'TRANSPORT', 'effective_from' => '2027-07-01', 'revision' => 1]);
    $last = $rows->pageUnlocked($employee, null, null, null, 2, ['code' => 'TRANSPORT', 'effective_from' => '2027-01-01', 'revision' => 1]);

    expect(srIds($first))->toBe([$ids['p1'], $ids['t3'], $ids['t2']])
        ->and(srIds($next))->toBe([$ids['t2'], $ids['t1']])
        ->and($last)->toBe([]);
});

it('orders the latest, in-force and page statements by date and then revision, both descending (N10)', function () {
    ['employee' => $employee] = srHistory();
    ['employee' => $other, 'transport' => $transport] = srOverrides();

    $assignments = app(SalaryAssignmentRows::class);
    $overrides = app(SalaryOverrideRows::class);

    // The stand-in walks the unique key backwards, so a missing tie-break returns the same rows there; the
    // executed statement is what the engine would be given.
    $reads = [
        'employee_salary_assignments' => [
            fn () => $assignments->latestUnlocked($employee),
            fn () => $assignments->inForceUnlocked($employee, '2026-08-01'),
            fn () => $assignments->pageUnlocked($employee, null, null, 2, null),
        ],
        'employee_salary_components' => [
            fn () => $overrides->latestOfKeyUnlocked($other, $transport),
            fn () => $overrides->pageUnlocked($other, null, null, null, 2, null),
        ],
    ];

    $examined = 0;

    foreach ($reads as $table => $calls) {
        foreach ($calls as $call) {
            expect(PayrollWorld::capture($call)['statements'][0])
                ->toContain('"'.$table.'"."effective_from" desc, "'.$table.'"."revision" desc limit');
            $examined++;
        }
    }

    expect($examined)->toBe(5);
});

it('issues one statement and no transaction for each read of either history', function () {
    ['employee' => $employee, 'ids' => $ids] = srHistory();
    ['employee' => $other, 'transport' => $transport] = srOverrides();

    $assignments = app(SalaryAssignmentRows::class);
    $overrides = app(SalaryOverrideRows::class);
    $overrideId = (string) PayrollSeed::connection()->table('employee_salary_components')->value('id');

    $reads = [
        'assignment byId' => fn () => $assignments->byIdUnlocked($ids['jan1']),
        'assignment latest' => fn () => $assignments->latestUnlocked($employee),
        'assignment in force' => fn () => $assignments->inForceUnlocked($employee, '2026-08-01'),
        'assignment page' => fn () => $assignments->pageUnlocked($employee, null, null, 2, ['effective_from' => '2026-07-01', 'revision' => 1]),
        'override byId' => fn () => $overrides->byIdUnlocked($overrideId),
        'override latest' => fn () => $overrides->latestOfKeyUnlocked($other, $transport),
        'override in force' => fn () => $overrides->inForceWithComponentsUnlocked($other, '2027-06-30'),
        'override page' => fn () => $overrides->pageUnlocked($other, $transport, null, null, 2, ['code' => 'TRANSPORT', 'effective_from' => '2027-07-01', 'revision' => 1]),
    ];

    $printed = [];

    foreach ($reads as $label => $read) {
        $captured = PayrollWorld::capture($read);

        $printed[$label] = count($captured['statements']);

        expect($captured['statements'])->toHaveCount(1, $label)
            ->and($captured['begins'])->toBe(0, $label)
            ->and(preg_match('/\bfor update\b|\block in share mode\b/i', $captured['statements'][0]))->toBe(0, $label);
    }

    fwrite(STDOUT, "\nsalary read statements: ".json_encode($printed)."\n");

    expect($printed)->toHaveCount(8);
});

it('uses an index of the employee on the stand-in for the latest, in-force and page statements and never scans the history table (AC-59, stand-in only)', function () {
    ['employee' => $employee] = srHistory();
    ['employee' => $other, 'transport' => $transport] = srOverrides();

    $assignments = app(SalaryAssignmentRows::class);
    $overrides = app(SalaryOverrideRows::class);

    $statements = [
        'assignment latest' => fn () => $assignments->latestUnlocked($employee),
        'assignment in force' => fn () => $assignments->inForceUnlocked($employee, '2026-08-01'),
        'assignment page' => fn () => $assignments->pageUnlocked($employee, null, null, 2, ['effective_from' => '2026-07-01', 'revision' => 1]),
        'override latest' => fn () => $overrides->latestOfKeyUnlocked($other, $transport),
        'override in force' => fn () => $overrides->inForceWithComponentsUnlocked($other, '2027-06-30'),
        'override page' => fn () => $overrides->pageUnlocked($other, null, null, null, 2, null),
    ];

    $connection = PayrollSeed::connection();
    $printed = [];

    foreach ($statements as $label => $read) {
        $captured = PayrollWorld::capture($read);
        $plan = $connection->select('explain query plan '.$captured['statements'][0], $captured['bindings'][0]);
        $details = array_map(static fn (object $row): string => (string) $row->detail, $plan);
        $printed[$label] = $details;

        $scans = array_values(array_filter($details, static fn (string $detail): bool => preg_match('/^SCAN (TABLE )?(employee_salary_(assignments|components)|n)\b(?! USING)/', $detail) === 1));

        expect($scans)->toBe([], $label.': '.implode(' | ', $details))
            ->and(implode(' ', $details))->toMatch('/employee_salary_(assignments|components)[^|]* USING (COVERING )?INDEX (esa_|esc_|employee_salary_)/');
    }

    fwrite(STDOUT, "\nstand-in plans: ".json_encode($printed, JSON_UNESCAPED_SLASHES)."\n");

    expect($printed)->toHaveCount(6);
});

it('builds the assignment view with exactly its keys, four-decimal strings and no clock-dependent field (R-6, D-57)', function () {
    ['ids' => $ids] = srHistory();
    $rows = app(SalaryAssignmentRows::class);

    $view = SalaryAssignmentView::fromRow($rows->byIdUnlocked($ids['jan2']) ?? throw new \RuntimeException('missing'))->toArray();

    expect(array_keys($view))->toBe(['assignment_id', 'employee_id', 'effective_from', 'revision', 'salary_structure_id', 'salary_structure_code', 'basic_salary', 'pay_frequency', 'reason', 'superseded', 'created_by', 'created_at'])
        ->and($view['basic_salary'])->toBe('5100.0000')
        ->and($view['revision'])->toBe(2)
        ->and($view['superseded'])->toBeFalse()
        ->and($view['salary_structure_code'])->toBe('OFFICE')
        ->and($view['effective_from'])->toBe('2026-01-01')
        ->and($view['reason'])->toBeNull();

    $july = SalaryAssignmentView::fromRow($rows->byIdUnlocked($ids['jul1']) ?? throw new \RuntimeException('missing'))->toArray();

    expect($july['basic_salary'])->toBe('6000.5000')
        ->and($july['salary_structure_id'])->toBeNull()
        ->and($july['salary_structure_code'])->toBeNull();

    $superseded = SalaryAssignmentView::fromRow($rows->byIdUnlocked($ids['jan1']) ?? throw new \RuntimeException('missing'))->toArray();

    expect($superseded['superseded'])->toBeTrue();
});

it('builds the override view with exactly its keys, a derived mode and a four-decimal value, null for a clear', function () {
    ['employee' => $employee, 'transport' => $transport, 'ids' => $ids] = srOverrides();
    $percentComponent = PayrollSeed::component('EPF', ['kind' => 'deduction', 'calculation' => 'percent_of_basic', 'is_taxable' => false]);
    $percent = PayrollSeed::override($employee, $percentComponent, ['amount' => null, 'percent' => '7.5000', 'reason' => 'agreed']);
    $rows = app(SalaryOverrideRows::class);

    $view = static fn (string $id): array => SalaryOverrideView::fromRow($rows->byIdUnlocked($id) ?? throw new \RuntimeException('missing'))->toArray();

    expect(array_keys($view($ids['t2'])))->toBe(['override_id', 'employee_id', 'component_id', 'component_code', 'effective_from', 'revision', 'mode', 'value', 'superseded', 'reason', 'created_by', 'created_at'])
        ->and($view($ids['t2'])['mode'])->toBe('amount')
        ->and($view($ids['t2'])['value'])->toBe('11500.0000')
        ->and($view($ids['t2'])['component_id'])->toBe($transport)
        ->and($view($ids['t3'])['mode'])->toBe('clear')
        ->and($view($ids['t3'])['value'])->toBeNull()
        ->and($view($percent)['mode'])->toBe('percent')
        ->and($view($percent)['value'])->toBe('7.5000')
        ->and($view($percent)['reason'])->toBe('agreed')
        ->and($view($ids['t1'])['superseded'])->toBeTrue();
});

it('has writers that insert exactly the row given and have no public method but insert (AC-4, AC-35)', function () {
    $employee = PayrollSeed::employee('sr-writer');
    $component = PayrollSeed::component('WRITE');
    $assignmentId = strtoupper(str_repeat('A', 26));
    $overrideId = strtoupper(str_repeat('B', 26));
    $clearId = strtoupper(str_repeat('C', 26));

    app(SalaryAssignmentWriter::class)->insert([
        'id' => $assignmentId, 'employee_id' => $employee, 'effective_from' => '2026-07-01', 'revision' => 1, 'salary_structure_id' => null,
        'basic_salary' => '1234.5600', 'pay_frequency' => 'weekly', 'reason' => 'why', 'created_by' => PayrollSeed::creator(), 'created_at' => PayrollSeed::NOW,
    ]);
    app(SalaryOverrideWriter::class)->insert([
        'id' => $overrideId, 'employee_id' => $employee, 'component_id' => $component, 'effective_from' => '2026-07-01', 'revision' => 1,
        'mode' => 'percent', 'value' => BigDecimal::of('7.5'), 'reason' => null, 'created_by' => PayrollSeed::creator(), 'created_at' => PayrollSeed::NOW,
    ]);
    app(SalaryOverrideWriter::class)->insert([
        'id' => $clearId, 'employee_id' => $employee, 'component_id' => $component, 'effective_from' => '2026-07-02', 'revision' => 1,
        'mode' => 'clear', 'value' => null, 'reason' => null, 'created_by' => PayrollSeed::creator(), 'created_at' => PayrollSeed::NOW,
    ]);

    $assignment = PayrollSeed::row('employee_salary_assignments', $assignmentId);
    $override = PayrollSeed::row('employee_salary_components', $overrideId);
    $clear = PayrollSeed::row('employee_salary_components', $clearId);

    expect($assignment['employee_id'])->toBe($employee)
        ->and((string) $assignment['basic_salary'])->toBe('1234.56')
        ->and($assignment['pay_frequency'])->toBe('weekly')
        ->and($assignment['reason'])->toBe('why')
        ->and($override['amount'])->toBeNull()
        ->and((string) $override['percent'])->toBe('7.5')
        ->and($clear['amount'])->toBeNull()
        ->and($clear['percent'])->toBeNull();

    foreach ([SalaryAssignmentWriter::class, SalaryOverrideWriter::class] as $class) {
        $public = array_values(array_map(
            static fn (ReflectionMethod $method): string => $method->getName(),
            array_filter((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC), static fn (ReflectionMethod $method): bool => $method->getName() !== '__construct'),
        ));

        expect($public)->toBe(['insert'], $class);
    }
});

it('refuses an override row that has a value with a clear, or no value without one, and an unknown mode', function (string $mode, ?string $value) {
    $employee = PayrollSeed::employee('sr-writer-bad');
    $component = PayrollSeed::component('WRITEBAD');

    expect(fn () => app(SalaryOverrideWriter::class)->insert([
        'id' => strtoupper(str_repeat('D', 26)), 'employee_id' => $employee, 'component_id' => $component, 'effective_from' => '2026-07-01', 'revision' => 1,
        'mode' => $mode, 'value' => $value === null ? null : BigDecimal::of($value), 'reason' => null, 'created_by' => PayrollSeed::creator(), 'created_at' => PayrollSeed::NOW,
    ]))->toThrow(\InvalidArgumentException::class)
        ->and(PayrollSeed::count('employee_salary_components'))->toBe(0);
})->with([
    'clear with a value' => ['clear', '5'],
    'amount without a value' => ['amount', null],
    'percent without a value' => ['percent', null],
    'an unknown mode' => ['both', '5'],
]);
