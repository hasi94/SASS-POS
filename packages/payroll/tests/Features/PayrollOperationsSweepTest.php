<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Features;

use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Registry\PayrollPermissions;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-048 step G1 - what each key opens, for every operation (AC-62 to AC-65,
| AC-70, AC-71)
|--------------------------------------------------------------------------
|
| The operations are enumerated from `packages/payroll/src/Features`, printed,
| and compared with the written-out map of AC-63: the sixteen definition
| slices and the salary ones. Each is driven with no key,
| every other payroll key alone, a key of another module, a null actor, a
| non-ULID actor and a soft-deleted holder of the needed key: each is
| `not_permitted` with no field and no context, and no payroll table is read or
| written. The holder of exactly the needed key gets past the key.
*/

uses(TestCase::class);

const POPS_VIEW = PayrollPermissions::STRUCTURES_VIEW;

const POPS_MANAGE = PayrollPermissions::STRUCTURES_MANAGE;

const POPS_SALARY_MANAGE = PayrollPermissions::SALARIES_MANAGE;

const POPS_SALARY_VIEW = PayrollPermissions::SALARIES_VIEW;

/** AC-63: the sixteen definition slices and T-050's six salary ones. */
const POPS_MAP = [
    'GetPayComponent' => POPS_VIEW, 'ListPayComponents' => POPS_VIEW, 'GetSalaryStructure' => POPS_VIEW, 'ListSalaryStructures' => POPS_VIEW,
    'CreatePayComponent' => POPS_MANAGE, 'UpdatePayComponent' => POPS_MANAGE, 'DeactivatePayComponent' => POPS_MANAGE,
    'ReactivatePayComponent' => POPS_MANAGE, 'DeletePayComponent' => POPS_MANAGE, 'CreateSalaryStructure' => POPS_MANAGE,
    'UpdateSalaryStructure' => POPS_MANAGE, 'DeactivateSalaryStructure' => POPS_MANAGE, 'ReactivateSalaryStructure' => POPS_MANAGE,
    'DeleteSalaryStructure' => POPS_MANAGE, 'ReplaceStructureLines' => POPS_MANAGE, 'CloneSalaryStructure' => POPS_MANAGE,
    'AssignSalary' => POPS_SALARY_MANAGE, 'SetSalaryOverride' => POPS_SALARY_MANAGE,
    'ListSalaryAssignments' => POPS_SALARY_VIEW, 'ListSalaryOverrides' => POPS_SALARY_VIEW, 'GetSalaryInForce' => POPS_SALARY_VIEW,
    'CalculateSalary' => POPS_SALARY_VIEW,
];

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
 * The slice directories under a Features directory.
 *
 * @return list<string>
 */
function popsSlices(string $directory): array
{
    $slices = array_map('basename', glob($directory.'/*', GLOB_ONLYDIR) ?: []);
    sort($slices);

    return $slices;
}

/**
 * One call per operation with a body that is malformed on purpose, so a caller who got past the key would be refused for the body.
 *
 * @return array<string, callable(?string): mixed>
 */
function popsCalls(): array
{
    $id = PayrollOps::ulid();
    $junk = ['nonsense' => ['x']];

    return [
        'GetPayComponent' => fn (?string $a) => PayrollOps::getComponent($id, $a),
        'ListPayComponents' => fn (?string $a) => PayrollOps::listComponents($junk, null, null, null, $a),
        'GetSalaryStructure' => fn (?string $a) => PayrollOps::getStructure($id, $a),
        'ListSalaryStructures' => fn (?string $a) => PayrollOps::listStructures($junk, null, null, null, $a),
        'CreatePayComponent' => fn (?string $a) => PayrollOps::createComponent($junk, $a),
        'UpdatePayComponent' => fn (?string $a) => PayrollOps::updateComponent($id, $junk, $a),
        'DeactivatePayComponent' => fn (?string $a) => PayrollOps::deactivateComponent($id, $a),
        'ReactivatePayComponent' => fn (?string $a) => PayrollOps::reactivateComponent($id, $a),
        'DeletePayComponent' => fn (?string $a) => PayrollOps::deleteComponent($id, $a),
        'CreateSalaryStructure' => fn (?string $a) => PayrollOps::createStructure($junk, $a),
        'UpdateSalaryStructure' => fn (?string $a) => PayrollOps::updateStructure($id, $junk, $a),
        'DeactivateSalaryStructure' => fn (?string $a) => PayrollOps::deactivateStructure($id, $a),
        'ReactivateSalaryStructure' => fn (?string $a) => PayrollOps::reactivateStructure($id, $a),
        'DeleteSalaryStructure' => fn (?string $a) => PayrollOps::deleteStructure($id, $a),
        'ReplaceStructureLines' => fn (?string $a) => PayrollOps::replaceLines($junk, $a),
        'CloneSalaryStructure' => fn (?string $a) => PayrollOps::cloneStructure($junk, $a),
        'AssignSalary' => fn (?string $a) => PayrollOps::assignSalary($junk, $a),
        'SetSalaryOverride' => fn (?string $a) => PayrollOps::setOverride($junk, $a),
        'ListSalaryAssignments' => fn (?string $a) => PayrollOps::listAssignments($junk, null, null, $a),
        'ListSalaryOverrides' => fn (?string $a) => PayrollOps::listOverrides($junk, null, null, $a),
        'GetSalaryInForce' => fn (?string $a) => PayrollOps::getInForce($junk, $a),
        'CalculateSalary' => fn (?string $a) => PayrollOps::calculate($junk, $a),
    ];
}

/**
 * The operations that did not refuse an actor `not_permitted`, with no field, no context and no payroll statement.
 *
 * @param  array<string, callable(?string): mixed>  $calls
 * @param  array<string, ?string>  $actors
 * @return list<string> `operation: actor` of each violation
 */
function popsViolations(array $calls, array $actors): array
{
    $violations = [];

    foreach ($calls as $operation => $call) {
        foreach ($actors as $label => $actor) {
            $captured = PayrollWorld::capture(fn () => PayrollOps::refusal(fn () => $call($actor)));

            $own = array_filter($captured['statements'], static fn (string $sql): bool => preg_match('/\b(pay_components|salary_structures?|salary_structure_components|employee_salary_\w+)\b/', $sql) === 1);

            if ($captured['result'] !== ['not_permitted', null, []] || $own !== [] || $captured['begins'] !== 0) {
                $violations[] = $operation.': '.$label;
            }
        }
    }

    return $violations;
}

it('enumerates the operations from the Features directory and finds exactly the twenty-two of AC-63 (AC-63)', function () {
    $found = popsSlices(dirname(__DIR__, 2).'/src/Features');

    fwrite(STDOUT, "\noperations examined: ".count($found).' ('.implode(', ', $found)."\n");

    $mapped = array_keys(POPS_MAP);
    sort($mapped);

    expect($found)->not->toBe([])
        ->and($found)->toBe($mapped)
        ->and(array_keys(popsCalls()))->toEqualCanonicalizing($mapped);

    foreach ($found as $slice) {
        expect(is_file(dirname(__DIR__, 2).'/src/Features/'.$slice.'/'.$slice.'.php'))->toBeTrue($slice)
            ->and(is_file(dirname(__DIR__, 2).'/src/Features/'.$slice.'/'.$slice.'Handler.php'))->toBeTrue($slice);
    }
});

it('refuses every caller who lacks the needed key, whatever other key they hold, with no field, no context and no payroll statement (AC-63, AC-64, AC-70)', function () {
    AccessSeed::permission('hr.employees.view');
    AccessSeed::permission('finance.reports.view');
    $examined = 0;

    foreach (popsCalls() as $operation => $call) {
        $needed = POPS_MAP[$operation];
        $actors = [
            'a null actor' => null,
            'a non-ULID actor' => 'not-a-ulid',
            'a holder of nothing' => PayrollWorld::nobody(),
            'a holder of a key of another module' => PayrollSeed::actor('other-'.$operation, ['hr.employees.view', 'finance.reports.view']),
        ];

        foreach (PayrollPermissions::KEYS as $other) {
            if ($other !== $needed) {
                $actors['a holder of '.$other.' alone'] = PayrollWorld::actor('only-'.$other, [$other]);
            }
        }

        $deleted = PayrollSeed::actor('deleted-'.$operation, [$needed]);
        PayrollSeed::connection()->table('employees')->where('id', $deleted)->update(['deleted_at' => PayrollSeed::NOW]);
        $actors['a soft-deleted holder of the needed key'] = $deleted;

        expect(popsViolations([$operation => $call], $actors))->toBe([], $operation);

        $examined += count($actors);
    }

    fwrite(STDOUT, "\nunpermitted calls examined: {$examined}\n");

    expect($examined)->toBeGreaterThan(100);
});

it('lets the holder of exactly the needed key past the key: the malformed body is then refused for the body (AC-63, AC-64)', function () {
    foreach (popsCalls() as $operation => $call) {
        $actor = PayrollWorld::actor('exact-'.POPS_MAP[$operation], [POPS_MAP[$operation]]);
        $refusal = PayrollOps::refusal(fn () => $call($actor));

        expect($refusal)->not->toBeNull($operation)
            ->and($refusal[0] ?? null)->not->toBe('not_permitted', $operation);
    }
});

it('prints the tier matrix of the four keys: one cell per combination and operation (AC-65)', function () {
    $keys = PayrollPermissions::KEYS;
    $calls = popsCalls();
    $cells = 0;
    $rows = [];

    for ($mask = 0; $mask < 16; $mask++) {
        $held = array_values(array_filter($keys, static fn (string $key, int $bit): bool => ($mask & (1 << $bit)) !== 0, ARRAY_FILTER_USE_BOTH));
        $actor = PayrollWorld::actor('tier-'.$mask, $held);
        $opened = [];

        foreach ($calls as $operation => $call) {
            $refusal = PayrollOps::refusal(fn () => $call($actor));
            $isOpen = ($refusal[0] ?? null) !== 'not_permitted';

            expect($isOpen)->toBe(in_array(POPS_MAP[$operation], $held, true), $mask.' '.$operation);

            $opened[] = $isOpen ? 1 : 0;
            $cells++;
        }

        $rows[] = sprintf('%-60s %s', $held === [] ? '(nothing)' : implode(' + ', $held), implode('', $opened));
    }

    fwrite(STDOUT, "\n".implode("\n", $rows)."\ncells: {$cells}\n");

    // Structure manage alone writes definitions and cannot read anything back; structure view alone cannot write.
    expect($cells)->toBe(16 * 22)
        ->and(PayrollOps::refusal(fn () => PayrollOps::getComponent(PayrollOps::ulid(), PayrollWorld::definer()))[0])->toBe('not_permitted')
        ->and(PayrollOps::refusal(fn () => PayrollOps::createComponent(['x' => 1], PayrollWorld::reader()))[0])->toBe('not_permitted');
});

it('reports a scratch operation with no key check and one checking the wrong key (control)', function () {
    // A scratch operation that checks no key answers anyone: it is reported.
    $none = ['ScratchNoKey' => fn (?string $actor) => 'done'];

    expect(popsViolations($none, ['a holder of nothing' => PayrollWorld::nobody(), 'a null actor' => null]))
        ->toBe(['ScratchNoKey: a holder of nothing', 'ScratchNoKey: a null actor']);

    // A scratch write that checks the structure view key instead of the manage key, driven through the sweep's own
    // violation function with the actors the sweep gives a manage operation: only the view-key holder gets through,
    // and that holder is the one offender reported.
    $wrong = ['ScratchWrongKey' => fn (?string $actor) => PayrollOps::getComponent(PayrollOps::ulid(), $actor)];

    expect(popsViolations($wrong, [
        'a null actor' => null,
        'a holder of nothing' => PayrollWorld::nobody(),
        'a holder of '.PayrollPermissions::SALARIES_MANAGE.' alone' => PayrollWorld::actor('only-sm', [PayrollPermissions::SALARIES_MANAGE]),
        'a holder of '.PayrollPermissions::STRUCTURES_VIEW.' alone' => PayrollWorld::actor('only-sv', [PayrollPermissions::STRUCTURES_VIEW]),
    ]))->toBe(['ScratchWrongKey: a holder of '.PayrollPermissions::STRUCTURES_VIEW.' alone']);

    // A scratch directory holding an unmapped slice is not equal to the map.
    $directory = sys_get_temp_dir().'/payroll-scratch-'.uniqid();
    mkdir($directory.'/ScratchNoKey', 0777, true);

    try {
        expect(popsSlices($directory))->not->toBe([])
            ->and(array_diff(popsSlices($directory), array_keys(POPS_MAP)))->toBe(['ScratchNoKey']);
    } finally {
        rmdir($directory.'/ScratchNoKey');
        rmdir($directory);
    }
});
