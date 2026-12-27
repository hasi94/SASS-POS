<?php

declare(strict_types=1);

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Salaries\PayLock;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| QA: T-050 hostile cases through the real salary operations
|--------------------------------------------------------------------------
|
| Cases the slice tests do not drive: folded ids, a replay with each field of
| an override altered, a replay without the key, date and revision boundaries,
| clear against zero, employee-only percentage components with rounding, keyset
| walks at every page size, and isolation of one employee's rows from another's.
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
 * @param  array<string, mixed>  $value
 */
function qsalSet(string $employee, string $component, string $from, array $value): int
{
    return PayrollOps::setOverride(PayrollOps::overrideBody($employee, $component, ['effective_from' => $from, ...$value]), PayrollWorld::everything())->view->revision;
}

/**
 * @param  array<string, mixed>  $more
 */
function qsalAssign(string $employee, string $from, array $more = []): int
{
    return PayrollOps::assignSalary(PayrollOps::assignmentBody($employee, ['effective_from' => $from, ...$more]), PayrollWorld::everything())->view->revision;
}

/**
 * @return array<string, mixed>
 */
function qsalCalc(string $employee, string $date): array
{
    return PayrollOps::calculate(['employee_id' => $employee, 'date' => $date], PayrollWorld::everything())->toArray();
}

/**
 * Code => [amount, source] of every line.
 *
 * @return array<string, array{string, string}>
 */
function qsalLines(string $employee, string $date): array
{
    $lines = [];

    foreach (qsalCalc($employee, $date)['lines'] as $line) {
        $lines[$line['code']] = [$line['amount'], $line['source']];
    }

    return $lines;
}

/**
 * The reason and field of a call that must refuse, or `accepted`.
 */
function qsalRefused(callable $call): string
{
    $refusal = PayrollOps::refusal($call);

    return $refusal === null ? 'accepted' : $refusal[0].' '.(string) $refusal[1];
}

it('QA folds every id of every salary operation: lower case is the same employee, structure, component and row (AC-71, AC-28)', function () {
    $actor = PayrollWorld::everything();
    $employee = PayrollSeed::employee('qsal-fold');
    $component = PayrollSeed::component('MEAL');
    $structure = PayrollSeed::structure('OFFICE');
    $assignment = PayrollOps::assignmentBody($employee, ['salary_structure_id' => $structure]);
    $override = PayrollOps::overrideBody($employee, $component, ['amount' => '10']);
    $lower = static fn (array $body, array $keys): array => [...$body, ...array_map('strtolower', array_intersect_key($body, array_flip($keys)))];

    $made = PayrollOps::assignSalary($lower($assignment, ['assignment_id', 'employee_id', 'salary_structure_id']), strtolower($actor));
    $set = PayrollOps::setOverride($lower($override, ['override_id', 'employee_id', 'component_id']), strtolower($actor));

    expect([$made->view->assignmentId, $made->view->employeeId, $made->view->structureId, $made->view->createdBy])
        ->toBe([$assignment['assignment_id'], $employee, $structure, $actor])
        ->and([$set->view->overrideId, $set->view->employeeId, $set->view->componentId])->toBe([$override['override_id'], $employee, $component])
        ->and(PayrollSeed::row('employee_salary_assignments', $assignment['assignment_id'])['employee_id'])->toBe($employee)
        // The upper-case spelling of the same request is a replay, not a second row or a conflict.
        ->and(PayrollOps::assignSalary($assignment, $actor)->replayed)->toBeTrue()
        ->and(PayrollOps::setOverride($override, $actor)->replayed)->toBeTrue()
        ->and(PayrollOps::listAssignments(['employee_id' => strtolower($employee)], null, null, $actor)->items)->toHaveCount(1)
        ->and(PayrollOps::listOverrides(['employee_id' => strtolower($employee), 'component_id' => strtolower($component)], null, null, $actor)->items)->toHaveCount(1)
        ->and(PayrollOps::getInForce(['employee_id' => strtolower($employee), 'date' => '2026-10-01'], $actor)->employeeId)->toBe($employee)
        ->and(qsalCalc(strtolower($employee), '2026-10-01')['employee_id'])->toBe($employee)
        // A self change hidden by the case of the actor or of the body.
        ->and(qsalRefused(fn () => PayrollOps::assignSalary(PayrollOps::assignmentBody(strtolower($actor)), $actor)))->toBe('self_change_not_allowed employee_id')
        ->and(qsalRefused(fn () => PayrollOps::setOverride(PayrollOps::overrideBody($actor, $component, ['amount' => '1']), strtolower($actor))))->toBe('self_change_not_allowed employee_id');
});

it('QA refuses an override id reused with any one field altered, the mode and the reason included, and leaves the row alone (AC-72, AC-73)', function () {
    $actor = PayrollWorld::everything();
    $employee = PayrollSeed::employee('qsal-alter');
    $other = PayrollSeed::employee('qsal-alter-other');
    $percent = PayrollSeed::component('EPF', ['kind' => 'deduction', 'calculation' => 'percent_of_basic', 'is_taxable' => false]);
    $second = PayrollSeed::component('TAX', ['kind' => 'deduction', 'calculation' => 'percent_of_basic', 'is_taxable' => false]);
    $body = PayrollOps::overrideBody($employee, $percent, ['percent' => '8', 'reason' => 'why']);
    PayrollOps::setOverride($body, $actor);
    $before = PayrollWorld::snapshot();
    $base = $body;
    unset($base['percent']);
    $examined = 0;

    foreach ([
        'employee' => [...$body, 'employee_id' => $other],
        'component' => [...$body, 'component_id' => $second],
        'date' => [...$body, 'effective_from' => '2026-10-02'],
        'value' => [...$body, 'percent' => '8.0001'],
        'zero' => [...$body, 'percent' => '0'],
        'mode: the same number as an amount' => [...$base, 'amount' => '8'],
        'mode: clear' => [...$base, 'clear' => true],
        'reason' => [...$body, 'reason' => 'why not'],
        'reason dropped' => [...$body, 'reason' => null],
    ] as $label => $altered) {
        expect(PayrollOps::refusal(fn () => PayrollOps::setOverride($altered, $actor)))->toBe(['idempotency_conflict', 'override_id', []], $label);
        $examined++;
    }

    expect($examined)->toBe(9)
        // The same figure spelled with more places and the reason padded is the same payload.
        ->and(PayrollOps::setOverride([...$body, 'percent' => '8.0000', 'reason' => '  why '], $actor)->replayed)->toBeTrue()
        ->and(PayrollWorld::snapshot())->toBe($before);
});

it('QA answers a replay after every later state change, superseded and locked included, and refuses it without the key (AC-64, AC-72)', function () {
    $actor = PayrollWorld::everything();
    $employee = PayrollSeed::employee('qsal-late');
    $component = PayrollSeed::component('MEAL');
    $assignment = PayrollOps::assignmentBody($employee);
    $amount = PayrollOps::overrideBody($employee, $component, ['amount' => '10']);
    $clear = PayrollOps::overrideBody($employee, $component, ['clear' => true, 'effective_from' => '2026-11-01']);
    PayrollOps::assignSalary($assignment, $actor);
    PayrollOps::setOverride($amount, $actor);
    PayrollOps::setOverride($clear, $actor);
    qsalAssign($employee, '2026-10-01', ['basic_salary' => '6000']);
    qsalAssign($employee, '2027-01-01', ['basic_salary' => '7000']);
    qsalSet($employee, $component, '2026-12-01', ['amount' => '3']);
    PayrollSeed::connection()->table('pay_components')->where('id', $component)->update(['is_active' => false]);
    app()->instance(PayLock::class, new class implements PayLock
    {
        public function isLocked(string $employeeId, string $date): bool
        {
            return true;
        }
    });
    $before = PayrollWorld::snapshot();

    $again = PayrollOps::assignSalary($assignment, $actor);

    expect([$again->replayed, $again->view->superseded, $again->view->basicSalary])->toBe([true, true, '5000.0000'])
        ->and(PayrollOps::setOverride($amount, $actor)->replayed)->toBeTrue()
        ->and(PayrollOps::setOverride($clear, $actor)->view->mode)->toBe('clear')
        ->and(PayrollWorld::snapshot())->toBe($before);

    foreach ([PayrollWorld::salaryReader(), PayrollWorld::definer(), PayrollWorld::nobody()] as $without) {
        expect(PayrollOps::refusal(fn () => PayrollOps::assignSalary($assignment, $without)))->toBe(['not_permitted', null, []])
            ->and(PayrollOps::refusal(fn () => PayrollOps::setOverride($amount, $without)))->toBe(['not_permitted', null, []]);
    }
});

it('QA holds both ends of the date range, a leap day, and the day either side of a change (AC-26, AC-29, AC-57)', function () {
    $employee = PayrollSeed::employee('qsal-dates');
    qsalAssign($employee, '2000-01-01', ['basic_salary' => '1']);
    qsalAssign($employee, '2028-02-29', ['basic_salary' => '2']);
    qsalAssign($employee, '2099-12-31', ['basic_salary' => '3']);
    $basic = static fn (string $date): string => qsalCalc($employee, $date)['basic'];

    expect([$basic('2000-01-01'), $basic('2028-02-28'), $basic('2028-02-29'), $basic('2028-03-01'), $basic('2099-12-30'), $basic('2099-12-31')])
        ->toBe(['1.0000', '1.0000', '2.0000', '2.0000', '2.0000', '3.0000']);

    foreach (['1999-12-31', '2100-01-01', '2027-02-29', '2026-10-01T00:00:00', "2026-10-01\n", ' 2026-10-01'] as $bad) {
        expect(qsalRefused(fn () => qsalAssign($employee, $bad)))->toBe('invalid_date effective_from', json_encode($bad))
            ->and(qsalRefused(fn () => qsalCalc($employee, $bad)))->toBe('invalid_date date', json_encode($bad));
    }

    expect(qsalRefused(fn () => qsalAssign($employee, '2099-12-30')))->toBe('backdated_before_latest effective_from');
});

it('QA numbers eleven corrections of one date in integer order and reads the last one (AC-29, AC-36)', function () {
    $employee = PayrollSeed::employee('qsal-rev');
    $component = PayrollSeed::component('MEAL');

    foreach (range(1, 11) as $n) {
        expect(qsalAssign($employee, '2026-10-01', ['basic_salary' => (string) (100 + $n)]))->toBe($n)
            ->and(qsalSet($employee, $component, '2026-10-01', ['amount' => (string) $n]))->toBe($n);
    }

    $reader = PayrollWorld::salaryReader();
    $items = PayrollOps::listAssignments(['employee_id' => $employee], null, null, $reader)->items;

    expect(array_map(static fn ($v): int => $v->revision, $items))->toBe(range(11, 1))
        ->and(array_map(static fn ($v): bool => $v->superseded, $items))->toBe([false, ...array_fill(0, 10, true)])
        ->and(PayrollOps::getInForce(['employee_id' => $employee, 'date' => '2026-10-01'], $reader)->basicSalary)->toBe('111.0000')
        ->and(qsalCalc($employee, '2026-10-01')['basic'])->toBe('111.0000')
        ->and(qsalLines($employee, '2026-10-01'))->toBe(['MEAL' => ['11.0000', 'employee']]);
});

it('QA judges no_change against the row in force only: an earlier figure may come back as a correction or a new date (AC-34)', function () {
    $employee = PayrollSeed::employee('qsal-back');

    expect(qsalAssign($employee, '2026-01-01', ['basic_salary' => '100']))->toBe(1)
        ->and(qsalAssign($employee, '2026-07-01', ['basic_salary' => '200']))->toBe(1)
        ->and(qsalRefused(fn () => qsalAssign($employee, '2026-08-01', ['basic_salary' => '200.0000', 'reason' => 'different'])))->toBe('no_change effective_from')
        ->and(qsalAssign($employee, '2026-07-01', ['basic_salary' => '100']))->toBe(2)
        ->and(qsalRefused(fn () => qsalAssign($employee, '2026-07-01', ['basic_salary' => '100'])))->toBe('no_change effective_from')
        ->and(qsalAssign($employee, '2026-07-01', ['basic_salary' => '200']))->toBe(3)
        ->and(qsalAssign($employee, '2026-09-01', ['basic_salary' => '100']))->toBe(1);
});

it('QA keeps a clear and a zero apart through every transition, on a line and on an employee-only component (AC-42, AC-48)', function () {
    $employee = PayrollSeed::employee('qsal-zero');
    $line = PayrollSeed::component('LINE');
    $own = PayrollSeed::component('OWN');
    $structure = PayrollSeed::structure('OFFICE');
    PayrollSeed::line($structure, $line, ['amount' => '1000.0000']);
    qsalAssign($employee, '2026-01-01', ['salary_structure_id' => $structure]);

    foreach ([$line, $own] as $component) {
        expect(qsalRefused(fn () => qsalSet($employee, $component, '2026-02-01', ['clear' => true])))->toBe('no_change effective_from');
    }

    qsalSet($employee, $line, '2026-02-01', ['amount' => '0']);
    qsalSet($employee, $own, '2026-02-01', ['amount' => '0']);

    expect(qsalLines($employee, '2026-02-01'))->toBe(['LINE' => ['0.0000', 'override'], 'OWN' => ['0.0000', 'employee']])
        ->and(qsalRefused(fn () => qsalSet($employee, $line, '2026-03-01', ['amount' => '0.0000'])))->toBe('no_change effective_from');

    // A correction at the same date turns the zero into a clear.
    expect(qsalSet($employee, $line, '2026-02-01', ['clear' => true]))->toBe(2)
        ->and(qsalSet($employee, $own, '2026-03-01', ['clear' => true]))->toBe(1)
        ->and(qsalLines($employee, '2026-02-01'))->toBe(['LINE' => ['1000.0000', 'structure'], 'OWN' => ['0.0000', 'employee']])
        ->and(qsalLines($employee, '2026-03-01'))->toBe(['LINE' => ['1000.0000', 'structure']])
        ->and(qsalRefused(fn () => qsalSet($employee, $own, '2026-04-01', ['clear' => true])))->toBe('no_change effective_from');

    // And a zero after a clear is a change again, as is a value equal to the structure's.
    expect(qsalSet($employee, $own, '2026-04-01', ['amount' => '0']))->toBe(1)
        ->and(qsalSet($employee, $line, '2026-04-01', ['amount' => '1000']))->toBe(1)
        ->and(qsalLines($employee, '2026-04-01'))->toBe(['LINE' => ['1000.0000', 'override'], 'OWN' => ['0.0000', 'employee']]);
});

it('QA feeds employee-only percentage components into the bases and rounds each line half up (AC-46, AC-47, AC-54)', function () {
    $employee = PayrollSeed::employee('qsal-own');
    $earn = PayrollSeed::component('EARN', ['calculation' => 'percent_of_basic', 'is_taxable' => true]);
    $gross = PayrollSeed::component('GROSS', ['kind' => 'deduction', 'calculation' => 'percent_of_gross', 'is_taxable' => false]);
    $taxable = PayrollSeed::component('TAXED', ['kind' => 'deduction', 'calculation' => 'percent_of_taxable_gross', 'is_taxable' => false]);
    qsalAssign($employee, '2026-01-01', ['basic_salary' => '1000.05']);
    qsalSet($employee, $earn, '2026-01-01', ['percent' => '10']);
    qsalSet($employee, $gross, '2026-01-01', ['percent' => '5']);
    qsalSet($employee, $taxable, '2026-01-01', ['percent' => '6']);

    $result = qsalCalc($employee, '2026-01-01');

    expect($result['structure_id'])->toBeNull()
        ->and(array_column($result['lines'], 'source'))->toBe(['employee', 'employee', 'employee'])
        ->and(array_column($result['lines'], 'amount'))->toBe(['100.0100', '55.0000', '66.0000'])
        ->and(array_column($result['lines'], 'base_amount'))->toBe(['1000.0500', '1100.0600', '1100.0600'])
        ->and([$result['gross'], $result['taxable_gross'], $result['deductions_total'], $result['net']])->toBe(['1100.0600', '1100.0600', '121.0000', '979.0600']);
});

it('QA never lets one employee\'s history, override or correction into another\'s reads or figures (AC-36, AC-41, AC-43, AC-45)', function () {
    $mine = PayrollSeed::employee('qsal-mine');
    $theirs = PayrollSeed::employee('qsal-theirs');
    $component = PayrollSeed::component('MEAL');
    $own = PayrollSeed::component('OWN');
    qsalAssign($mine, '2026-01-01', ['basic_salary' => '100']);
    qsalSet($mine, $component, '2026-01-01', ['amount' => '1']);
    $before = qsalCalc($mine, '2026-12-31');

    // Later dates, higher revisions and a further component, all the other employee's.
    qsalAssign($theirs, '2026-06-01', ['basic_salary' => '900']);
    qsalAssign($theirs, '2026-06-01', ['basic_salary' => '901']);
    qsalSet($theirs, $component, '2026-06-01', ['amount' => '2']);
    qsalSet($theirs, $component, '2026-06-01', ['amount' => '3']);
    qsalSet($theirs, $own, '2026-01-01', ['amount' => '4']);
    $reader = PayrollWorld::salaryReader();

    expect(qsalCalc($mine, '2026-12-31'))->toBe($before)
        ->and(qsalRefused(fn () => qsalCalc($theirs, '2026-05-31')))->toBe('no_salary_in_force date')
        ->and(PayrollOps::listAssignments(['employee_id' => $mine], null, null, $reader)->items)->toHaveCount(1)
        ->and(PayrollOps::listAssignments(['employee_id' => $mine], null, null, $reader)->items[0]->superseded)->toBeFalse()
        ->and(PayrollOps::listOverrides(['employee_id' => $mine], null, null, $reader)->items)->toHaveCount(1)
        ->and(PayrollOps::listOverrides(['employee_id' => $mine], null, null, $reader)->items[0]->superseded)->toBeFalse()
        ->and(PayrollOps::getInForce(['employee_id' => $mine, 'date' => '2026-12-31'], $reader)->basicSalary)->toBe('100.0000')
        // The other employee's earlier date does not backdate mine, and theirs does not either.
        ->and(qsalAssign($mine, '2026-02-01', ['basic_salary' => '101']))->toBe(1)
        ->and(qsalSet($mine, $own, '2025-01-01', ['amount' => '5']))->toBe(1);
});

it('QA walks both histories at every page size to the unpaged list, across codes that differ by a dot or a dash (AC-36, AC-43)', function () {
    $employee = PayrollSeed::employee('qsal-walk');
    $reader = PayrollWorld::salaryReader();

    foreach (['2026-01-01', '2026-01-01', '2026-02-01', '2027-01-01', '2027-01-01'] as $n => $date) {
        qsalAssign($employee, $date, ['basic_salary' => (string) (100 + $n)]);
    }

    foreach (['A.1', 'A', 'B', 'A-1', 'A1'] as $code) {
        $component = PayrollSeed::component($code);
        qsalSet($employee, $component, '2026-01-01', ['amount' => '1']);
        qsalSet($employee, $component, '2026-01-01', ['amount' => '2']);
        qsalSet($employee, $component, '2026-05-01', ['amount' => '3']);
    }

    $walk = static function (callable $list, int $size): array {
        $seen = [];
        $cursor = null;
        $pages = 0;

        do {
            $page = $list($size, $cursor);
            array_push($seen, ...array_map(static fn ($view): array => $view->toArray(), $page->items));
            $cursor = $page->nextCursor;
        } while ($cursor !== null && ++$pages < 40);

        return $seen;
    };
    $assignments = static fn (int $size, ?array $cursor) => PayrollOps::listAssignments(['employee_id' => $employee], $size, $cursor, $reader);
    $overrides = static fn (int $size, ?array $cursor) => PayrollOps::listOverrides(['employee_id' => $employee], $size, $cursor, $reader);
    $all = $walk($assignments, 200);
    $allOverrides = $walk($overrides, 200);

    expect($all)->toHaveCount(5)
        ->and($allOverrides)->toHaveCount(15)
        ->and(array_values(array_unique(array_column($allOverrides, 'component_code'))))->toBe(['A', 'A-1', 'A.1', 'A1', 'B']);

    foreach (range(1, 6) as $size) {
        expect($walk($assignments, $size))->toBe($all, "assignments at {$size}");
    }

    foreach (range(1, 16) as $size) {
        expect($walk($overrides, $size))->toBe($allOverrides, "overrides at {$size}");
    }

    // A page that ends exactly on the last row has no next cursor.
    expect($assignments(5, null)->nextCursor)->toBeNull()
        ->and($overrides(15, null)->nextCursor)->toBeNull()
        ->and(qsalRefused(fn () => $assignments(201, null)))->toBe('page_size_invalid page_size')
        ->and(qsalRefused(fn () => PayrollOps::listOverrides(['employee_id' => $employee], '10', null, $reader)))->toBe('page_size_invalid page_size');
});

it('QA holds the definitions in use once the real salary operations have written rows (AC-15, AC-17, AC-20, AC-22)', function () {
    $actor = PayrollWorld::everything();
    $employee = PayrollSeed::employee('qsal-inuse');
    $own = PayrollSeed::component('OWN');
    $structure = PayrollSeed::structure('OFFICE');
    qsalAssign($employee, '2026-01-01', ['salary_structure_id' => $structure]);
    qsalSet($employee, $own, '2026-01-01', ['amount' => '1']);
    qsalSet($employee, $own, '2026-02-01', ['clear' => true]);

    expect(qsalRefused(fn () => PayrollOps::deleteComponent($own, $actor)))->toBe('in_use component_id')
        ->and(qsalRefused(fn () => PayrollOps::updateComponent($own, ['calculation' => 'percent_of_basic'], $actor)))->toBe('field_immutable calculation')
        ->and(qsalRefused(fn () => PayrollOps::deleteStructure($structure, $actor)))->toBe('in_use structure_id')
        ->and(qsalRefused(fn () => PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => []], $actor)))->toBe('in_use structure_id');
});
