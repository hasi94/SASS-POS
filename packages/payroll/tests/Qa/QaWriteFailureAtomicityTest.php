<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Qa;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Support\PayrollWriteFailed;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use PDOException;
use Tests\TestCase;
use Throwable;

/*
|--------------------------------------------------------------------------
| QA T-048 - a real database failure at each statement of each write, through
| the real handler (AC-69, AC-74, AC-68).
|--------------------------------------------------------------------------
|
| The developer forces a failure on each WRITER statement. This forces it
| through the HANDLER, at the statement that follows an earlier successful one
| (a clone's line insert after its structure insert, a replacement's insert
| after its deletes, the structure touch after both), so the test proves the
| whole transaction goes with it, that the failure is the sanitized one, that
| nothing is retried as if it were a deadlock, and that no bound value, no
| statement and no driver text reaches a reader.
*/

uses(TestCase::class);

const QA48_DRIVER = 'QA-DRIVER-TEXT-do-not-leak';

beforeEach(function () {
    PayrollWorld::boot();
});

afterEach(function () {
    PayrollWorld::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

function qa48Trigger(string $table, string $event): string
{
    $name = 'qa48_'.$table.'_'.$event;
    PayrollSeed::connection()->unprepared(sprintf("create trigger %s before %s on %s begin select raise(abort, '%s'); end", $name, $event, $table, QA48_DRIVER));

    return $name;
}

function qa48Everything(Throwable $failure): string
{
    $text = '';

    for ($e = $failure; $e !== null; $e = $e->getPrevious()) {
        $text .= $e->getMessage()."\n".$e->__toString()."\n".$e->getTraceAsString()."\n".json_encode($e instanceof PDOException ? $e->errorInfo : null)."\n";
    }

    return $text;
}

it('rolls back the whole write, throws the sanitized failure once and never retries it, for each statement of each handler (AC-69, AC-74)', function () {
    $ini = ini_set('zend.exception_ignore_args', '1');
    $actor = PayrollWorld::definer();
    $sentinelName = 'sentinel-name-55555.5555-77.7777-987654.3210';

    $unused = PayrollSeed::component('UNUSED');
    $inactive = PayrollSeed::component('INACTIVE', ['is_active' => false]);
    $meal = PayrollSeed::component('MEAL');
    $epf = PayrollSeed::component('EPF', ['kind' => 'deduction', 'calculation' => 'percent_of_basic', 'is_taxable' => false]);
    $structure = PayrollSeed::structure('OFFICE');
    PayrollSeed::line($structure, $meal, ['amount' => '1500.0000']);
    $inactiveStructure = PayrollSeed::structure('OFFICE-OFF', ['is_active' => false]);
    $deletable = PayrollSeed::structure('DELETABLE');
    $empty = PayrollSeed::structure('EMPTY');
    $before = PayrollWorld::snapshot();

    // [label, table, event, call]
    $cases = [
        ['create component', 'pay_components', 'insert', fn () => PayrollOps::createComponent(PayrollOps::componentBody(['code' => 'NEWC', 'name' => $sentinelName]), $actor)],
        ['update component', 'pay_components', 'update', fn () => PayrollOps::updateComponent($unused, ['name' => $sentinelName], $actor)],
        ['deactivate component', 'pay_components', 'update', fn () => PayrollOps::deactivateComponent($unused, $actor)],
        ['reactivate component', 'pay_components', 'update', fn () => PayrollOps::reactivateComponent($inactive, $actor)],
        ['delete component', 'pay_components', 'update', fn () => PayrollOps::deleteComponent($unused, $actor)],
        ['create structure', 'salary_structures', 'insert', fn () => PayrollOps::createStructure(PayrollOps::structureBody(['code' => 'NEWS', 'description' => $sentinelName]), $actor)],
        ['update structure', 'salary_structures', 'update', fn () => PayrollOps::updateStructure($structure, ['description' => $sentinelName], $actor)],
        ['deactivate structure', 'salary_structures', 'update', fn () => PayrollOps::deactivateStructure($structure, $actor)],
        ['reactivate structure', 'salary_structures', 'update', fn () => PayrollOps::reactivateStructure($inactiveStructure, $actor)],
        ['delete structure', 'salary_structures', 'update', fn () => PayrollOps::deleteStructure($deletable, $actor)],
        ['replace lines: the touch, after the deletes and the inserts', 'salary_structures', 'update', fn () => PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => [['component_id' => $epf, 'percent' => '77.7777']]], $actor)],
        ['replace lines: the insert, after the delete', 'salary_structure_components', 'insert', fn () => PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => [['component_id' => $meal, 'amount' => '987654.3210']]], $actor)],
        ['replace lines: the delete', 'salary_structure_components', 'delete', fn () => PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => [['component_id' => $epf, 'percent' => '77.7777']]], $actor)],
        ['replace lines: the first insert into an empty structure', 'salary_structure_components', 'insert', fn () => PayrollOps::replaceLines(['structure_id' => $empty, 'lines' => [['component_id' => $meal, 'amount' => '55555.5555']]], $actor)],
        ['clone: the line copy, after the structure insert', 'salary_structure_components', 'insert', fn () => PayrollOps::cloneStructure(['structure_id' => PayrollOps::ulid(), 'source_structure_id' => $structure, 'code' => 'NEWCL', 'name' => $sentinelName, 'description' => $sentinelName], $actor)],
        ['clone: the structure insert', 'salary_structures', 'insert', fn () => PayrollOps::cloneStructure(['structure_id' => PayrollOps::ulid(), 'source_structure_id' => $structure, 'code' => 'NEWCL2', 'name' => 'n'], $actor)],
    ];

    $examined = 0;

    foreach ($cases as [$label, $table, $event, $call]) {
        $trigger = qa48Trigger($table, $event);

        $captured = PayrollWorld::capture(function () use ($call): ?Throwable {
            try {
                $call();

                return null;
            } catch (Throwable $e) {
                return $e;
            }
        });

        PayrollSeed::connection()->unprepared('drop trigger '.$trigger);

        $failure = $captured['result'];

        expect($failure)->toBeInstanceOf(PayrollWriteFailed::class, $label)
            ->and($failure->getPrevious())->toBeNull($label)
            ->and($captured['begins'])->toBe(1, $label.': one attempt, never retried as a deadlock')
            ->and(PayrollWorld::snapshot())->toBe($before, $label.': everything rolled back');

        $everything = qa48Everything($failure);

        foreach (['sentinel-name', '55555', '77.7777', '987654', QA48_DRIVER, 'insert into', 'update "', 'delete from'] as $needle) {
            expect(str_contains($everything, $needle))->toBeFalse($label.' leaked '.$needle);
        }

        $examined++;
    }

    ini_set('zend.exception_ignore_args', (string) $ini);

    fwrite(STDOUT, "\nQA handler write failures examined: {$examined}\n");

    expect($examined)->toBe(16);

    // The control: with the triggers gone every one of the cases that can run again does succeed.
    expect(PayrollOps::createComponent(PayrollOps::componentBody(['code' => 'NEWC', 'name' => $sentinelName]), $actor)->replayed)->toBeFalse()
        ->and(PayrollOps::replaceLines(['structure_id' => $empty, 'lines' => [['component_id' => $meal, 'amount' => '55555.5555']]], $actor)->lines)->toHaveCount(1);
});
