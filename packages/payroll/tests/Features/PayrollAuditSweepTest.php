<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Features;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Audit\AuditTrail;
use Flexipos\Payroll\Registry\PayrollAuditActions;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-048 step G2 - one audit row per write, and what it may carry (AC-66, AC-67,
| AC-75)
|--------------------------------------------------------------------------
|
| Every write operation is run once in its success shape: exactly one audit row of
| its declared action, module `payroll`, the subject type and id and the actor.
| Reads, refusals, replays and no-change writes write none. The fourteen actions are
| written out and compared with the declared list, and every key of every `before`
| and `after` is in the allowed set with no money-shaped value.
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

const PAUDIT_ACTIONS = [
    'pay_component_created', 'pay_component_updated', 'pay_component_deactivated', 'pay_component_reactivated', 'pay_component_deleted',
    'salary_structure_created', 'salary_structure_updated', 'salary_structure_deactivated', 'salary_structure_reactivated',
    'salary_structure_deleted', 'salary_structure_lines_replaced', 'salary_structure_cloned',
    'salary_assigned', 'salary_override_set',
];

const PAUDIT_KEYS = [
    'code', 'name', 'kind', 'calculation', 'is_taxable', 'is_active', 'changed_fields', 'line_count',
    'components_added', 'components_removed', 'components_changed', 'source_structure_id',
    'assignment_id', 'employee_id', 'effective_from', 'revision', 'salary_structure_id', 'pay_frequency',
    'override_id', 'component_id', 'mode',
];

it('declares exactly the fourteen actions, in the module payroll (AC-66.a)', function () {
    expect(PayrollAuditActions::ALL)->toBe(PAUDIT_ACTIONS)
        ->and(PayrollAuditActions::MODULE)->toBe('payroll')
        ->and(count(array_unique(PayrollAuditActions::ALL)))->toBe(14);
});

it('writes exactly one row of the declared action for each of the fourteen writes, with a closed key set and no figure (AC-66, AC-67)', function () {
    $actor = PayrollWorld::definer();
    $meal = PayrollSeed::component('MEAL');
    $spare = PayrollSeed::component('SPARE');
    $unused = PayrollSeed::structure('UNUSED');
    $newComponent = PayrollOps::ulid();
    $newStructure = PayrollOps::ulid();
    $copy = PayrollOps::ulid();
    $salaries = PayrollWorld::salaryManager();
    $paid = PayrollSeed::employee('paid');
    $bonus = PayrollSeed::component('BONUS');
    $assignment = PayrollOps::ulid();
    $override = PayrollOps::ulid();

    $writes = [
        'pay_component_created' => ['pay_component', $newComponent, fn () => PayrollOps::createComponent(PayrollOps::componentBody(['component_id' => $newComponent, 'code' => 'EPF', 'kind' => 'deduction', 'calculation' => 'percent_of_basic', 'is_taxable' => false]), $actor)],
        'pay_component_updated' => ['pay_component', $meal, fn () => PayrollOps::updateComponent($meal, ['name' => 'Meals'], $actor)],
        'pay_component_deactivated' => ['pay_component', $meal, fn () => PayrollOps::deactivateComponent($meal, $actor)],
        'pay_component_reactivated' => ['pay_component', $meal, fn () => PayrollOps::reactivateComponent($meal, $actor)],
        'pay_component_deleted' => ['pay_component', $spare, fn () => PayrollOps::deleteComponent($spare, $actor)],
        'salary_structure_created' => ['salary_structure', $newStructure, fn () => PayrollOps::createStructure(PayrollOps::structureBody(['structure_id' => $newStructure, 'code' => 'CASHIER', 'description' => 'sentinel-structure-description']), $actor)],
        'salary_structure_updated' => ['salary_structure', $newStructure, fn () => PayrollOps::updateStructure($newStructure, ['name' => 'Cashiers', 'description' => 'sentinel-structure-description-2'], $actor)],
        'salary_structure_lines_replaced' => ['salary_structure', $newStructure, fn () => PayrollOps::replaceLines(['structure_id' => $newStructure, 'lines' => [['component_id' => $meal, 'amount' => '55555.5555'], ['component_id' => $newComponent, 'percent' => '77.7777']]], $actor)],
        'salary_structure_cloned' => ['salary_structure', $copy, fn () => PayrollOps::cloneStructure(['structure_id' => $copy, 'source_structure_id' => $newStructure, 'code' => 'COPY', 'name' => 'Copy', 'description' => 'sentinel-structure-description'], $actor)],
        'salary_structure_deactivated' => ['salary_structure', $copy, fn () => PayrollOps::deactivateStructure($copy, $actor)],
        'salary_structure_reactivated' => ['salary_structure', $copy, fn () => PayrollOps::reactivateStructure($copy, $actor)],
        'salary_structure_deleted' => ['salary_structure', $unused, fn () => PayrollOps::deleteStructure($unused, $actor)],
        'salary_assigned' => ['salary_assignment', $assignment, fn () => PayrollOps::assignSalary(PayrollOps::assignmentBody($paid, ['assignment_id' => $assignment, 'basic_salary' => '98765.4321', 'reason' => 'sentinel-pay-reason']), $salaries)],
        'salary_override_set' => ['salary_override', $override, fn () => PayrollOps::setOverride(PayrollOps::overrideBody($paid, $bonus, ['override_id' => $override, 'amount' => '55555.5555', 'reason' => 'sentinel-pay-reason']), $salaries)],
    ];

    expect(array_keys($writes))->toEqualCanonicalizing(PAUDIT_ACTIONS);

    $examined = 0;

    foreach ($writes as $action => [$subjectType, $subjectId, $write]) {
        $before = count(PayrollWorld::auditRows());
        $write();
        $rows = PayrollWorld::auditRows();

        expect($rows)->toHaveCount($before + 1, $action);

        $row = $rows[$before];

        expect($row['module'])->toBe('payroll', $action)
            ->and($row['action'])->toBe($action)
            ->and($row['subject_type'])->toBe($subjectType)
            ->and($row['subject_id'])->toBe($subjectId)
            ->and($row['actor_id'])->toBe(str_starts_with($action, 'salary_structure') || str_starts_with($action, 'pay_') ? $actor : $salaries);

        foreach (['before', 'after'] as $side) {
            $data = json_decode((string) $row[$side], true) ?? [];

            expect(array_diff(array_keys($data), PAUDIT_KEYS))->toBe([], $action.' '.$side);

            foreach ($data as $key => $value) {
                $flat = json_encode($value);

                expect(preg_match('/\d+\.\d{2,4}/', (string) $flat))->toBe(0, $action.' '.$side.' '.$key)
                    ->and($flat)->not->toContain('sentinel');
            }
        }

        $examined++;
    }

    expect($examined)->toBe(14)
        ->and(count(PayrollWorld::auditRows()))->toBe(14);
});

it('writes no audit row for a read, a refusal, a replay or a no-change write (AC-67, AC-75)', function () {
    $actor = PayrollWorld::definer();
    $reader = PayrollWorld::reader();
    $body = PayrollOps::componentBody();
    $component = PayrollOps::createComponent($body, $actor)->view->componentId;
    $structure = PayrollSeed::structure('OFFICE', ['description' => 'same']);
    $count = count(PayrollWorld::auditRows());

    PayrollOps::getComponent($component, $reader);
    PayrollOps::listComponents([], null, null, null, $reader);
    PayrollOps::getStructure($structure, $reader);
    PayrollOps::listStructures([], null, null, null, $reader);
    PayrollOps::createComponent($body, $actor);
    PayrollOps::updateComponent($component, ['name' => 'Transport allowance'], $actor);
    PayrollOps::updateStructure($structure, ['description' => 'same'], $actor);
    PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => []], $actor);

    foreach ([
        fn () => PayrollOps::createComponent(['x' => 1], $actor),
        fn () => PayrollOps::deleteStructure(PayrollOps::ulid(), $actor),
        fn () => PayrollOps::deactivateComponent($component, PayrollWorld::reader()),
    ] as $refused) {
        expect(PayrollOps::refusal($refused))->not->toBeNull();
    }

    expect(count(PayrollWorld::auditRows()))->toBe($count);
});

it('reports an action the audit writer was never told about, as the control for the declared list (control)', function () {
    $audit = app(AuditTrail::class);

    try {
        $audit->record('payroll', PayrollWorld::definer(), 'payroll_xyz', 'pay_component', PayrollOps::ulid(), null, ['code' => 'X']);
        $message = null;
    } catch (\Throwable $e) {
        $message = $e->getMessage();
    }

    expect($message)->toContain('is not declared for module [payroll]')
        ->and(PayrollAuditActions::ALL)->not->toContain('payroll_xyz');
});
