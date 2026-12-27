<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Features;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Exceptions\PayrollRefusal;
use Flexipos\Payroll\Registry\PayrollPermissions;
use Flexipos\Payroll\Salaries\PayLock;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-050 step M3 - every refusal a salary operation can raise (T-048 AC-9,
| AC-63 to AC-65, AC-70, AC-71)
|--------------------------------------------------------------------------
|
| `PayrollRefusalSweepTest` raises the codes of the definition operations and of
| the core. The codes it cannot reach are raised here, and the two lists together
| are the whole enum.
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

/** The codes `PayrollRefusalSweepTest` raises, written out. */
const SRS_DEFINITION_CODES = [
    'validation', 'unknown_field', 'not_permitted', 'invalid_code', 'code_in_use', 'invalid_amount', 'amount_not_positive', 'invalid_percent',
    'percent_out_of_range', 'component_not_found', 'structure_not_found', 'component_inactive', 'already_active', 'already_inactive', 'in_use',
    'field_immutable', 'not_updatable_here', 'base_not_allowed', 'value_mismatch', 'duplicate_component', 'too_many_lines',
    'idempotency_conflict', 'page_size_invalid', 'cursor_invalid', 'invalid_date', 'amount_too_large',
];

it('raises each salary code, and the codes a salary operation shares, with its cause and nothing written (AC-9, AC-70, AC-71)', function () {
    $manager = PayrollWorld::salaryManager();
    $all = PayrollWorld::everything();
    $employee = PayrollSeed::employee('srs-main');
    $none = PayrollSeed::employee('srs-none');
    $inactive = PayrollSeed::structure('OFFSTRUCT', ['is_active' => false]);
    $stored = PayrollOps::assignmentBody($employee, ['effective_from' => '2026-07-01']);
    PayrollOps::assignSalary($stored, $manager);
    $huge = PayrollSeed::employee('srs-huge');
    $big = PayrollSeed::structure('BIG');
    PayrollSeed::line($big, PayrollSeed::component('BIGLINE'), ['amount' => '1']);
    PayrollOps::assignSalary(PayrollOps::assignmentBody($huge, ['basic_salary' => '99999999999999', 'salary_structure_id' => $big]), $manager);
    $body = static fn (array $overrides = []): array => PayrollOps::assignmentBody($employee, ['basic_salary' => '9000', ...$overrides]);
    $unbound = app(PayLock::class);
    $locked = new class implements PayLock
    {
        public function isLocked(string $employeeId, string $date): bool
        {
            return true;
        }
    };

    $salary = [
        'employee_not_found' => fn () => PayrollOps::assignSalary(PayrollOps::assignmentBody(PayrollOps::ulid()), $manager),
        'structure_inactive' => fn () => PayrollOps::assignSalary($body(['salary_structure_id' => $inactive]), $manager),
        'self_change_not_allowed' => fn () => PayrollOps::assignSalary(PayrollOps::assignmentBody($manager), $manager),
        'backdated_before_latest' => fn () => PayrollOps::assignSalary($body(['effective_from' => '2026-01-01']), $manager),
        'no_change' => fn () => PayrollOps::assignSalary($body(['basic_salary' => '5000']), $manager),
        'day_locked' => function () use ($body, $manager, $locked, $unbound): void {
            app()->instance(PayLock::class, $locked);

            try {
                PayrollOps::assignSalary($body(), $manager);
            } finally {
                app()->instance(PayLock::class, $unbound);
            }
        },
        'no_salary_in_force' => fn () => PayrollOps::calculate(['employee_id' => $none, 'date' => '2026-10-15'], $all),
    ];
    $shared = [
        'invalid_date' => fn () => PayrollOps::getInForce(['employee_id' => $employee, 'date' => '2026-02-30'], $all),
        'amount_too_large' => fn () => PayrollOps::calculate(['employee_id' => $huge, 'date' => '2026-10-15'], $all),
        'unknown_field' => fn () => PayrollOps::assignSalary([...$body(), 'extra' => 1], $manager),
        'validation' => fn () => PayrollOps::assignSalary($body(['pay_frequency' => 'yearly']), $manager),
        'idempotency_conflict' => fn () => PayrollOps::assignSalary([...$stored, 'basic_salary' => '6000'], $manager),
        'page_size_invalid' => fn () => PayrollOps::listAssignments(['employee_id' => $employee], 0, null, $all),
        'cursor_invalid' => fn () => PayrollOps::listOverrides(['employee_id' => $employee], null, 'nonsense', $all),
    ];
    $raised = [];

    foreach (['salary' => $salary, 'shared' => $shared] as $group => $requests) {
        foreach ($requests as $code => $request) {
            $before = PayrollWorld::snapshot();

            expect(PayrollOps::refusal($request)[0] ?? null)->toBe($code)
                ->and(PayrollWorld::snapshot())->toBe($before, $code.' wrote something');

            $raised[$group][] = $code;
        }
    }

    $union = array_values(array_unique([...SRS_DEFINITION_CODES, ...$raised['salary']]));
    $cases = array_map(static fn (PayrollRefusal $case): string => $case->value, PayrollRefusal::cases());

    fwrite(STDOUT, "\nsalary refusal codes raised: ".count($raised['salary']).' own, '.count($raised['shared']).' shared; union with the definition codes: '.count($union)."\n");

    expect(count(SRS_DEFINITION_CODES))->toBe(26)
        ->and($union)->toEqualCanonicalizing($cases)
        ->and(count($cases))->toBe(33);
});

it('gives a holder of payroll.salaries.manage alone its own write and no read (AC-65)', function () {
    $manager = PayrollSeed::actor('manage-only', [PayrollPermissions::SALARIES_MANAGE]);
    $employee = PayrollSeed::employee('srs-manage');

    $written = PayrollOps::assignSalary(PayrollOps::assignmentBody($employee), $manager);

    expect($written->view->employeeId)->toBe($employee)
        ->and($written->view->basicSalary)->toBe('5000.0000');

    foreach ([
        fn () => PayrollOps::listAssignments(['employee_id' => $employee], null, null, $manager),
        fn () => PayrollOps::getInForce(['employee_id' => $employee, 'date' => '2026-10-15'], $manager),
        fn () => PayrollOps::calculate(['employee_id' => $employee, 'date' => '2026-10-15'], $manager),
    ] as $read) {
        expect(PayrollOps::refusal($read)[0] ?? null)->toBe('not_permitted');
    }
});
