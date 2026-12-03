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
| QA T-048 - the frozen-once-assigned rule, the in-use rules, soft delete with
| the code reserved, and replay against conflict in every direction
| (AC-15, AC-17, AC-20, AC-22, AC-23, AC-72, AC-72.a, AC-73, AC-74, AC-75).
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
 * A structure with one fixed and one percent line, and the two component ids.
 *
 * @return array{string, string, string}
 */
function qa48Structure(string $code = 'FROZEN'): array
{
    $structure = PayrollSeed::structure($code);
    $meal = PayrollSeed::component($code.'-MEAL');
    $epf = PayrollSeed::component($code.'-EPF', ['kind' => 'deduction', 'calculation' => 'percent_of_basic', 'is_taxable' => false]);
    PayrollSeed::line($structure, $meal, ['amount' => '1500.0000']);
    PayrollSeed::line($structure, $epf, ['amount' => null, 'percent' => '8.0000']);

    return [$structure, $meal, $epf];
}

it('freezes a structure for every kind of assignment row, refuses even an equal or empty set, and leaves the lines and the audit table alone (AC-22)', function () {
    $actor = PayrollWorld::definer();
    $kinds = [
        'current' => fn (string $s, string $e) => PayrollSeed::assignment($e, ['salary_structure_id' => $s]),
        'future dated' => fn (string $s, string $e) => PayrollSeed::assignment($e, ['salary_structure_id' => $s, 'effective_from' => '2099-12-31']),
        'superseded' => function (string $s, string $e) {
            PayrollSeed::assignment($e, ['salary_structure_id' => $s, 'revision' => 1]);
            PayrollSeed::assignment($e, ['salary_structure_id' => null, 'revision' => 2]);
        },
        'of a soft-deleted employee' => function (string $s, string $e) {
            PayrollSeed::assignment($e, ['salary_structure_id' => $s]);
            PayrollSeed::connection()->table('employees')->where('id', $e)->update(['deleted_at' => PayrollSeed::NOW]);
        },
    ];
    $examined = 0;

    foreach ($kinds as $label => $assign) {
        [$structure, $meal, $epf] = qa48Structure('F'.(++$examined));
        $assign($structure, PayrollSeed::employee('emp-'.$examined));
        $before = PayrollWorld::snapshot();
        $count = PayrollSeed::connection()->table('employee_salary_assignments')->where('salary_structure_id', $structure)->count();

        foreach ([
            'changed' => [['component_id' => $meal, 'amount' => '1']],
            'equal' => [['component_id' => $meal, 'amount' => '1500'], ['component_id' => $epf, 'percent' => '8']],
            'empty' => [],
            'added' => [['component_id' => $meal, 'amount' => '1500'], ['component_id' => $epf, 'percent' => '8'], ['component_id' => PayrollSeed::component('X'.$examined), 'amount' => '1']],
        ] as $how => $lines) {
            expect(PayrollOps::refusal(fn () => PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => $lines], $actor)))->toBe(['in_use', 'structure_id', ['assignments' => $count]], $label.' / '.$how);
        }

        expect(PayrollSeed::connection()->table('salary_structure_components')->where('structure_id', $structure)->count())->toBe(2)
            ->and(PayrollWorld::snapshot()['audit_logs'])->toBe($before['audit_logs']);

        // A delete is refused with the same count, a rename and a deactivation still work, and a clone is the way on.
        expect(PayrollOps::refusal(fn () => PayrollOps::deleteStructure($structure, $actor)))->toBe(['in_use', 'structure_id', ['assignments' => $count]]);
        expect(PayrollOps::updateStructure($structure, ['name' => 'Renamed '.$examined], $actor)->name)->toBe('Renamed '.$examined);
        expect(PayrollOps::deactivateStructure($structure, $actor)->isActive)->toBeFalse();

        $clone = PayrollOps::cloneStructure(['structure_id' => PayrollOps::ulid(), 'source_structure_id' => $structure, 'code' => 'CL'.$examined, 'name' => 'Clone'], $actor)->view;

        expect($clone->isActive)->toBeTrue()
            ->and($clone->clonedFromId)->toBe($structure)
            ->and($clone->lines)->toHaveCount(2)
            ->and(PayrollOps::replaceLines(['structure_id' => $clone->structureId, 'lines' => [['component_id' => $meal, 'amount' => '2000']]], $actor)->lines)->toHaveCount(1)
            ->and(PayrollOps::getStructure($structure, PayrollWorld::reader())->lines)->toHaveCount(2);
    }

    expect($examined)->toBe(4);
});

it('counts a use of a component exactly as AC-15 and AC-17 say, one row at a time (AC-15, AC-17)', function () {
    $actor = PayrollWorld::definer();
    $employee = PayrollSeed::employee('emp-u');

    $run = function (string $label, callable $seed, ?array $expected) use ($actor): void {
        $component = PayrollSeed::component(strtoupper(substr(md5($label), 0, 8)));
        $seed($component);
        // The update first: it changes a component that nothing uses, and refuses one that something does.
        $changed = PayrollOps::refusal(fn () => PayrollOps::updateComponent($component, ['is_taxable' => false], $actor));
        $deleted = PayrollOps::refusal(fn () => PayrollOps::deleteComponent($component, $actor));

        if ($expected === null) {
            expect($deleted)->toBeNull($label.' delete');
            expect($changed)->toBeNull($label.' update');

            return;
        }

        expect($deleted)->toBe(['in_use', 'component_id', $expected], $label.' delete')
            ->and($changed)->toBe(['field_immutable', 'is_taxable', ['in_use' => $expected]], $label.' update');
    };

    $run('a line of a live active structure', fn ($c) => PayrollSeed::line(PayrollSeed::structure('L1'), $c), ['lines' => 1, 'overrides' => 0]);
    $run('a line of a live inactive structure', fn ($c) => PayrollSeed::line(PayrollSeed::structure('L2', ['is_active' => false]), $c), ['lines' => 1, 'overrides' => 0]);
    $run('lines of two live structures', function ($c) {
        PayrollSeed::line(PayrollSeed::structure('L3A'), $c);
        PayrollSeed::line(PayrollSeed::structure('L3B'), $c);
    }, ['lines' => 2, 'overrides' => 0]);
    $run('a line of a deleted structure only', fn ($c) => PayrollSeed::line(PayrollSeed::structure('L4', ['deleted_at' => PayrollSeed::NOW]), $c), null);
    $run('an override row', fn ($c) => PayrollSeed::override($employee, $c), ['lines' => 0, 'overrides' => 1]);
    $run('a cleared override row', fn ($c) => PayrollSeed::override($employee, $c, ['amount' => null, 'percent' => null]), ['lines' => 0, 'overrides' => 1]);
    $run('every revision and date of an override counts as a row', function ($c) use ($employee) {
        PayrollSeed::override($employee, $c, ['revision' => 1]);
        PayrollSeed::override($employee, $c, ['revision' => 2]);
        PayrollSeed::override($employee, $c, ['effective_from' => '2099-01-01']);
    }, ['lines' => 0, 'overrides' => 3]);
    $run('an override row of a soft-deleted employee', function ($c) {
        $gone = PayrollSeed::employee('emp-gone');
        PayrollSeed::override($gone, $c);
        PayrollSeed::connection()->table('employees')->where('id', $gone)->update(['deleted_at' => PayrollSeed::NOW]);
    }, ['lines' => 0, 'overrides' => 1]);
    $run('a line and an override together', function ($c) use ($employee) {
        PayrollSeed::line(PayrollSeed::structure('L5'), $c);
        PayrollSeed::override($employee, $c);
    }, ['lines' => 1, 'overrides' => 1]);
    $run('an inactive component is still in use', function ($c) {
        PayrollSeed::line(PayrollSeed::structure('L6'), $c);
        PayrollSeed::connection()->table('pay_components')->where('id', $c)->update(['is_active' => false]);
    }, ['lines' => 1, 'overrides' => 0]);
    $run('nothing', fn ($c) => null, null);
});

it('keeps a deleted code reserved in both namespaces for every route that takes a code, naming the deleted holder (AC-11, AC-17, AC-18, AC-20, AC-23)', function () {
    $actor = PayrollWorld::definer();
    $component = PayrollSeed::component('GONE');
    $structure = PayrollSeed::structure('GONES');
    $source = PayrollSeed::structure('SRC');

    PayrollOps::deleteComponent($component, $actor);
    PayrollOps::deleteStructure($structure, $actor);

    expect(PayrollOps::refusal(fn () => PayrollOps::createComponent(PayrollOps::componentBody(['code' => 'gone']), $actor)))->toBe(['code_in_use', 'code', ['holder_id' => $component]])
        ->and(PayrollOps::refusal(fn () => PayrollOps::createStructure(PayrollOps::structureBody(['code' => 'Gones']), $actor)))->toBe(['code_in_use', 'code', ['holder_id' => $structure]])
        ->and(PayrollOps::refusal(fn () => PayrollOps::cloneStructure([...PayrollOps::structureBody(['code' => 'GONES']), 'source_structure_id' => $source], $actor)))->toBe(['code_in_use', 'code', ['holder_id' => $structure]]);

    // The namespaces are separate: the deleted component's code is free for a structure and the reverse.
    expect(PayrollOps::createStructure(PayrollOps::structureBody(['code' => 'GONE']), $actor)->view->code)->toBe('GONE')
        ->and(PayrollOps::createComponent(PayrollOps::componentBody(['code' => 'GONES']), $actor)->view->code)->toBe('GONES');

    // A second delete, an update, a deactivation and a reactivation of a deleted row are all not found; a read shows the mark.
    foreach ([
        fn () => PayrollOps::deleteComponent($component, $actor),
        fn () => PayrollOps::updateComponent($component, ['name' => 'x'], $actor),
        fn () => PayrollOps::deactivateComponent($component, $actor),
        fn () => PayrollOps::reactivateComponent($component, $actor),
    ] as $call) {
        expect(PayrollOps::refusal($call))->toBe(['component_not_found', 'component_id', []]);
    }

    foreach ([
        fn () => PayrollOps::deleteStructure($structure, $actor),
        fn () => PayrollOps::updateStructure($structure, ['name' => 'x'], $actor),
        fn () => PayrollOps::deactivateStructure($structure, $actor),
        fn () => PayrollOps::reactivateStructure($structure, $actor),
        fn () => PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => []], $actor),
        fn () => PayrollOps::cloneStructure(['structure_id' => PayrollOps::ulid(), 'source_structure_id' => $structure, 'code' => 'NEWONE', 'name' => 'n'], $actor),
    ] as $call) {
        $result = PayrollOps::refusal($call);

        expect($result[0])->toBe('structure_not_found');
    }

    expect(PayrollOps::getComponent($component, PayrollWorld::reader())->deletedAt)->not->toBeNull()
        ->and(PayrollOps::getStructure($structure, PayrollWorld::reader())->deletedAt)->not->toBeNull();
});

it('answers a replay in its present state for every create and clone, folding case, whoever sends it, and refuses the keyless first (AC-72, AC-73, AC-64)', function () {
    $actor = PayrollWorld::definer();
    $other = PayrollWorld::actor('definer-two', ['payroll.structures.manage']);
    $source = PayrollSeed::structure('SRC');
    $component = PayrollOps::componentBody(['code' => 'Replay-Me']);
    $structure = PayrollOps::structureBody(['code' => 'Replay-Struct']);
    $clone = [...PayrollOps::structureBody(['code' => 'Replay-Clone']), 'source_structure_id' => $source];

    $first = [
        PayrollOps::createComponent($component, $actor),
        PayrollOps::createStructure($structure, $actor),
        PayrollOps::cloneStructure($clone, $actor),
    ];

    // Present state: renamed, deactivated, and for the structures deleted since.
    PayrollOps::updateComponent($component['component_id'], ['name' => 'Renamed'], $actor);
    PayrollOps::deactivateComponent($component['component_id'], $actor);
    PayrollOps::deleteComponent($component['component_id'], $actor);
    PayrollOps::deleteStructure($structure['structure_id'], $actor);
    PayrollOps::deleteStructure($clone['structure_id'], $actor);
    $before = PayrollWorld::snapshot();

    $replays = [
        'component, lower-case id and code, other actor' => PayrollOps::createComponent([...$component, 'component_id' => strtolower($component['component_id']), 'code' => strtolower($component['code']), 'name' => 'Whatever'], $other),
        'structure, lower-case id and code' => PayrollOps::createStructure([...$structure, 'structure_id' => strtolower($structure['structure_id']), 'code' => 'replay-struct', 'description' => 'new text'], $other),
        'clone, lower-case ids, other actor' => PayrollOps::cloneStructure([...$clone, 'structure_id' => strtolower($clone['structure_id']), 'source_structure_id' => strtolower($source), 'name' => 'Other name'], $other),
    ];

    foreach ($replays as $label => $result) {
        expect($result->replayed)->toBeTrue($label);
    }

    expect($replays['component, lower-case id and code, other actor']->view->name)->toBe('Renamed')
        ->and($replays['component, lower-case id and code, other actor']->view->deletedAt)->not->toBeNull()
        ->and($replays['component, lower-case id and code, other actor']->view->createdBy)->toBe($first[0]->view->createdBy)
        ->and($replays['structure, lower-case id and code']->view->deletedAt)->not->toBeNull()
        ->and($replays['clone, lower-case ids, other actor']->view->clonedFromId)->toBe($source)
        ->and(PayrollWorld::snapshot())->toBe($before);

    // The key is judged before the look-up: the same replay by a caller without it is not_permitted.
    foreach ([PayrollWorld::reader(), PayrollWorld::nobody(), null] as $keyless) {
        expect(PayrollOps::refusal(fn () => PayrollOps::createComponent($component, $keyless)))->toBe(['not_permitted', null, []])
            ->and(PayrollOps::refusal(fn () => PayrollOps::createStructure($structure, $keyless)))->toBe(['not_permitted', null, []])
            ->and(PayrollOps::refusal(fn () => PayrollOps::cloneStructure($clone, $keyless)))->toBe(['not_permitted', null, []]);
    }

    expect(PayrollWorld::snapshot())->toBe($before);
});

it('refuses a create under a clone\'s id and a clone under a created structure\'s id as a conflict naming structure_id, with the code equal (AC-72.a)', function () {
    $actor = PayrollWorld::definer();
    $source = PayrollSeed::structure('SRC');
    $other = PayrollSeed::structure('OTHER-SRC');

    $clone = [...PayrollOps::structureBody(['code' => 'THE-CODE']), 'source_structure_id' => $source];
    PayrollOps::cloneStructure($clone, $actor);

    $created = PayrollOps::structureBody(['code' => 'MADE-CODE']);
    PayrollOps::createStructure($created, $actor);
    $before = PayrollWorld::snapshot();

    $conflict = ['idempotency_conflict', 'structure_id', []];

    // Create finds a clone, with the identical code.
    expect(PayrollOps::refusal(fn () => PayrollOps::createStructure(['structure_id' => $clone['structure_id'], 'code' => 'THE-CODE', 'name' => 'x'], $actor)))->toBe($conflict)
        // Clone finds a created structure, with the identical code and any source.
        ->and(PayrollOps::refusal(fn () => PayrollOps::cloneStructure(['structure_id' => $created['structure_id'], 'source_structure_id' => $source, 'code' => 'MADE-CODE', 'name' => 'x'], $actor)))->toBe($conflict)
        // Clone finds a clone of another source, and one of the same source with another code.
        ->and(PayrollOps::refusal(fn () => PayrollOps::cloneStructure([...$clone, 'source_structure_id' => $other], $actor)))->toBe($conflict)
        ->and(PayrollOps::refusal(fn () => PayrollOps::cloneStructure([...$clone, 'code' => 'ANOTHER'], $actor)))->toBe($conflict)
        // A clone under its own source's id: the source is a created structure.
        ->and(PayrollOps::refusal(fn () => PayrollOps::cloneStructure(['structure_id' => $source, 'source_structure_id' => $source, 'code' => 'SRC', 'name' => 'x'], $actor)))->toBe($conflict)
        ->and(PayrollWorld::snapshot())->toBe($before);

    // The matching replays still replay.
    expect(PayrollOps::cloneStructure($clone, $actor)->replayed)->toBeTrue()
        ->and(PayrollOps::createStructure($created, $actor)->replayed)->toBeTrue();
});

it('leaves every table and the audit table exactly as they were when the audit write fails, for all twelve writes (AC-74)', function () {
    $actor = PayrollWorld::definer();
    [$structure, $meal, $epf] = qa48Structure('ATOM');
    $unused = PayrollSeed::component('UNUSED');
    $emptyStructure = PayrollSeed::structure('EMPTY');
    $inactiveComponent = PayrollSeed::component('INACT', ['is_active' => false]);
    $inactiveStructure = PayrollSeed::structure('INACTS', ['is_active' => false]);
    $deletable = PayrollSeed::structure('DELME');
    $before = PayrollWorld::snapshot();

    $writes = [
        'create component' => fn () => PayrollOps::createComponent(PayrollOps::componentBody(['code' => 'NEWC']), $actor),
        'update component' => fn () => PayrollOps::updateComponent($unused, ['name' => 'Changed', 'kind' => 'deduction', 'is_taxable' => false], $actor),
        'deactivate component' => fn () => PayrollOps::deactivateComponent($unused, $actor),
        'reactivate component' => fn () => PayrollOps::reactivateComponent($inactiveComponent, $actor),
        'delete component' => fn () => PayrollOps::deleteComponent($unused, $actor),
        'create structure' => fn () => PayrollOps::createStructure(PayrollOps::structureBody(['code' => 'NEWS']), $actor),
        'update structure' => fn () => PayrollOps::updateStructure($structure, ['name' => 'Changed', 'description' => 'd'], $actor),
        'deactivate structure' => fn () => PayrollOps::deactivateStructure($structure, $actor),
        'reactivate structure' => fn () => PayrollOps::reactivateStructure($inactiveStructure, $actor),
        'delete structure' => fn () => PayrollOps::deleteStructure($deletable, $actor),
        'replace lines' => fn () => PayrollOps::replaceLines(['structure_id' => $emptyStructure, 'lines' => [['component_id' => $meal, 'amount' => '5'], ['component_id' => $epf, 'percent' => '5']]], $actor),
        'clone' => fn () => PayrollOps::cloneStructure(['structure_id' => PayrollOps::ulid(), 'source_structure_id' => $structure, 'code' => 'NEWCL', 'name' => 'n'], $actor),
    ];

    foreach ($writes as $label => $write) {
        $threw = false;

        try {
            PayrollWorld::withFailingAudit($write);
        } catch (\RuntimeException $e) {
            $threw = $e->getMessage() === 'forced failure after the change and the audit row';
        }

        expect($threw)->toBeTrue($label)
            ->and(PayrollWorld::snapshot())->toBe($before, $label);
    }

    // The control: without the forced failure every one of them succeeds and writes exactly one audit row.
    foreach ($writes as $label => $write) {
        $rows = count(PayrollWorld::auditRows());
        $write();

        expect(count(PayrollWorld::auditRows()))->toBe($rows + 1, $label);
    }
});

it('writes nothing and no audit row for any no-change update, in either family, and changes no updated_at (AC-15, AC-19, AC-22)', function () {
    $actor = PayrollWorld::definer();
    [$structure, $meal, $epf] = qa48Structure('NOOP');
    PayrollSeed::connection()->table('salary_structures')->where('id', $structure)->update(['description' => 'Kept text']);
    $before = PayrollWorld::snapshot();

    foreach ([
        fn () => PayrollOps::updateComponent($meal, ['name' => 'Component NOOP-MEAL'], $actor),
        fn () => PayrollOps::updateComponent($meal, ['name' => '  Component NOOP-MEAL  ', 'kind' => 'earning', 'calculation' => 'fixed', 'is_taxable' => true], $actor),
        fn () => PayrollOps::updateComponent($epf, ['kind' => 'deduction', 'calculation' => 'percent_of_basic', 'is_taxable' => false], $actor),
        fn () => PayrollOps::updateStructure($structure, ['name' => 'Structure NOOP'], $actor),
        fn () => PayrollOps::updateStructure($structure, ['name' => ' Structure NOOP ', 'description' => ' Kept text '], $actor),
        fn () => PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => [['component_id' => $epf, 'percent' => '8.00'], ['component_id' => $meal, 'amount' => '1500']]], $actor),
    ] as $i => $call) {
        $call();

        expect(PayrollWorld::snapshot())->toBe($before, 'no-op #'.$i);
    }
});

it('treats a line whose mode changes at an equal number as a change: the amount line goes, the percent line comes, the audit names it changed (AC-22, AC-67.a)', function () {
    $actor = PayrollWorld::definer();
    $structure = PayrollSeed::structure('MODE');
    $component = PayrollSeed::component('MODE-C');
    PayrollSeed::line($structure, $component, ['amount' => '5.0000']);

    // The component's method is changed behind the handlers' back, so the same component can now take a percent.
    PayrollSeed::connection()->table('pay_components')->where('id', $component)->update(['calculation' => 'percent_of_basic']);

    $view = PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => [['component_id' => $component, 'percent' => '5']]], $actor);
    $rows = PayrollSeed::connection()->table('salary_structure_components')->where('structure_id', $structure)->get();

    expect($view->lines)->toHaveCount(1)
        ->and($view->lines[0]->amount)->toBeNull()
        ->and($view->lines[0]->percent)->toBe('5.0000')
        ->and($rows)->toHaveCount(1)
        ->and($rows[0]->amount)->toBeNull()
        ->and(json_decode((string) PayrollWorld::auditRows()[0]['after'], true)['components_changed'])->toBe([$component]);
});

it('conflicts when exactly one of code, kind, calculation or is_taxable differs under a stored id, each alone (AC-73)', function () {
    $actor = PayrollWorld::definer();
    $base = PayrollOps::componentBody(['code' => 'ONE-FIELD', 'kind' => 'deduction', 'calculation' => 'fixed', 'is_taxable' => false]);
    PayrollOps::createComponent($base, $actor);

    foreach ([
        'code' => ['code' => 'ONE-FIELD-2'],
        'kind' => ['kind' => 'earning'],
        'calculation' => ['calculation' => 'percent_of_basic'],
    ] as $label => $change) {
        expect(PayrollOps::refusal(fn () => PayrollOps::createComponent([...$base, ...$change], $actor)))->toBe(['idempotency_conflict', 'component_id', []], $label);
    }

    $earning = PayrollOps::componentBody(['code' => 'EARN-ONE', 'kind' => 'earning', 'calculation' => 'fixed', 'is_taxable' => true]);
    PayrollOps::createComponent($earning, $actor);

    expect(PayrollOps::refusal(fn () => PayrollOps::createComponent([...$earning, 'is_taxable' => false], $actor)))->toBe(['idempotency_conflict', 'component_id', []])
        ->and(PayrollOps::createComponent([...$earning, 'name' => 'Only the name differs'], $actor)->replayed)->toBeTrue();

    // The same for a structure: the code alone, and for a clone the source alone and the code alone.
    $source = PayrollSeed::structure('SRC');
    $other = PayrollSeed::structure('SRC-2');
    $structure = PayrollOps::structureBody(['code' => 'S-ONE']);
    PayrollOps::createStructure($structure, $actor);
    $clone = [...PayrollOps::structureBody(['code' => 'C-ONE']), 'source_structure_id' => $source];
    PayrollOps::cloneStructure($clone, $actor);

    expect(PayrollOps::refusal(fn () => PayrollOps::createStructure([...$structure, 'code' => 'S-TWO'], $actor)))->toBe(['idempotency_conflict', 'structure_id', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::cloneStructure([...$clone, 'code' => 'C-TWO'], $actor)))->toBe(['idempotency_conflict', 'structure_id', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::cloneStructure([...$clone, 'source_structure_id' => $other], $actor)))->toBe(['idempotency_conflict', 'structure_id', []])
        ->and(PayrollOps::cloneStructure([...$clone, 'name' => 'x', 'description' => 'y'], $actor)->replayed)->toBeTrue();
});

it('looks the source up, then the code, then inserts, for a clone and for both creates, so a taken code is refused by the look and not left to the unique key (AC-23, AC-81)', function () {
    $actor = PayrollWorld::definer();
    $source = PayrollSeed::structure('SRC');
    PayrollSeed::line($source, PayrollSeed::component('LINE-C'));

    $position = static function (array $statements, string $pattern): int {
        foreach ($statements as $index => $sql) {
            if (preg_match($pattern, $sql) === 1) {
                return $index;
            }
        }

        return -1;
    };

    $cloned = PayrollWorld::capture(fn () => PayrollOps::cloneStructure([...PayrollOps::structureBody(['code' => 'SEQ-CLONE']), 'source_structure_id' => $source], $actor));
    $created = PayrollWorld::capture(fn () => PayrollOps::createStructure(PayrollOps::structureBody(['code' => 'SEQ-STRUCT']), $actor));
    $component = PayrollWorld::capture(fn () => PayrollOps::createComponent(PayrollOps::componentBody(['code' => 'SEQ-COMP']), $actor));

    $cloneCodeLook = $position($cloned['statements'], '/select .* from "salary_structures" where "code" = \?/');
    $cloneInsert = $position($cloned['statements'], '/^insert into "salary_structures"/');
    $cloneLines = $position($cloned['statements'], '/^insert into "salary_structure_components"/');
    $structCodeLook = $position($created['statements'], '/select .* from "salary_structures" where "code" = \?/');
    $structInsert = $position($created['statements'], '/^insert into "salary_structures"/');
    $componentCodeLook = $position($component['statements'], '/select .* from "pay_components" where "code" = \?/');
    $componentInsert = $position($component['statements'], '/^insert into "pay_components"/');

    expect($cloneCodeLook)->toBeGreaterThanOrEqual(0)
        ->and($cloneInsert)->toBeGreaterThan($cloneCodeLook)
        ->and($cloneLines)->toBeGreaterThan($cloneInsert)
        ->and($structCodeLook)->toBeGreaterThanOrEqual(0)
        ->and($structInsert)->toBeGreaterThan($structCodeLook)
        ->and($componentCodeLook)->toBeGreaterThanOrEqual(0)
        ->and($componentInsert)->toBeGreaterThan($componentCodeLook);
});
