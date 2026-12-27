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
| QA T-048 - two tenants, the same ids, codes and actors (AC-85, AC-72, AC-11)
|--------------------------------------------------------------------------
|
| The developer's tenancy test seeds a component, a structure and a line in
| both tenants and compares the reads. This one drives the WRITE side across
| the boundary: a code, an id and a replay in one tenant must mean nothing in
| the other; an actor of one tenant is nobody in the other; a clone and a
| replacement never see the other tenant's lines; and the audit rows land in
| the tenant that wrote them.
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

it('lets the same code and the same id live independently in two tenants, with no replay, no code holder and no actor carried across (AC-85, AC-72, AC-11)', function () {
    $definerA = PayrollWorld::definer();
    $body = PayrollOps::componentBody(['code' => 'SHARED']);
    $structureBody = PayrollOps::structureBody(['code' => 'SHARED-S']);

    $a = PayrollOps::createComponent($body, $definerA);
    PayrollOps::createStructure($structureBody, $definerA);

    expect($a->replayed)->toBeFalse();

    AccessTenantFixture::switchTo('tenant-b');
    PayrollSeed::fixClock();
    $definerB = PayrollSeed::actor('definer-b', ['payroll.structures.manage']);
    $readerB = PayrollSeed::actor('reader-b', ['payroll.structures.view']);

    // B has none of A's rows: the same id and code are new here, not a replay and not a holder.
    expect(PayrollSeed::count('pay_components'))->toBe(0)
        ->and(PayrollSeed::count('salary_structures'))->toBe(0)
        ->and(PayrollOps::refusal(fn () => PayrollOps::getComponent($body['component_id'], $readerB)))->toBe(['component_not_found', 'component_id', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::getStructure($structureBody['structure_id'], $readerB)))->toBe(['structure_not_found', 'structure_id', []]);

    // A's actor holds the key in A, and is nobody in B.
    expect(PayrollOps::refusal(fn () => PayrollOps::createComponent(PayrollOps::componentBody(['code' => 'FROM-A']), $definerA)))->toBe(['not_permitted', null, []])
        ->and(PayrollSeed::count('pay_components'))->toBe(0);

    $b = PayrollOps::createComponent([...$body, 'name' => 'B name'], $definerB);

    expect($b->replayed)->toBeFalse()
        ->and($b->view->name)->toBe('B name')
        ->and($b->view->createdBy)->toBe($definerB)
        ->and(PayrollOps::createStructure($structureBody, $definerB)->replayed)->toBeFalse();

    // Back in A the row is A's: a replay, the A name, and a code in use there by A's own id.
    AccessTenantFixture::switchTo('tenant-a');
    PayrollSeed::fixClock();

    $again = PayrollOps::createComponent([...$body, 'name' => 'ignored'], $definerA);

    expect($again->replayed)->toBeTrue()
        ->and($again->view->name)->toBe($body['name'])
        ->and(PayrollOps::refusal(fn () => PayrollOps::createComponent(PayrollOps::componentBody(['code' => 'shared']), $definerA)))->toBe(['code_in_use', 'code', ['holder_id' => $body['component_id']]]);
});

it('never lets a clone, a replacement or a delete see the other tenant\'s rows, and writes the audit row in the writing tenant only (AC-85)', function () {
    $definerA = PayrollWorld::definer();
    $structure = PayrollSeed::structure('ONLY-A', ['id' => str_pad('0QA48STRCT', 26, '0')]);
    $component = PayrollSeed::component('ONLY-A-C', ['id' => str_pad('0QA48C0MP', 26, '0')]);
    PayrollSeed::line($structure, $component, ['amount' => '4242.0000']);

    AccessTenantFixture::switchTo('tenant-b');
    PayrollSeed::fixClock();
    $definerB = PayrollSeed::actor('definer-b', ['payroll.structures.manage']);
    $readerB = PayrollSeed::actor('reader-b', ['payroll.structures.view']);
    $beforeB = PayrollWorld::snapshot();

    // B cannot clone, replace, delete, update or deactivate A's rows, and a component of A is not a component in B.
    expect(PayrollOps::refusal(fn () => PayrollOps::cloneStructure(['structure_id' => PayrollOps::ulid(), 'source_structure_id' => $structure, 'code' => 'COPY', 'name' => 'n'], $definerB)))->toBe(['structure_not_found', 'source_structure_id', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => []], $definerB)))->toBe(['structure_not_found', 'structure_id', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::deleteStructure($structure, $definerB)))->toBe(['structure_not_found', 'structure_id', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::updateStructure($structure, ['name' => 'x'], $definerB)))->toBe(['structure_not_found', 'structure_id', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::deactivateComponent($component, $definerB)))->toBe(['component_not_found', 'component_id', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::deleteComponent($component, $definerB)))->toBe(['component_not_found', 'component_id', []])
        ->and(PayrollOps::listStructures([], null, null, null, $readerB)->items)->toBe([])
        ->and(PayrollOps::listComponents([], null, null, null, $readerB)->items)->toBe([])
        ->and(PayrollWorld::snapshot())->toBe($beforeB);

    $ownComponent = PayrollSeed::component('B-ONLY');
    $ownStructure = PayrollSeed::structure('B-ONLY-S');

    // B replacing its own structure with A's component id is a missing component in B.
    expect(PayrollOps::refusal(fn () => PayrollOps::replaceLines(['structure_id' => $ownStructure, 'lines' => [['component_id' => $component, 'amount' => '1']]], $definerB)))->toBe(['component_not_found', 'lines.0.component_id', []]);

    PayrollOps::replaceLines(['structure_id' => $ownStructure, 'lines' => [['component_id' => $ownComponent, 'amount' => '2']]], $definerB);
    $auditB = count(PayrollWorld::auditRows());

    AccessTenantFixture::switchTo('tenant-a');
    PayrollSeed::fixClock();

    // A is exactly as it was, and has none of B's audit rows.
    expect(PayrollSeed::count('pay_components'))->toBe(1)
        ->and(PayrollSeed::count('salary_structures'))->toBe(1)
        ->and(PayrollSeed::count('salary_structure_components'))->toBe(1)
        ->and(PayrollOps::getStructure($structure, PayrollSeed::actor('reader-a', ['payroll.structures.view']))->lines[0]->amount)->toBe('4242.0000')
        ->and(PayrollWorld::auditRows())->toBe([]);

    PayrollOps::updateStructure($structure, ['name' => 'A renamed'], $definerA);

    AccessTenantFixture::switchTo('tenant-b');
    PayrollSeed::fixClock();

    expect(count(PayrollWorld::auditRows()))->toBe($auditB)
        ->and(PayrollOps::getStructure($ownStructure, $readerB)->name)->toBe('Structure B-ONLY-S');
});
