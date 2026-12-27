<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Features;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-050 step M3 - a soft-deleted employee keeps a readable history and takes
| no further write (T-048 AC-82, AC-83, AC-84)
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
 * What the four salary reads answer for one employee.
 *
 * @return list<mixed>
 */
function sdeReads(string $employee, string $actor): array
{
    $assignments = PayrollOps::listAssignments(['employee_id' => $employee], null, null, $actor);
    $overrides = PayrollOps::listOverrides(['employee_id' => $employee], null, null, $actor);

    expect($assignments->items)->not->toBe([])
        ->and($overrides->items)->not->toBe([]);

    return array_map(serialize(...), [
        $assignments,
        $overrides,
        PayrollOps::getInForce(['employee_id' => $employee, 'date' => '2026-10-15'], $actor),
        PayrollOps::calculate(['employee_id' => $employee, 'date' => '2026-10-15'], $actor),
    ]);
}

it('answers the four reads as before the deletion, and refuses both writes employee_not_found, changing nothing (AC-82, AC-83)', function () {
    $manager = PayrollWorld::salaryManager();
    $reader = PayrollWorld::salaryReader();
    $employee = PayrollSeed::employee('sde-gone');
    $component = PayrollSeed::component('MEAL');
    PayrollOps::assignSalary(PayrollOps::assignmentBody($employee), $manager);
    PayrollOps::setOverride(PayrollOps::overrideBody($employee, $component, ['amount' => '10']), $manager);
    $before = sdeReads($employee, $reader);

    PayrollSeed::connection()->table('employees')->where('id', $employee)->update(['deleted_at' => PayrollSeed::NOW]);
    $rows = PayrollWorld::snapshot();

    expect(sdeReads($employee, $reader))->toBe($before)
        ->and(PayrollOps::refusal(fn () => PayrollOps::assignSalary(PayrollOps::assignmentBody($employee, ['effective_from' => '2026-11-01', 'basic_salary' => '7000']), $manager))[0] ?? null)->toBe('employee_not_found')
        ->and(PayrollOps::refusal(fn () => PayrollOps::setOverride(PayrollOps::overrideBody($employee, $component, ['effective_from' => '2026-11-01', 'amount' => '20']), $manager))[0] ?? null)->toBe('employee_not_found')
        ->and(PayrollWorld::snapshot())->toBe($rows);

    // An id of nobody is the same refusal.
    $nobody = PayrollOps::ulid();

    expect(PayrollOps::refusal(fn () => PayrollOps::assignSalary(PayrollOps::assignmentBody($nobody), $manager))[0] ?? null)->toBe('employee_not_found')
        ->and(PayrollOps::refusal(fn () => PayrollOps::setOverride(PayrollOps::overrideBody($nobody, $component, ['amount' => '1']), $manager))[0] ?? null)->toBe('employee_not_found')
        ->and(PayrollWorld::snapshot())->toBe($rows);
});

it('lists an override whose creator is deleted as before, still naming the creator (AC-84)', function () {
    $manager = PayrollWorld::salaryManager();
    $reader = PayrollWorld::salaryReader();
    $employee = PayrollSeed::employee('sde-creator');
    PayrollOps::setOverride(PayrollOps::overrideBody($employee, PayrollSeed::component('MEAL'), ['amount' => '10']), $manager);
    $read = static fn (): array => array_map(static fn ($view): array => $view->toArray(), PayrollOps::listOverrides(['employee_id' => $employee], null, null, $reader)->items);
    $before = $read();

    PayrollSeed::connection()->table('employees')->where('id', $manager)->update(['deleted_at' => PayrollSeed::NOW]);

    expect($read())->toBe($before)
        ->and($before)->toHaveCount(1)
        ->and($before[0]['created_by'])->toBe($manager);
});

it('refuses a deleted employee as the actor of every salary operation (AC-83, AC-64)', function () {
    $actor = PayrollWorld::everything();
    $employee = PayrollSeed::employee('sde-subject');
    PayrollOps::assignSalary(PayrollOps::assignmentBody($employee), $actor);
    PayrollSeed::connection()->table('employees')->where('id', $actor)->update(['deleted_at' => PayrollSeed::NOW]);
    $rows = PayrollWorld::snapshot();

    foreach ([
        fn () => PayrollOps::assignSalary(PayrollOps::assignmentBody($employee, ['effective_from' => '2026-11-01']), $actor),
        fn () => PayrollOps::setOverride(PayrollOps::overrideBody($employee, PayrollOps::ulid(), ['amount' => '1']), $actor),
        fn () => PayrollOps::listAssignments(['employee_id' => $employee], null, null, $actor),
        fn () => PayrollOps::listOverrides(['employee_id' => $employee], null, null, $actor),
        fn () => PayrollOps::getInForce(['employee_id' => $employee, 'date' => '2026-10-15'], $actor),
        fn () => PayrollOps::calculate(['employee_id' => $employee, 'date' => '2026-10-15'], $actor),
    ] as $call) {
        expect(PayrollOps::refusal($call)[0] ?? null)->toBe('not_permitted');
    }

    expect(PayrollWorld::snapshot())->toBe($rows);
});
