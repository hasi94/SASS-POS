<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Rows;

use Brick\Math\BigDecimal;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Components\ComponentCensus;
use Flexipos\Payroll\Components\PayComponentRows;
use Flexipos\Payroll\Components\PayComponentWriter;
use Flexipos\Payroll\Structures\SalaryStructureRows;
use Flexipos\Payroll\Structures\SalaryStructureWriter;
use Flexipos\Payroll\Structures\StructureCensus;
use Flexipos\Payroll\Structures\StructureLineRows;
use Flexipos\Payroll\Structures\StructureLineWriter;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-048 step D1 - rows, census and writers on the stand-in (AC-4, AC-15, AC-17,
| AC-20, AC-22, AC-24, AC-69 writer half)
|--------------------------------------------------------------------------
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

it('finds a component by id and by code, soft-deleted rows included, as plain reads', function () {
    $live = PayrollSeed::component('LIVE');
    $gone = PayrollSeed::component('GONE', ['deleted_at' => PayrollSeed::NOW]);
    $rows = app(PayComponentRows::class);

    $liveRow = $rows->byIdUnlocked($live);
    $goneRow = $rows->byIdUnlocked($gone);
    $byCode = $rows->byCodeUnlocked('GONE');

    expect($liveRow === null ? null : (string) $liveRow->code)->toBe('LIVE')
        ->and($goneRow === null ? null : (string) $goneRow->deleted_at)->not->toBeNull()
        ->and($byCode === null ? null : (string) $byCode->id)->toBe($gone)
        ->and($rows->byIdUnlocked(str_repeat('0', 26)))->toBeNull()
        ->and(array_keys($rows->manyUnlocked([$live, $gone, $live])))->toEqualCanonicalizing([$live, $gone])
        ->and($rows->manyUnlocked([]))->toBe([]);
});

it('locks the named components in ascending id order, one statement per id, whatever order they are named in (Ruling 9)', function () {
    $ids = [PayrollSeed::component('C1'), PayrollSeed::component('C2'), PayrollSeed::component('C3')];
    rsort($ids, SORT_STRING);
    $rows = app(PayComponentRows::class);

    $captured = PayrollWorld::capture(fn () => $rows->lockSharedAscending([$ids[0], $ids[1], $ids[2], $ids[0]]));

    expect($captured['statements'])->toHaveCount(3)
        ->and($captured['begins'])->toBe(0);

    $asked = array_map(static fn (array $bindings): string => (string) $bindings[0], $captured['bindings']);
    $sorted = $asked;
    sort($sorted, SORT_STRING);

    expect($asked)->toBe($sorted)
        ->and(array_unique($asked))->toHaveCount(3);
});

it('pages live components ordered by code then id, exclusive of the cursor, in one statement (AC-24)', function () {
    foreach (['E', 'D', 'C', 'B', 'A'] as $code) {
        PayrollSeed::component($code);
    }

    PayrollSeed::component('Z', ['deleted_at' => PayrollSeed::NOW]);
    $rows = app(PayComponentRows::class);

    $first = PayrollWorld::capture(fn () => $rows->pageUnlocked([], 2, null));
    $codes = array_map(static fn (object $row): string => (string) $row->code, $first['result']);

    expect($codes)->toBe(['A', 'B', 'C'])
        ->and($first['statements'])->toHaveCount(1)
        ->and($first['begins'])->toBe(0);

    $second = $rows->pageUnlocked([], 2, ['code' => 'B', 'id' => (string) $first['result'][1]->id]);

    expect(array_map(static fn (object $row): string => (string) $row->code, $second))->toBe(['C', 'D', 'E']);
});

it('filters a page by flag, kind, calculation and a search in which ! % and _ are literal (AC-24)', function () {
    PayrollSeed::component('TRANSPORT', ['name' => 'Travel']);
    PayrollSeed::component('EPF', ['kind' => 'deduction', 'calculation' => 'percent_of_basic', 'is_taxable' => false, 'name' => '100% EPF_x']);
    PayrollSeed::component('OLD', ['is_active' => false, 'name' => 'Old!']);
    $rows = app(PayComponentRows::class);
    $codesOf = static fn (array $found): array => array_map(static fn (object $row): string => (string) $row->code, $found);

    expect($codesOf($rows->pageUnlocked(['is_active' => false], 10, null)))->toBe(['OLD'])
        ->and($codesOf($rows->pageUnlocked(['kind' => 'deduction'], 10, null)))->toBe(['EPF'])
        ->and($codesOf($rows->pageUnlocked(['calculation' => 'fixed'], 10, null)))->toBe(['OLD', 'TRANSPORT'])
        ->and($codesOf($rows->pageUnlocked(['q' => 'travel'], 10, null)))->toBe(['TRANSPORT'])
        ->and($codesOf($rows->pageUnlocked(['q' => '%'], 10, null)))->toBe(['EPF'])
        ->and($codesOf($rows->pageUnlocked(['q' => '_x'], 10, null)))->toBe(['EPF'])
        ->and($codesOf($rows->pageUnlocked(['q' => '!'], 10, null)))->toBe(['OLD'])
        ->and($codesOf($rows->pageUnlocked(['q' => 'tr_vel'], 10, null)))->toBe([]);
});

it('counts the lines of live structures and every override row of any date for a component (AC-15, AC-17)', function () {
    $component = PayrollSeed::component('MEAL');
    $live = PayrollSeed::structure('LIVE');
    $deleted = PayrollSeed::structure('DEAD', ['deleted_at' => PayrollSeed::NOW]);
    $employee = PayrollSeed::employee('emp-1');
    $census = app(ComponentCensus::class);

    expect($census->countsUnlocked($component))->toBe(['lines' => 0, 'overrides' => 0]);

    PayrollSeed::line($live, $component);
    PayrollSeed::line($deleted, $component);
    PayrollSeed::override($employee, $component);
    PayrollSeed::override($employee, $component, ['revision' => 2, 'amount' => null, 'percent' => null]);
    PayrollSeed::override($employee, $component, ['effective_from' => '2027-06-01']);

    expect($census->countsUnlocked($component))->toBe(['lines' => 1, 'overrides' => 3]);
});

it('counts every assignment row naming a structure: superseded, future-dated and a soft-deleted employee\'s (AC-20, AC-22)', function () {
    $structure = PayrollSeed::structure('OFFICE');
    $one = PayrollSeed::employee('emp-1');
    $gone = PayrollSeed::employee('emp-2', ['deleted_at' => PayrollSeed::NOW]);
    $census = app(StructureCensus::class);

    expect($census->assignmentsUnlocked($structure))->toBe(0);

    PayrollSeed::assignment($one, ['salary_structure_id' => $structure]);
    PayrollSeed::assignment($one, ['salary_structure_id' => $structure, 'revision' => 2]);
    PayrollSeed::assignment($one, ['salary_structure_id' => $structure, 'effective_from' => '2090-01-01']);
    PayrollSeed::assignment($gone, ['salary_structure_id' => $structure]);

    expect($census->assignmentsUnlocked($structure))->toBe(4);
});

it('reads a structure with its assignment count in one statement and its lines joined to components in one (AC-24)', function () {
    $structure = PayrollSeed::structure('OFFICE');
    $component = PayrollSeed::component('MEAL');
    PayrollSeed::line($structure, $component, ['amount' => '1500.0000']);
    PayrollSeed::assignment(PayrollSeed::employee('emp-1'), ['salary_structure_id' => $structure]);

    $structures = app(SalaryStructureRows::class);
    $lines = app(StructureLineRows::class);

    $head = PayrollWorld::capture(fn () => $structures->byIdWithAssignmentCountUnlocked($structure));
    $body = PayrollWorld::capture(fn () => $lines->withComponentsUnlocked($structure));

    expect($head['statements'])->toHaveCount(1)
        ->and((int) $head['result']->assignment_count)->toBe(1)
        ->and($body['statements'])->toHaveCount(1)
        ->and(count($body['result']))->toBe(1)
        ->and((string) $body['result'][0]->code)->toBe('MEAL');
});

it('plans the census and the pages through an index and not a table scan, on the stand-in only', function () {
    $connection = PayrollSeed::connection();
    $plan = static fn (string $sql): string => implode(' | ', array_map(static fn ($row): string => (string) ((array) $row)['detail'], $connection->select('explain query plan '.$sql)));

    expect($plan('select count(*) from salary_structure_components where component_id = ?'))->toContain('USING')->and($plan('select count(*) from salary_structure_components where component_id = ?'))->toContain('component_id')
        ->and($plan('select count(*) from employee_salary_components where component_id = ?'))->toContain('component_id')
        ->and($plan('select count(*) from employee_salary_assignments where salary_structure_id = ?'))->toContain('salary_structure_id')
        ->and($plan('select * from pay_components where deleted_at is null order by code, id limit 3'))->toContain('USING INDEX')
        ->and($plan('select * from salary_structures where deleted_at is null order by code, id limit 3'))->toContain('USING INDEX');
});

it('refuses a component update naming a key outside its list with a LogicException and no statement (AC-4)', function () {
    $component = PayrollSeed::component('MEAL');
    $writer = app(PayComponentWriter::class);

    foreach ([['code' => 'X'], ['is_active' => false], ['created_by' => 'x'], ['name' => 'ok', 'deleted_at' => null], []] as $changes) {
        $captured = PayrollWorld::capture(function () use ($writer, $component, $changes) {
            try {
                $writer->update($component, $changes, PayrollSeed::NOW);
            } catch (LogicException $e) {
                return 'refused';
            }

            return 'written';
        });

        expect($captured['result'])->toBe('refused')->and($captured['statements'])->toBe([]);
    }
});

it('flips active only on the opposite flag, soft-deletes only a live row and leaves every other column alone (AC-4)', function () {
    $id = PayrollSeed::component('MEAL');
    $writer = app(PayComponentWriter::class);
    $before = PayrollSeed::row('pay_components', $id);

    $writer->setActive($id, false, '2026-11-11 10:00:00.000');
    $after = PayrollSeed::row('pay_components', $id);

    expect($after['is_active'])->toBe(0)
        ->and($after['updated_at'])->toBe('2026-11-11 10:00:00.000')
        ->and(array_diff_assoc($after, $before))->toBe(['is_active' => 0, 'updated_at' => '2026-11-11 10:00:00.000']);

    // The same flag changes nothing, so the writer refuses it rather than report a change that did not happen.
    expect(fn () => $writer->setActive($id, false, PayrollSeed::NOW))->toThrow(RuntimeException::class);

    $writer->softDelete($id, '2026-11-12 10:00:00.000');

    expect(array_diff_assoc(PayrollSeed::row('pay_components', $id), $after))->toEqual(['deleted_at' => '2026-11-12 10:00:00.000', 'updated_at' => '2026-11-12 10:00:00.000'])
        ->and(fn () => $writer->softDelete($id, PayrollSeed::NOW))->toThrow(RuntimeException::class)
        ->and(fn () => $writer->update($id, ['name' => 'x'], PayrollSeed::NOW))->toThrow(RuntimeException::class);
});

it('refuses a structure update naming a key outside name and description, and touches only updated_at (AC-4)', function () {
    $id = PayrollSeed::structure('OFFICE');
    $writer = app(SalaryStructureWriter::class);

    expect(fn () => $writer->update($id, ['code' => 'X'], PayrollSeed::NOW))->toThrow(LogicException::class)
        ->and(fn () => $writer->update($id, [], PayrollSeed::NOW))->toThrow(LogicException::class);

    $before = PayrollSeed::row('salary_structures', $id);
    $writer->touch($id, '2026-11-11 10:00:00.000');

    expect(array_diff_assoc(PayrollSeed::row('salary_structures', $id), $before))->toBe(['updated_at' => '2026-11-11 10:00:00.000']);
});

it('writes a line with exactly one of amount and percent, deletes exactly the named ids and refuses a count mismatch (AC-4, AC-22)', function () {
    $structure = PayrollSeed::structure('OFFICE');
    $fixed = PayrollSeed::component('MEAL');
    $percent = PayrollSeed::component('EPF', ['kind' => 'deduction', 'calculation' => 'percent_of_basic', 'is_taxable' => false]);
    $writer = app(StructureLineWriter::class);

    $writer->insertLines($structure, [
        ['component_id' => $fixed, 'mode' => 'amount', 'value' => BigDecimal::of('1500.5')],
        ['component_id' => $percent, 'mode' => 'percent', 'value' => BigDecimal::of('8')],
    ]);

    $rows = PayrollSeed::connection()->table('salary_structure_components')->orderBy('component_id')->get()->all();
    $byComponent = [];

    foreach ($rows as $row) {
        $byComponent[$row->component_id] = [$row->amount === null ? null : (float) $row->amount, $row->percent === null ? null : (float) $row->percent];
    }

    expect($byComponent[$fixed])->toBe([1500.5, null])
        ->and($byComponent[$percent])->toBe([null, 8.0])
        ->and(fn () => $writer->insertLines($structure, [['component_id' => $fixed, 'mode' => 'both', 'value' => BigDecimal::of('1')]]))->toThrow(InvalidArgumentException::class);

    $ids = array_map(static fn (object $row): string => (string) $row->id, $rows);

    // A count mismatch is raised after the statement ran; the handler's transaction is what undoes it.
    $connection = PayrollSeed::connection();
    $connection->beginTransaction();

    try {
        expect(fn () => $writer->deleteLines($structure, [$ids[0], strtoupper(str_repeat('9', 26))]))->toThrow(RuntimeException::class);
    } finally {
        $connection->rollBack();
    }

    expect(PayrollSeed::count('salary_structure_components'))->toBe(2);

    $writer->deleteLines($structure, [$ids[0]]);
    $writer->deleteLines($structure, []);

    expect(PayrollSeed::count('salary_structure_components'))->toBe(1);
});

it('accepts a touch that changes no row, as MySQL reports an equal timestamp, and still refuses the other writers\' zero (W-2)', function () {
    $id = PayrollSeed::structure('OFFICE');
    $writer = app(SalaryStructureWriter::class);

    // MySQL counts changed rows, so setting updated_at to the value it already holds reports 0. The stand-in counts matched
    // rows, so a trigger that ignores the update stands in for that report.
    PayrollSeed::connection()->unprepared('create trigger pw2_ignore before update on salary_structures begin select raise(ignore); end');

    $writer->touch($id, PayrollSeed::NOW);

    expect(PayrollSeed::row('salary_structures', $id)['updated_at'])->toBe(PayrollSeed::NOW)
        ->and(fn () => $writer->softDelete($id, PayrollSeed::NOW))->toThrow(RuntimeException::class)
        ->and(fn () => $writer->setActive($id, false, PayrollSeed::NOW))->toThrow(RuntimeException::class);
});

it('touches the same structure twice with one timestamp (W-2)', function () {
    $id = PayrollSeed::structure('OFFICE');
    $writer = app(SalaryStructureWriter::class);

    $writer->touch($id, '2026-11-11 10:00:00.000');
    $writer->touch($id, '2026-11-11 10:00:00.000');

    expect(PayrollSeed::row('salary_structures', $id)['updated_at'])->toBe('2026-11-11 10:00:00.000');
});
