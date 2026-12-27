<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| QA T-048 - the EXACT content of every audit row of the twelve writes
| (AC-66, AC-67, AC-67.a).
|--------------------------------------------------------------------------
|
| The developer pins the closed set of keys an audit row may hold. This pins the
| values: the exact `before` and `after` of each action, the sorted component-id
| lists of a line replacement, the changed-field list of a structure update, and
| that a figure, a description and a reason are not there in any spelling.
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
 * The newest audit row, decoded, with its two payloads key-sorted.
 *
 * @return array<string, mixed>
 */
function qa48Audit(): array
{
    $rows = PayrollWorld::auditRows();
    $row = end($rows);

    foreach (['before', 'after'] as $side) {
        $decoded = $row[$side] === null ? null : json_decode((string) $row[$side], true);

        if (is_array($decoded)) {
            ksort($decoded);
        }

        $row[$side] = $decoded;
    }

    return $row;
}

it('writes the exact payload of each of the twelve audit rows, ids codes names flags and counts only (AC-66, AC-67, AC-67.a)', function () {
    $actor = PayrollWorld::definer();
    $componentId = PayrollOps::ulid();
    $structureId = PayrollOps::ulid();
    $cloneId = PayrollOps::ulid();
    $examined = [];

    $check = function (string $action, string $type, string $subject, ?array $before, ?array $after) use (&$examined): void {
        $row = qa48Audit();

        expect($row['module'])->toBe('payroll', $action)
            ->and($row['action'])->toBe($action)
            ->and($row['subject_type'])->toBe($type, $action)
            ->and($row['subject_id'])->toBe($subject, $action)
            ->and($row['before'])->toBe($before, $action.' before')
            ->and($row['after'])->toBe($after, $action.' after');

        $examined[] = $action;
    };

    PayrollOps::createComponent(PayrollOps::componentBody(['component_id' => $componentId, 'code' => 'tpt', 'name' => '  Transport  ']), $actor);
    $check('pay_component_created', 'pay_component', $componentId, null, ['calculation' => 'fixed', 'code' => 'TPT', 'is_taxable' => true, 'kind' => 'earning', 'name' => 'Transport']);

    PayrollOps::updateComponent($componentId, ['name' => 'Travel'], $actor);
    $check('pay_component_updated', 'pay_component', $componentId, ['name' => 'Transport'], ['code' => 'TPT', 'name' => 'Travel']);

    PayrollOps::updateComponent($componentId, ['name' => 'Travel', 'kind' => 'deduction', 'calculation' => 'percent_of_gross', 'is_taxable' => false], $actor);
    $check('pay_component_updated', 'pay_component', $componentId, ['calculation' => 'fixed', 'is_taxable' => true, 'kind' => 'earning'], ['calculation' => 'percent_of_gross', 'code' => 'TPT', 'is_taxable' => false, 'kind' => 'deduction']);

    PayrollOps::deactivateComponent($componentId, $actor);
    $check('pay_component_deactivated', 'pay_component', $componentId, null, ['code' => 'TPT', 'is_active' => false]);

    PayrollOps::reactivateComponent($componentId, $actor);
    $check('pay_component_reactivated', 'pay_component', $componentId, null, ['code' => 'TPT', 'is_active' => true]);

    PayrollOps::createStructure(['structure_id' => $structureId, 'code' => 'cashier', 'name' => 'Cashier pay', 'description' => 'sentinel-description-QA'], $actor);
    $check('salary_structure_created', 'salary_structure', $structureId, null, ['code' => 'CASHIER', 'name' => 'Cashier pay']);

    PayrollOps::updateStructure($structureId, ['name' => 'Cashiers', 'description' => 'sentinel-description-QA-2'], $actor);
    $check('salary_structure_updated', 'salary_structure', $structureId, ['name' => 'Cashier pay'], ['changed_fields' => ['name', 'description'], 'code' => 'CASHIER', 'name' => 'Cashiers']);

    PayrollOps::updateStructure($structureId, ['description' => null], $actor);
    $check('salary_structure_updated', 'salary_structure', $structureId, null, ['changed_fields' => ['description'], 'code' => 'CASHIER', 'name' => 'Cashiers']);

    $meal = PayrollSeed::component('MEAL');
    $epf = PayrollSeed::component('EPF', ['kind' => 'deduction', 'calculation' => 'percent_of_basic', 'is_taxable' => false]);
    $bonus = PayrollSeed::component('BONUS');
    $sorted = static function (array $ids): array {
        sort($ids, SORT_STRING);

        return $ids;
    };

    PayrollOps::replaceLines(['structure_id' => $structureId, 'lines' => [['component_id' => $meal, 'amount' => '987654.3210'], ['component_id' => $epf, 'percent' => '77.7777'], ['component_id' => $componentId, 'percent' => '5']]], $actor);
    $check('salary_structure_lines_replaced', 'salary_structure', $structureId, null, [
        'code' => 'CASHIER', 'components_added' => $sorted([$meal, $epf, $componentId]), 'components_changed' => [], 'components_removed' => [], 'line_count' => 3,
    ]);

    // One kept, one changed (value), one changed (amount to a different value), one removed, one added.
    PayrollOps::replaceLines(['structure_id' => $structureId, 'lines' => [['component_id' => $meal, 'amount' => '987654.3210'], ['component_id' => $epf, 'percent' => '55.5'], ['component_id' => $bonus, 'amount' => '55555.5555']]], $actor);
    $check('salary_structure_lines_replaced', 'salary_structure', $structureId, null, [
        'code' => 'CASHIER', 'components_added' => [$bonus], 'components_changed' => [$epf], 'components_removed' => [$componentId], 'line_count' => 3,
    ]);

    // A line whose mode changes (amount to percent) is a change, not an add and a remove.
    $flip = PayrollSeed::component('FLIP', ['calculation' => 'percent_of_basic']);
    PayrollSeed::connection()->table('pay_components')->where('id', $meal)->update(['calculation' => 'percent_of_basic']);
    PayrollOps::replaceLines(['structure_id' => $structureId, 'lines' => [['component_id' => $meal, 'percent' => '1'], ['component_id' => $epf, 'percent' => '55.5'], ['component_id' => $bonus, 'amount' => '55555.5555'], ['component_id' => $flip, 'percent' => '2']]], $actor);
    $check('salary_structure_lines_replaced', 'salary_structure', $structureId, null, [
        'code' => 'CASHIER', 'components_added' => [$flip], 'components_changed' => [$meal], 'components_removed' => [], 'line_count' => 4,
    ]);

    PayrollOps::cloneStructure(['structure_id' => $cloneId, 'source_structure_id' => $structureId, 'code' => 'cashier-2', 'name' => 'Cashier two', 'description' => 'sentinel-description-QA-3'], $actor);
    $check('salary_structure_cloned', 'salary_structure', $cloneId, null, ['code' => 'CASHIER-2', 'line_count' => 4, 'name' => 'Cashier two', 'source_structure_id' => $structureId]);

    PayrollOps::deactivateStructure($cloneId, $actor);
    $check('salary_structure_deactivated', 'salary_structure', $cloneId, null, ['code' => 'CASHIER-2', 'is_active' => false]);

    PayrollOps::reactivateStructure($cloneId, $actor);
    $check('salary_structure_reactivated', 'salary_structure', $cloneId, null, ['code' => 'CASHIER-2', 'is_active' => true]);

    PayrollOps::deleteStructure($cloneId, $actor);
    $check('salary_structure_deleted', 'salary_structure', $cloneId, null, ['code' => 'CASHIER-2']);

    $spare = PayrollSeed::component('SPARE');
    PayrollOps::deleteComponent($spare, $actor);
    $check('pay_component_deleted', 'pay_component', $spare, null, ['code' => 'SPARE']);

    // Nothing of the figures, the description or the reason is in any audit row, in any spelling.
    $everything = json_encode(PayrollWorld::auditRows());

    foreach (['987654', '55555', '77.7777', '77.78', '55.5', '1500', 'sentinel-description'] as $needle) {
        expect(str_contains((string) $everything, $needle))->toBeFalse('audit rows contain '.$needle);
    }

    expect(count(array_unique($examined)))->toBe(12)
        ->and(count(PayrollWorld::auditRows()))->toBe(count($examined));
});
