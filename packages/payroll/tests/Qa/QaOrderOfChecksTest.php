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
| QA T-048 - the order of checks over EVERY pair of violations, not only the
| adjacent ones (AC-14, AC-15.a, AC-18, AC-21.a, AC-22.a, AC-23).
|--------------------------------------------------------------------------
|
| A request that breaks rules i and j (i before j in the specified order) must
| report i. The developer's tests build one request per adjacent pair; if i
| beats i+1 and i+1 beats i+2 the order is only transitive when each
| check is a distinct step, which a refactor that merges two steps would break
| for a non-adjacent pair first. Violations are applied last-check-first so an
| earlier violation overwrites a later one that shares a field.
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
 * @param  list<array{0: string, 1: callable, 2: array{0: string, 1: ?string}}>  $violations  in the specified order
 * @param  callable(array<string, mixed>, ?string): mixed  $send
 * @param  callable(): array<string, mixed>  $fresh
 * @return array<string, mixed>
 */
function qa48AllPairs(array $violations, callable $fresh, callable $send, string $goodActor): array
{
    $failures = [];
    $pairs = 0;
    $count = count($violations);

    for ($i = 0; $i < $count; $i++) {
        for ($j = $i + 1; $j < $count; $j++) {
            $body = $fresh();
            $actor = $goodActor;

            foreach ([$j, $i] as $which) {
                [, $apply] = $violations[$which];
                $apply($body, $actor);
            }

            $result = PayrollOps::refusal(fn () => $send($body, $actor));
            $pairs++;

            $expected = $violations[$i][2];

            if ($result === null || [$result[0], $result[1]] !== $expected) {
                $failures[$violations[$i][0].' vs '.$violations[$j][0]] = $result === null ? 'NOT REFUSED' : [$result[0], $result[1]];
            }
        }
    }

    fwrite(STDOUT, sprintf("\nQA order of checks: %d violations, %d pairs examined\n", $count, $pairs));

    return $failures;
}

it('reports the earlier of any two violations of a component create (AC-14)', function () {
    $good = PayrollWorld::definer();
    $taken = PayrollSeed::component('TAKEN');
    $serial = 0;

    $violations = [
        ['key', function (&$body, &$actor) {
            $actor = PayrollWorld::reader();
        }, ['not_permitted', null]],
        ['unknown key', function (&$body) {
            $body['zzz'] = 1;
        }, ['unknown_field', 'zzz']],
        ['component_id', function (&$body) {
            $body['component_id'] = 'x';
        }, ['validation', 'component_id']],
        ['code', function (&$body) {
            $body['code'] = 'a b';
        }, ['invalid_code', 'code']],
        ['name', function (&$body) {
            $body['name'] = '';
        }, ['validation', 'name']],
        ['kind', function (&$body) {
            $body['kind'] = 'x';
        }, ['validation', 'kind']],
        ['calculation', function (&$body) {
            $body['calculation'] = 'x';
        }, ['validation', 'calculation']],
        ['is_taxable', function (&$body) {
            $body['is_taxable'] = 'x';
        }, ['validation', 'is_taxable']],
        ['combination', function (&$body) {
            $body['kind'] = 'earning';
            $body['calculation'] = 'percent_of_gross';
        }, ['base_not_allowed', 'calculation']],
        ['replay conflict', function (&$body) {
            PayrollSeed::component('SEED'.dechex(random_int(1, 999999)), ['id' => $body['component_id']]);
        }, ['idempotency_conflict', 'component_id']],
        ['code in use', function (&$body) {
            $body['code'] = 'TAKEN';
        }, ['code_in_use', 'code']],
    ];

    $failures = qa48AllPairs(
        $violations,
        function () use (&$serial): array {
            $serial++;

            return PayrollOps::componentBody(['code' => 'OK'.$serial]);
        },
        fn (array $body, ?string $actor) => PayrollOps::createComponent($body, $actor),
        $good,
    );

    expect($failures)->toBe([]);
});

it('reports the earlier of any two violations of a structure create (AC-18)', function () {
    $good = PayrollWorld::definer();
    PayrollSeed::structure('TAKEN');
    $serial = 0;

    $violations = [
        ['key', function (&$body, &$actor) {
            $actor = PayrollWorld::reader();
        }, ['not_permitted', null]],
        ['unknown key', function (&$body) {
            $body['zzz'] = 1;
        }, ['unknown_field', 'zzz']],
        ['structure_id', function (&$body) {
            $body['structure_id'] = 'x';
        }, ['validation', 'structure_id']],
        ['code', function (&$body) {
            $body['code'] = 'a b';
        }, ['invalid_code', 'code']],
        ['name', function (&$body) {
            $body['name'] = '';
        }, ['validation', 'name']],
        ['description', function (&$body) {
            $body['description'] = str_repeat('d', 501);
        }, ['validation', 'description']],
        ['replay conflict', function (&$body) {
            PayrollSeed::structure('SEED'.dechex(random_int(1, 999999)), ['id' => $body['structure_id']]);
        }, ['idempotency_conflict', 'structure_id']],
        ['code in use', function (&$body) {
            $body['code'] = 'TAKEN';
        }, ['code_in_use', 'code']],
    ];

    $failures = qa48AllPairs(
        $violations,
        function () use (&$serial): array {
            $serial++;

            return PayrollOps::structureBody(['code' => 'OK'.$serial]);
        },
        fn (array $body, ?string $actor) => PayrollOps::createStructure($body, $actor),
        $good,
    );

    expect($failures)->toBe([]);
});

it('reports the earlier of any two violations of a clone, the replay look-up before the source before the taken code (AC-23)', function () {
    $good = PayrollWorld::definer();
    $source = PayrollSeed::structure('SOURCE');
    PayrollSeed::structure('TAKEN');
    $serial = 0;

    $violations = [
        ['key', function (&$body, &$actor) {
            $actor = PayrollWorld::reader();
        }, ['not_permitted', null]],
        ['unknown key', function (&$body) {
            $body['zzz'] = 1;
        }, ['unknown_field', 'zzz']],
        ['structure_id', function (&$body) {
            $body['structure_id'] = 'x';
        }, ['validation', 'structure_id']],
        ['source_structure_id', function (&$body) {
            $body['source_structure_id'] = 'x';
        }, ['validation', 'source_structure_id']],
        ['code', function (&$body) {
            $body['code'] = 'a b';
        }, ['invalid_code', 'code']],
        ['name', function (&$body) {
            $body['name'] = '';
        }, ['validation', 'name']],
        ['description', function (&$body) {
            $body['description'] = str_repeat('d', 501);
        }, ['validation', 'description']],
        ['replay conflict', function (&$body) {
            PayrollSeed::structure('SEED'.dechex(random_int(1, 999999)), ['id' => $body['structure_id']]);
        }, ['idempotency_conflict', 'structure_id']],
        ['source not found', function (&$body) {
            $body['source_structure_id'] = PayrollOps::ulid();
        }, ['structure_not_found', 'source_structure_id']],
        ['code in use', function (&$body) {
            $body['code'] = 'TAKEN';
        }, ['code_in_use', 'code']],
    ];

    $failures = qa48AllPairs(
        $violations,
        function () use (&$serial, $source): array {
            $serial++;

            return [...PayrollOps::structureBody(['code' => 'OK'.$serial]), 'source_structure_id' => $source];
        },
        fn (array $body, ?string $actor) => PayrollOps::cloneStructure($body, $actor),
        $good,
    );

    expect($failures)->toBe([]);
});

it('judges the AC-13 rules of an update on the resulting values after the read and before the in-use rule, in every combination (AC-15.a)', function () {
    $actor = PayrollWorld::definer();

    // A deduction on gross, in use by a structure line, switched to an earning by `kind` alone: the resulting
    // combination breaks AC-13 and is reported before the in-use rule (the body step could not see the stored value).
    $deduction = PayrollSeed::component('DED', ['kind' => 'deduction', 'calculation' => 'percent_of_gross', 'is_taxable' => false]);
    $structure = PayrollSeed::structure('S');
    PayrollSeed::line($structure, $deduction, ['amount' => null, 'percent' => '5.0000']);

    expect(PayrollOps::refusal(fn () => PayrollOps::updateComponent($deduction, ['kind' => 'earning'], $actor)))->toBe(['base_not_allowed', 'calculation', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::updateComponent($deduction, ['kind' => 'earning', 'name' => 'Renamed'], $actor)))->toBe(['base_not_allowed', 'calculation', []]);

    // An earning that is taxable, in use, switched to a deduction by `kind` alone: is_taxable is the field named.
    $earning = PayrollSeed::component('EARN');
    PayrollSeed::line($structure, $earning);

    expect(PayrollOps::refusal(fn () => PayrollOps::updateComponent($earning, ['kind' => 'deduction'], $actor)))->toBe(['validation', 'is_taxable', []]);

    // The same with both fields supplied makes the combination valid, and the in-use rule then names `kind` first.
    expect(PayrollOps::refusal(fn () => PayrollOps::updateComponent($earning, ['kind' => 'deduction', 'is_taxable' => false], $actor)))->toBe(['field_immutable', 'kind', ['in_use' => ['lines' => 1, 'overrides' => 0]]]);

    // `calculation` alone on a stored earning is judged against the stored kind.
    expect(PayrollOps::refusal(fn () => PayrollOps::updateComponent($earning, ['calculation' => 'percent_of_taxable_gross'], $actor)))->toBe(['base_not_allowed', 'calculation', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::updateComponent($earning, ['calculation' => 'percent_of_basic'], $actor)))->toBe(['field_immutable', 'calculation', ['in_use' => ['lines' => 1, 'overrides' => 0]]]);

    // The in-use rule names the first differing field in the order kind, calculation, is_taxable.
    $free = PayrollSeed::component('FREE', ['kind' => 'deduction', 'calculation' => 'fixed', 'is_taxable' => false]);
    PayrollSeed::override(PayrollSeed::employee('emp-a'), $free);

    expect(PayrollOps::refusal(fn () => PayrollOps::updateComponent($free, ['kind' => 'earning', 'calculation' => 'percent_of_basic', 'is_taxable' => true], $actor)))->toBe(['field_immutable', 'kind', ['in_use' => ['lines' => 0, 'overrides' => 1]]])
        ->and(PayrollOps::refusal(fn () => PayrollOps::updateComponent($free, ['calculation' => 'percent_of_gross', 'is_taxable' => false], $actor)))->toBe(['field_immutable', 'calculation', ['in_use' => ['lines' => 0, 'overrides' => 1]]])
        ->and(PayrollOps::refusal(fn () => PayrollOps::updateComponent($free, ['kind' => 'earning', 'is_taxable' => true], $actor)))->toBe(['field_immutable', 'kind', ['in_use' => ['lines' => 0, 'overrides' => 1]]]);

    // A soft-deleted component is not found whatever the update asks for; a bad body value is judged before the look-up.
    $gone = PayrollSeed::component('GONE', ['deleted_at' => PayrollSeed::NOW]);

    expect(PayrollOps::refusal(fn () => PayrollOps::updateComponent($gone, ['kind' => 'deduction'], $actor)))->toBe(['component_not_found', 'component_id', []])
        ->and(PayrollOps::refusal(fn () => PayrollOps::updateComponent(PayrollOps::ulid(), ['calculation' => 'x'], $actor)))->toBe(['validation', 'calculation', []]);
});

it('judges each line completely before the next inside the transaction: not found, wrong field, inactive, line by line (AC-22.a)', function () {
    $actor = PayrollWorld::definer();
    $structure = PayrollSeed::structure('S');
    $fixed = PayrollSeed::component('FIXED');
    $percent = PayrollSeed::component('PCT', ['kind' => 'deduction', 'calculation' => 'percent_of_basic', 'is_taxable' => false]);
    $inactiveFixed = PayrollSeed::component('OFF', ['is_active' => false]);
    $gone = PayrollSeed::component('GONE', ['deleted_at' => PayrollSeed::NOW]);
    $unknown = PayrollOps::ulid();
    $before = PayrollWorld::snapshot();

    $replace = fn (array $lines) => PayrollOps::refusal(fn () => PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => $lines], $actor));

    // One line that is at once the wrong field and inactive: the wrong field wins.
    $inactivePercent = PayrollSeed::component('OFFP', ['kind' => 'deduction', 'calculation' => 'percent_of_basic', 'is_taxable' => false, 'is_active' => false]);

    expect($replace([['component_id' => $inactivePercent, 'amount' => '5']]))->toBe(['value_mismatch', 'lines.0.amount', []])
        ->and($replace([['component_id' => $inactiveFixed, 'percent' => '5']]))->toBe(['value_mismatch', 'lines.0.percent', []])
        // An earlier line's late-check failure comes before a later line's early-check failure.
        ->and($replace([['component_id' => $inactiveFixed, 'amount' => '5'], ['component_id' => $unknown, 'amount' => '5']]))->toBe(['component_inactive', 'lines.0.component_id', []])
        ->and($replace([['component_id' => $fixed, 'amount' => '5'], ['component_id' => $gone, 'amount' => '5'], ['component_id' => $unknown, 'amount' => '5']]))->toBe(['component_not_found', 'lines.1.component_id', []])
        ->and($replace([['component_id' => $percent, 'amount' => '5'], ['component_id' => $unknown, 'amount' => '5']]))->toBe(['value_mismatch', 'lines.0.amount', []])
        // The structure is judged before any component.
        ->and(PayrollOps::refusal(fn () => PayrollOps::replaceLines(['structure_id' => PayrollOps::ulid(), 'lines' => [['component_id' => $unknown, 'amount' => '5']]], $actor)))->toBe(['structure_not_found', 'structure_id', []]);

    // Frozen is judged before the components: an assigned structure with a missing component is in_use.
    $assigned = PayrollSeed::structure('ASSIGNED');
    PayrollSeed::assignment(PayrollSeed::employee('emp-b'), ['salary_structure_id' => $assigned]);

    expect(PayrollOps::refusal(fn () => PayrollOps::replaceLines(['structure_id' => $assigned, 'lines' => [['component_id' => $unknown, 'amount' => '5']]], $actor)))->toBe(['in_use', 'structure_id', ['assignments' => 1]]);

    // A soft-deleted structure that was also assigned is not found, not in use.
    $deleted = PayrollSeed::structure('DELETED', ['deleted_at' => PayrollSeed::NOW]);
    PayrollSeed::assignment(PayrollSeed::employee('emp-c'), ['salary_structure_id' => $deleted]);

    expect(PayrollOps::refusal(fn () => PayrollOps::replaceLines(['structure_id' => $deleted, 'lines' => []], $actor)))->toBe(['structure_not_found', 'structure_id', []]);

    $after = PayrollWorld::snapshot();

    // No refusal wrote a line or an audit row.
    foreach (['salary_structure_components', 'audit_logs'] as $table) {
        expect($after[$table])->toBe($before[$table]);
    }
});
