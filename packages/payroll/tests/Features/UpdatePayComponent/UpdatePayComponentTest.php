<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Features\UpdatePayComponent;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-048 step E2 - UpdatePayComponent (AC-15, AC-61 definition half, AC-80
| definition half)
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
 * A component named by one line of a live structure and by one override row.
 *
 * @return array{string, string, string}
 */
function upcInUse(string $code = 'MEAL'): array
{
    $component = PayrollSeed::component($code);
    $structure = PayrollSeed::structure('S'.$code);
    PayrollSeed::line($structure, $component);
    PayrollSeed::override(PayrollSeed::employee('emp-'.$code), $component);

    return [$component, $structure, $code];
}

it('renames an in-use component, writes the audit row with the changed field only, and moves nothing else (AC-15)', function () {
    [$component] = upcInUse();
    $actor = PayrollWorld::definer();
    $linesBefore = PayrollSeed::rows('salary_structure_components');

    $view = PayrollOps::updateComponent(strtolower($component), ['name' => '  Meal allowance  '], $actor);

    expect($view->name)->toBe('Meal allowance')
        ->and($view->updatedAt)->toBe(PayrollSeed::NOW)
        ->and(PayrollSeed::rows('salary_structure_components'))->toBe($linesBefore);

    $audit = PayrollWorld::auditRows();

    expect($audit)->toHaveCount(1)
        ->and($audit[0]['action'])->toBe('pay_component_updated')
        ->and(json_decode((string) $audit[0]['before'], true))->toBe(['name' => 'Component MEAL'])
        ->and(json_decode((string) $audit[0]['after'], true))->toBe(['code' => 'MEAL', 'name' => 'Meal allowance']);
});

it('refuses a change of kind, calculation or taxable flag while a live line or an override names the component, with the counts (AC-15)', function () {
    [$component] = upcInUse();
    $actor = PayrollWorld::definer();

    foreach ([
        ['kind', ['kind' => 'deduction', 'is_taxable' => false]],
        ['calculation', ['calculation' => 'percent_of_basic']],
        ['is_taxable', ['is_taxable' => false]],
    ] as [$field, $change]) {
        expect(PayrollOps::refusal(fn () => PayrollOps::updateComponent($component, $change, $actor)))
            ->toBe(['field_immutable', $field === 'kind' || isset($change['kind']) ? 'kind' : $field, ['in_use' => ['lines' => 1, 'overrides' => 1]]]);
    }

    expect(PayrollWorld::auditRows())->toBe([])
        ->and(PayrollSeed::row('pay_components', $component)['kind'])->toBe('earning');
});

it('refuses on an override row alone, and succeeds once nothing names the component (AC-15 control)', function () {
    $component = PayrollSeed::component('MEAL');
    $actor = PayrollWorld::definer();
    $override = PayrollSeed::override(PayrollSeed::employee('emp-1'), $component, ['amount' => null, 'percent' => null]);

    expect(PayrollOps::refusal(fn () => PayrollOps::updateComponent($component, ['calculation' => 'percent_of_basic'], $actor)))
        ->toBe(['field_immutable', 'calculation', ['in_use' => ['lines' => 0, 'overrides' => 1]]]);

    // A cleared override row still counts as a row; only removing the row frees the component, and that is raw here.
    PayrollSeed::connection()->table('employee_salary_components')->where('id', $override)->delete();

    expect(PayrollOps::updateComponent($component, ['calculation' => 'percent_of_basic'], $actor)->calculation)->toBe('percent_of_basic');
});

it('does not count a line of a soft-deleted structure as a use (AC-15)', function () {
    $component = PayrollSeed::component('MEAL');
    $dead = PayrollSeed::structure('DEAD', ['deleted_at' => PayrollSeed::NOW]);
    PayrollSeed::line($dead, $component);

    expect(PayrollOps::updateComponent($component, ['is_taxable' => false], PayrollWorld::definer())->isTaxable)->toBeFalse();
});

it('judges the combination rules on the resulting values, after the lookup and before the in-use rule (AC-15.a)', function () {
    $actor = PayrollWorld::definer();
    $deduction = PayrollSeed::component('TAX', ['kind' => 'deduction', 'calculation' => 'percent_of_gross', 'is_taxable' => false]);
    [$inUse] = upcInUse();

    // A deduction on gross turned into an earning alone is judged against the stored method.
    expect(PayrollOps::refusal(fn () => PayrollOps::updateComponent($deduction, ['kind' => 'earning'], $actor)))->toBe(['base_not_allowed', 'calculation', []])
        // A taxable flag alone on a deduction is judged against the stored kind.
        ->and(PayrollOps::refusal(fn () => PayrollOps::updateComponent($deduction, ['is_taxable' => true], $actor)))->toBe(['validation', 'is_taxable', []])
        // Both supplied are judged before the lookup, so an unknown id still reports the pair.
        ->and(PayrollOps::refusal(fn () => PayrollOps::updateComponent(PayrollOps::ulid(), ['kind' => 'earning', 'calculation' => 'percent_of_gross'], $actor)))->toBe(['base_not_allowed', 'calculation', []])
        // The resulting-value rule is reported after component_not_found and before field_immutable.
        ->and(PayrollOps::refusal(fn () => PayrollOps::updateComponent(PayrollOps::ulid(), ['is_taxable' => true], $actor)))->toBe(['component_not_found', 'component_id', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::updateComponent($inUse, ['calculation' => 'percent_of_gross'], $actor)))->toBe(['base_not_allowed', 'calculation', []]);
});

it('writes nothing for an update whose values all equal the stored ones (AC-15)', function () {
    $component = PayrollSeed::component('MEAL');
    $before = PayrollWorld::snapshot();
    $captured = PayrollWorld::capture(fn () => PayrollOps::updateComponent($component, ['name' => 'Component MEAL', 'kind' => 'earning', 'calculation' => 'fixed', 'is_taxable' => true], PayrollWorld::definer()));

    expect(PayrollWorld::snapshot())->toBe($before)
        ->and($captured['result']->updatedAt)->toBe(PayrollSeed::NOW);

    // No write reaches a payroll table or the audit table (the permission check may touch its own cache).
    foreach ($captured['statements'] as $sql) {
        if (preg_match('/\b(pay_components|salary_structures?|salary_structure_components|employee_salary_\w+|audit_logs)\b/', $sql) === 1) {
            expect(preg_match('/^\s*(insert|update|delete)\b/i', $sql))->toBe(0, $sql);
        }
    }
});

it('refuses code as field_immutable even beside an unknown key, is_active as not_updatable_here, an empty body, and a malformed id first (AC-15)', function () {
    $component = PayrollSeed::component('MEAL');
    $actor = PayrollWorld::definer();

    expect(PayrollOps::refusal(fn () => PayrollOps::updateComponent($component, ['code' => 'X', 'bogus' => 1], $actor)))->toBe(['field_immutable', 'code', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::updateComponent($component, ['is_active' => false], $actor)))->toBe(['not_updatable_here', 'is_active', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::updateComponent($component, ['bogus' => 1, 'worse' => 2], $actor)))->toBe(['unknown_field', 'bogus', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::updateComponent($component, [], $actor)))->toBe(['validation', 'fields', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::updateComponent('nope', ['code' => 'X'], $actor)))->toBe(['validation', 'component_id', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::updateComponent($component, ['name' => ''], $actor)))->toBe(['validation', 'name', []]);
});

it('reports an unknown and a soft-deleted component as component_not_found (AC-15)', function () {
    $gone = PayrollSeed::component('GONE', ['deleted_at' => PayrollSeed::NOW]);
    $actor = PayrollWorld::definer();

    expect(PayrollOps::refusal(fn () => PayrollOps::updateComponent(PayrollOps::ulid(), ['name' => 'x'], $actor)))->toBe(['component_not_found', 'component_id', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::updateComponent($gone, ['name' => 'x'], $actor)))->toBe(['component_not_found', 'component_id', []]);
});

it('takes the lock read first, then the plain read, then the two census reads, then the write (AC-80 construction)', function () {
    $component = PayrollSeed::component('MEAL');
    $captured = PayrollWorld::capture(fn () => PayrollOps::updateComponent($component, ['calculation' => 'percent_of_basic'], PayrollWorld::definer()));

    $tables = array_map(static function (string $sql): string {
        preg_match('/(?:from|into|update)\s+"?(\w+)"?/i', $sql, $match);

        return ($match[1] ?? '?').':'.strtolower(strtok(ltrim($sql), ' '));
    }, $captured['statements']);

    // Permission is read first (access tables); from the first pay_components statement on, the order is fixed.
    $own = array_values(array_filter($tables, static fn (string $entry): bool => str_starts_with($entry, 'pay_components') || str_starts_with($entry, 'salary_structure_components') || str_starts_with($entry, 'employee_salary_components')));

    expect($captured['begins'])->toBe(1)
        ->and(array_slice($own, 0, 5))->toBe([
            'pay_components:select', 'pay_components:select', 'salary_structure_components:select', 'employee_salary_components:select', 'pay_components:update',
        ]);
});
