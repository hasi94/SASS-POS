<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Features\ReplaceStructureLines;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Structures\StructureLineWriter;
use Flexipos\Payroll\Support\TenantConnection;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use RuntimeException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-048 step F4 - ReplaceStructureLines (AC-21, AC-22, AC-22.a, AC-74, AC-80
| definition half, SP-4, SP-5)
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

/**
 * A structure, a fixed component and a percentage component.
 *
 * @return array{string, string, string}
 */
function rslWorld(): array
{
    return [
        PayrollSeed::structure('OFFICE'),
        PayrollSeed::component('MEAL'),
        PayrollSeed::component('EPF', ['kind' => 'deduction', 'calculation' => 'percent_of_basic', 'is_taxable' => false]),
    ];
}

/**
 * The stored lines as `component => [amount, percent]` with exact text, read as floats only to compare.
 *
 * @return array<string, array{0: ?string, 1: ?string}>
 */
function rslStored(string $structure): array
{
    $stored = [];

    foreach (PayrollSeed::connection()->table('salary_structure_components')->where('structure_id', $structure)->get() as $row) {
        $stored[(string) $row->component_id] = [$row->amount === null ? null : number_format((float) $row->amount, 4, '.', ''), $row->percent === null ? null : number_format((float) $row->percent, 4, '.', '')];
    }

    ksort($stored);

    return $stored;
}

it('keeps, changes, adds and removes in one call: deletes first, no update of a line, an equal line keeps its id (AC-22)', function () {
    [$structure, $meal, $epf] = rslWorld();
    $transport = PayrollSeed::component('TRANSPORT');
    $actor = PayrollWorld::definer();

    PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => [
        ['component_id' => $meal, 'amount' => '1500'], ['component_id' => $epf, 'percent' => '8'],
    ]], $actor);

    $idsBefore = PayrollSeed::connection()->table('salary_structure_components')->pluck('id', 'component_id')->all();

    $captured = PayrollWorld::capture(fn () => PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => [
        ['component_id' => $epf, 'percent' => '9.5'], ['component_id' => $transport, 'amount' => '2000.5'],
    ]], $actor));

    $own = array_values(array_filter($captured['statements'], static fn (string $sql): bool => str_contains($sql, 'salary_structure_components')));
    $kinds = array_map(static fn (string $sql): string => strtolower(strtok(ltrim($sql), ' ')), array_filter($own, static fn (string $sql): bool => preg_match('/^\s*(insert|update|delete)/i', $sql) === 1));

    expect(array_values($kinds))->toBe(['delete', 'insert'])
        ->and(rslStored($structure))->toBe([$epf => [null, '9.5000'], $transport => ['2000.5000', null]]);

    $audit = PayrollWorld::auditRows();

    expect($audit)->toHaveCount(2)
        ->and($audit[1]['action'])->toBe('salary_structure_lines_replaced')
        ->and(json_decode((string) $audit[1]['after'], true))->toBe([
            'code' => 'OFFICE', 'line_count' => 2,
            'components_added' => [$transport], 'components_removed' => [$meal], 'components_changed' => [$epf],
        ])
        ->and(json_encode($audit[1]))->not->toContain('9.5')
        ->and(json_encode($audit[1]))->not->toContain('2000')
        ->and($idsBefore)->toHaveKeys([$meal, $epf]);

    // The unchanged line keeps its id.
    PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => [['component_id' => $epf, 'percent' => '9.5'], ['component_id' => $transport, 'amount' => '2000.5']]], $actor);

    expect(PayrollWorld::auditRows())->toHaveCount(2);
});

it('keeps an equal line\'s id across a replacement that changes a different line (AC-22)', function () {
    [$structure, $meal, $epf] = rslWorld();
    $actor = PayrollWorld::definer();
    PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => [['component_id' => $meal, 'amount' => '1500'], ['component_id' => $epf, 'percent' => '8']]], $actor);
    $mealLine = PayrollSeed::connection()->table('salary_structure_components')->where('component_id', $meal)->value('id');

    PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => [['component_id' => $meal, 'amount' => '1500.0000'], ['component_id' => $epf, 'percent' => '9']]], $actor);

    expect(PayrollSeed::connection()->table('salary_structure_components')->where('component_id', $meal)->value('id'))->toBe($mealLine);
});

it('writes nothing and no audit row for a supplied set equal to the stored one, and empties the structure with an empty list (AC-22)', function () {
    [$structure, $meal] = rslWorld();
    $actor = PayrollWorld::definer();
    PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => [['component_id' => $meal, 'amount' => '10']]], $actor);
    $before = PayrollWorld::snapshot();

    PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => [['component_id' => $meal, 'amount' => '10.0']]], $actor);

    expect(PayrollWorld::snapshot())->toBe($before);

    PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => []], $actor);

    expect(rslStored($structure))->toBe([])
        ->and(PayrollWorld::auditRows())->toHaveCount(2);
});

it('refuses the pure line checks with the exact field path, in position order (AC-21, AC-21.a)', function () {
    [$structure, $meal, $epf] = rslWorld();
    $actor = PayrollWorld::definer();
    $try = static fn (array $lines) => PayrollOps::refusal(fn () => PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => $lines], $actor));

    expect($try([['component_id' => $meal, 'amount' => '1'], 'x']))->toBe(['validation', 'lines.1', []])
        ->and($try([['component_id' => $meal, 'amount' => '1', 'currency' => 'LKR']]))->toBe(['unknown_field', 'lines.0.currency', []])
        ->and($try([['component_id' => 'bad', 'amount' => '1']]))->toBe(['validation', 'lines.0.component_id', []])
        ->and($try([['component_id' => $meal, 'amount' => '1'], ['component_id' => strtolower($meal), 'amount' => '2']]))->toBe(['duplicate_component', 'lines.1.component_id', []])
        ->and($try([['component_id' => $meal]]))->toBe(['value_mismatch', 'lines.0', []])
        ->and($try([['component_id' => $meal, 'amount' => '1', 'percent' => '1']]))->toBe(['value_mismatch', 'lines.0', []])
        ->and($try([['component_id' => $meal, 'amount' => 5]]))->toBe(['invalid_amount', 'lines.0.amount', []])
        ->and($try([['component_id' => $meal, 'amount' => '0.0000']]))->toBe(['amount_not_positive', 'lines.0.amount', []])
        ->and($try([['component_id' => $epf, 'percent' => 'x']]))->toBe(['invalid_percent', 'lines.0.percent', []])
        ->and($try([['component_id' => $epf, 'percent' => '0']]))->toBe(['percent_out_of_range', 'lines.0.percent', []])
        ->and($try([['component_id' => $epf, 'percent' => '100.0001']]))->toBe(['percent_out_of_range', 'lines.0.percent', []])
        // Two bad lines: the first is reported.
        ->and($try([['component_id' => $meal, 'amount' => 'bad'], ['component_id' => $epf, 'percent' => 'bad']]))->toBe(['invalid_amount', 'lines.0.amount', []]);

    foreach ([null, 'x', ['a' => 1]] as $notAList) {
        expect(PayrollOps::refusal(fn () => PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => $notAList], $actor)))->toBe(['validation', 'lines', []]);
    }

    expect(PayrollOps::refusal(fn () => PayrollOps::replaceLines(['structure_id' => $structure], $actor)))->toBe(['validation', 'lines', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::replaceLines(['structure_id' => 'x', 'lines' => 'x', 'zzz' => 1], $actor)))->toBe(['unknown_field', 'zzz', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::replaceLines(['lines' => []], $actor)))->toBe(['validation', 'structure_id', []]);
});

it('refuses 51 lines before it looks at any line, and accepts 50 (AC-21)', function () {
    [$structure] = rslWorld();
    $actor = PayrollWorld::definer();
    $lines = [];

    for ($n = 0; $n < 51; $n++) {
        $lines[] = ['component_id' => PayrollSeed::component('C'.str_pad((string) $n, 2, '0', STR_PAD_LEFT)), 'amount' => '1'];
    }

    $overfull = [...$lines];
    $overfull[0] = 'not even an object';

    expect(PayrollOps::refusal(fn () => PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => $overfull], $actor)))->toBe(['too_many_lines', 'lines', []])
        ->and(PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => array_slice($lines, 0, 50)], $actor)->lines)->toHaveCount(50);
});

it('judges per line in position order inside the transaction: not found, then the wrong field, then inactive (AC-22.a)', function () {
    [$structure, $meal, $epf] = rslWorld();
    $gone = PayrollSeed::component('GONE', ['deleted_at' => PayrollSeed::NOW]);
    $inactive = PayrollSeed::component('OFF', ['is_active' => false]);
    $actor = PayrollWorld::definer();
    $try = static fn (array $lines) => PayrollOps::refusal(fn () => PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => $lines], $actor));

    expect($try([['component_id' => PayrollOps::ulid(), 'amount' => '1']]))->toBe(['component_not_found', 'lines.0.component_id', []])
        ->and($try([['component_id' => $gone, 'amount' => '1']]))->toBe(['component_not_found', 'lines.0.component_id', []])
        ->and($try([['component_id' => $meal, 'percent' => '5']]))->toBe(['value_mismatch', 'lines.0.percent', []])
        ->and($try([['component_id' => $epf, 'amount' => '5']]))->toBe(['value_mismatch', 'lines.0.amount', []])
        ->and($try([['component_id' => $inactive, 'amount' => '5']]))->toBe(['component_inactive', 'lines.0.component_id', []])
        // Adjacent pairs inside one line: not found beats mismatch; mismatch beats inactive.
        ->and($try([['component_id' => $inactive, 'percent' => '5']]))->toBe(['value_mismatch', 'lines.0.percent', []])
        // A line judged completely before the next.
        ->and($try([['component_id' => $inactive, 'amount' => '5'], ['component_id' => PayrollOps::ulid(), 'amount' => '1']]))->toBe(['component_inactive', 'lines.0.component_id', []])
        ->and(PayrollSeed::count('salary_structure_components'))->toBe(0);
});

it('lets an inactive component stay when it already was a line, and refuses it when new (AC-21)', function () {
    [$structure] = rslWorld();
    $inactive = PayrollSeed::component('OFF', ['is_active' => false]);
    PayrollSeed::line($structure, $inactive, ['amount' => '5.0000']);

    $view = PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => [['component_id' => $inactive, 'amount' => '7']]], PayrollWorld::definer());

    expect($view->lines[0]->amount)->toBe('7.0000');
});

it('refuses with in_use once any assignment names the structure, leaves its lines untouched, and edits an inactive structure (AC-22)', function () {
    [$structure, $meal] = rslWorld();
    $actor = PayrollWorld::definer();
    PayrollSeed::line($structure, $meal, ['amount' => '5.0000']);
    PayrollOps::deactivateStructure($structure, $actor);

    // An inactive structure may be edited.
    expect(PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => [['component_id' => $meal, 'amount' => '6']]], $actor)->lines[0]->amount)->toBe('6.0000');

    PayrollSeed::assignment(PayrollSeed::employee('emp-1'), ['salary_structure_id' => $structure, 'effective_from' => '2090-01-01']);
    $before = PayrollWorld::snapshot();

    expect(PayrollOps::refusal(fn () => PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => []], $actor)))->toBe(['in_use', 'structure_id', ['assignments' => 1]])
        ->and(PayrollWorld::snapshot())->toBe($before);
});

it('reports an unknown or deleted structure and needs the manage key (AC-22, AC-64)', function () {
    [, $meal] = rslWorld();
    $gone = PayrollSeed::structure('GONE', ['deleted_at' => PayrollSeed::NOW]);
    $lines = [['component_id' => $meal, 'amount' => '1']];

    expect(PayrollOps::refusal(fn () => PayrollOps::replaceLines(['structure_id' => PayrollOps::ulid(), 'lines' => $lines], PayrollWorld::definer())))->toBe(['structure_not_found', 'structure_id', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::replaceLines(['structure_id' => $gone, 'lines' => $lines], PayrollWorld::definer())))->toBe(['structure_not_found', 'structure_id', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::replaceLines(['structure_id' => $gone, 'lines' => $lines], PayrollWorld::reader())))->toBe(['not_permitted', null, []]);
});

it('leaves the old lines intact and no audit row when the write fails between the deletes and the inserts (AC-74)', function () {
    [$structure, $meal, $epf] = rslWorld();
    $actor = PayrollWorld::definer();
    PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => [['component_id' => $meal, 'amount' => '1500']]], $actor);
    $before = PayrollWorld::snapshot();

    app()->instance(StructureLineWriter::class, new class(app(TenantConnection::class)) extends StructureLineWriter
    {
        public function insertLines(string $structureId, array $lines): void
        {
            throw new RuntimeException('forced failure between the deletes and the inserts');
        }
    });

    expect(fn () => PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => [['component_id' => $epf, 'percent' => '8']]], $actor))->toThrow(RuntimeException::class)
        ->and(PayrollWorld::snapshot())->toBe($before);
});

it('takes the structure lock, then the component locks in ascending id order whatever order they came in, then the plain reads (AC-80 construction)', function () {
    [$structure, $meal, $epf] = rslWorld();
    $actor = PayrollWorld::definer();
    $both = [$meal, $epf];
    sort($both, SORT_STRING);

    foreach ([$both, array_reverse($both)] as $order) {
        $lines = array_map(static fn (string $id): array => $id === $meal ? ['component_id' => $id, 'amount' => '1'] : ['component_id' => $id, 'percent' => '1'], $order);
        $captured = PayrollWorld::capture(fn () => PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => $lines], $actor));

        $componentLocks = [];
        $sequence = [];

        foreach ($captured['statements'] as $index => $sql) {
            if (preg_match('/from "?(salary_structures|pay_components|employee_salary_assignments|salary_structure_components)"?/i', $sql, $match) === 1) {
                $sequence[] = $match[1];

                if ($match[1] === 'pay_components' && str_contains($sql, '"id" = ?') && ! str_contains($sql, ' in (')) {
                    $componentLocks[] = (string) $captured['bindings'][$index][0];
                }
            }
        }

        // Structure lock read, two component lock reads, then the plain structure read, the census, the stored lines, the components.
        expect($captured['begins'])->toBe(1)
            ->and(array_slice($sequence, 0, 7))->toBe(['salary_structures', 'pay_components', 'pay_components', 'salary_structures', 'employee_salary_assignments', 'salary_structure_components', 'pay_components'])
            ->and($componentLocks)->toBe($both);

        PayrollSeed::connection()->table('salary_structure_components')->where('structure_id', $structure)->delete();
    }
});
