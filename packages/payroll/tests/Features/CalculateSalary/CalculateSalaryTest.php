<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Features\CalculateSalary;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Organization\SettingsRegistrySync;
use Flexipos\Organization\Features\SetSetting\SetSetting;
use Flexipos\Organization\Features\SetSetting\SetSettingHandler;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use Flexipos\Payroll\Tests\Support\SalaryStatementLog;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-050 step L3 - CalculateSalary through rows the real operations create
| (T-048 AC-45, AC-48 to AC-51, AC-53, AC-55, AC-58, AC-78 operation half,
| AC-82, AC-16 and AC-20 stored sentences)
|--------------------------------------------------------------------------
|
| The statement counts are in CalculateSalaryStatementCountTest.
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
 * One component through the real operation; the code is the name too.
 */
function csComponent(string $code, string $kind, string $calculation, bool $taxable): string
{
    return PayrollOps::createComponent(PayrollOps::componentBody([
        'code' => $code, 'name' => $code, 'kind' => $kind, 'calculation' => $calculation, 'is_taxable' => $taxable,
    ]), PayrollWorld::everything())->view->componentId;
}

/**
 * A structure of these lines (component id => value key and value) through the real operations.
 *
 * @param  array<string, array<string, string>>  $lines
 */
function csStructure(string $code, array $lines): string
{
    $actor = PayrollWorld::everything();
    $structure = PayrollOps::createStructure(PayrollOps::structureBody(['code' => $code]), $actor)->view->structureId;
    $body = [];

    foreach ($lines as $component => $value) {
        $body[] = ['component_id' => $component, ...$value];
    }

    PayrollOps::replaceLines(['structure_id' => $structure, 'lines' => $body], $actor);

    return $structure;
}

/**
 * An employee paid `basic` monthly from 2026-01-01 on the structure.
 */
function csEmployee(string $code, string $basic, ?string $structure): string
{
    $employee = PayrollSeed::employee($code);

    PayrollOps::assignSalary(
        PayrollOps::assignmentBody($employee, ['effective_from' => '2026-01-01', 'basic_salary' => $basic, 'salary_structure_id' => $structure]),
        PayrollWorld::everything(),
    );

    return $employee;
}

/**
 * @param  array<string, mixed>  $value
 */
function csOverride(string $employee, string $component, string $from, array $value): void
{
    PayrollOps::setOverride(PayrollOps::overrideBody($employee, $component, ['effective_from' => $from, ...$value]), PayrollWorld::everything());
}

/**
 * @return array<string, mixed>
 */
function csCalculate(string $employee, string $date = '2026-06-30'): array
{
    return PayrollOps::calculate(['employee_id' => $employee, 'date' => $date], PayrollWorld::salaryReader())->toArray();
}

/**
 * One result line as the calculation returns it.
 *
 * @return array<string, mixed>
 */
function csLine(string $component, string $code, string $kind, string $calculation, bool $taxable, string $amount, ?string $percent = null, ?string $base = null, string $source = 'structure'): array
{
    return [
        'component_id' => $component, 'code' => $code, 'name' => $code, 'kind' => $kind, 'calculation' => $calculation,
        'is_taxable' => $taxable, 'source' => $source, 'percent' => $percent, 'base_amount' => $base, 'amount' => $amount,
    ];
}

/**
 * The reference example (AC-49): transport and attendance fixed, EPF 8% of basic.
 *
 * @return array{employee: string, structure: string, transport: string, attendance: string, epf: string}
 */
function csFirstExample(): array
{
    $transport = csComponent('TRANSPORT', 'earning', 'fixed', true);
    $attendance = csComponent('ATTEND', 'earning', 'fixed', true);
    $epf = csComponent('EPF', 'deduction', 'percent_of_basic', false);
    $structure = csStructure('OFFICE', [$transport => ['amount' => '10000'], $attendance => ['amount' => '5000'], $epf => ['percent' => '8']]);

    return ['employee' => csEmployee('cs-one', '100000', $structure), 'structure' => $structure, 'transport' => $transport, 'attendance' => $attendance, 'epf' => $epf];
}

/**
 * The five figures of a result.
 *
 * @param  array<string, mixed>  $result
 * @return list<mixed>
 */
function csTotals(array $result): array
{
    return [$result['gross'], $result['taxable_gross'], $result['deductions_total'], $result['net'], $result['net_negative']];
}

it('calculates worked example 1 whole, and leaves it unchanged by deactivating a component and the structure (AC-49, AC-16, AC-20)', function () {
    ['employee' => $employee, 'structure' => $structure, 'transport' => $transport, 'attendance' => $attendance, 'epf' => $epf] = csFirstExample();

    $result = csCalculate($employee);

    expect($result)->toBe([
        'employee_id' => $employee, 'date' => '2026-06-30',
        'assignment_id' => PayrollSeed::connection()->table('employee_salary_assignments')->value('id'),
        'structure_id' => $structure, 'pay_frequency' => 'monthly', 'rounding_places' => 2, 'basic' => '100000.0000',
        'earnings_total' => '15000.0000', 'gross' => '115000.0000', 'taxable_gross' => '115000.0000',
        'deductions_total' => '8000.0000', 'net' => '107000.0000', 'net_negative' => false,
        'lines' => [
            csLine($attendance, 'ATTEND', 'earning', 'fixed', true, '5000.0000'),
            csLine($transport, 'TRANSPORT', 'earning', 'fixed', true, '10000.0000'),
            csLine($epf, 'EPF', 'deduction', 'percent_of_basic', false, '8000.0000', '8.0000', '100000.0000'),
        ],
    ]);

    PayrollOps::deactivateComponent($transport, PayrollWorld::everything());
    PayrollOps::deactivateStructure($structure, PayrollWorld::everything());

    expect(csCalculate($employee))->toBe($result);
});

it('keeps untaxed pay out of taxable gross, and takes it in when the meal allowance is taxable (AC-51)', function (bool $taxable, string $taxableGross, string $deductions, string $net) {
    $transport = csComponent('TRANSPORT', 'earning', 'fixed', true);
    $meal = csComponent('MEAL', 'earning', 'fixed', $taxable);
    $epf = csComponent('EPF', 'deduction', 'percent_of_basic', false);
    $tax = csComponent('TAX', 'deduction', 'percent_of_taxable_gross', false);
    $structure = csStructure('OFFICE', [$transport => ['amount' => '10000'], $meal => ['amount' => '3000'], $epf => ['percent' => '8'], $tax => ['percent' => '6']]);

    expect(csTotals(csCalculate(csEmployee('cs-three', '100000', $structure))))->toBe(['113000.0000', $taxableGross, $deductions, $net, false]);
})->with([
    'meal not taxable' => [false, '110000.0000', '14600.0000', '98400.0000'],
    'control: meal taxable' => [true, '113000.0000', '14780.0000', '98220.0000'],
]);

it('returns a negative net as a result and never a refusal (AC-55)', function (string $deduction, string $net, bool $negative) {
    $loan = csComponent('LOAN', 'deduction', 'fixed', false);
    $result = csCalculate(csEmployee('cs-five', '1000', csStructure('OFFICE', [$loan => ['amount' => $deduction]])));

    expect([$result['gross'], $result['net'], $result['net_negative']])->toBe(['1000.0000', $net, $negative]);
})->with([
    'a deduction larger than pay' => ['1500', '-500.0000', true],
    'control: equal to pay' => ['1000', '0.0000', false],
]);

it('applies overrides by date: a zero is a line, a clear restores the structure value or removes the line (AC-45, AC-48)', function () {
    ['employee' => $employee, 'transport' => $transport] = csFirstExample();
    $personal = csComponent('PERSONAL', 'earning', 'fixed', true);
    csOverride($employee, $transport, '2027-01-01', ['amount' => '0']);
    csOverride($employee, $transport, '2027-07-01', ['clear' => true]);
    csOverride($employee, $personal, '2027-01-01', ['amount' => '2500']);
    csOverride($employee, $personal, '2027-07-01', ['clear' => true]);

    $line = static function (string $date, string $code) use ($employee): ?array {
        $found = array_values(array_filter(csCalculate($employee, $date)['lines'], static fn (array $line): bool => $line['code'] === $code));

        return $found === [] ? null : [$found[0]['amount'], $found[0]['source']];
    };

    expect($line('2026-12-31', 'TRANSPORT'))->toBe(['10000.0000', 'structure'])
        ->and($line('2026-12-31', 'PERSONAL'))->toBeNull()
        ->and($line('2027-01-01', 'TRANSPORT'))->toBe(['0.0000', 'override'])
        ->and($line('2027-01-01', 'PERSONAL'))->toBe(['2500.0000', 'employee'])
        ->and($line('2027-07-01', 'TRANSPORT'))->toBe(['10000.0000', 'structure'])
        ->and($line('2027-07-01', 'PERSONAL'))->toBeNull();
});

it('gives three results from the same stored rows as the rounding setting changes, writing no payroll row (AC-50, AC-58)', function () {
    app(SettingsRegistrySync::class)->sync();
    $earning = csComponent('EARN', 'earning', 'percent_of_basic', false);
    $first = csComponent('DEDA', 'deduction', 'percent_of_basic', false);
    $second = csComponent('DEDB', 'deduction', 'percent_of_gross', false);
    $employee = csEmployee('cs-two', '1000.05', csStructure('OFFICE', [$earning => ['percent' => '10'], $first => ['percent' => '8'], $second => ['percent' => '5']]));
    $rows = static fn (): string => hash('sha256', (string) json_encode(array_map(PayrollSeed::rows(...), PayrollSeed::tables())));
    $hash = $rows();
    $examined = 0;

    foreach ([
        2 => ['1000.0500', ['100.0100', '80.0000', '55.0000'], '1100.0600', '135.0000', '965.0600'],
        0 => ['1000.0000', ['100.0000', '80.0000', '55.0000'], '1100.0000', '135.0000', '965.0000'],
        4 => ['1000.0500', ['100.0050', '80.0040', '55.0028'], '1100.0550', '135.0068', '965.0482'],
    ] as $places => [$basic, $amounts, $gross, $deductions, $net]) {
        app(SetSettingHandler::class)->handle(new SetSetting(
            ['key' => 'payroll.rounding_places', 'scope_type' => 'company', 'scope_id' => null, 'value' => $places],
            PayrollWorld::everything(),
        ));

        $result = csCalculate($employee);
        // Lines: the earning, then the deductions by code.
        $got = [$result['basic'], array_column($result['lines'], 'amount'), $result['gross'], $result['deductions_total'], $result['net']];

        expect($result['rounding_places'])->toBe($places)
            ->and($got)->toBe([$basic, $amounts, $gross, $deductions, $net], (string) $places);
        $examined++;
    }

    expect($examined)->toBe(3)
        ->and($rows())->toBe($hash);
});

it('checks the key, unknown keys, employee_id, date, the employee and the assignment in that order (AC-53)', function () {
    ['employee' => $employee] = csFirstExample();
    $reader = PayrollWorld::salaryReader();
    $refused = static function (array $fields, ?string $actor) use ($reader): ?array {
        return PayrollOps::refusal(fn () => PayrollOps::calculate($fields, $actor === null ? $reader : $actor));
    };

    expect($refused(['nonsense' => 1], PayrollWorld::nobody()))->toBe(['not_permitted', null, []])
        ->and($refused(['nonsense' => 1], null))->toBe(['unknown_field', 'nonsense', []])
        ->and($refused(['date' => 'x'], null))->toBe(['validation', 'employee_id', []])
        ->and($refused(['employee_id' => PayrollOps::ulid(), 'date' => 'x'], null))->toBe(['invalid_date', 'date', []])
        ->and($refused(['employee_id' => PayrollOps::ulid(), 'date' => '2025-12-31'], null))->toBe(['employee_not_found', 'employee_id', []])
        ->and($refused(['employee_id' => $employee, 'date' => '2025-12-31'], null))->toBe(['no_salary_in_force', 'date', []])
        ->and($refused(['employee_id' => $employee, 'date' => '2026-01-01'], null))->toBeNull()
        ->and(PayrollWorld::capture(fn () => PayrollOps::refusal(fn () => PayrollOps::calculate([], null)))['statements'])->toBe([]);
});

it('calculates a soft-deleted employee identically, writing, locking and beginning nothing (AC-82)', function () {
    ['employee' => $employee] = csFirstExample();
    $before = csCalculate($employee);
    PayrollSeed::connection()->table('employees')->where('id', $employee)->update(['deleted_at' => PayrollSeed::NOW]);
    $state = PayrollWorld::snapshot();
    $reader = PayrollWorld::salaryReader();

    $log = SalaryStatementLog::of(fn () => PayrollOps::calculate(['employee_id' => $employee, 'date' => '2026-06-30'], $reader));

    expect(csCalculate($employee))->toBe($before)
        ->and(preg_grep('/:(update|shared)$|^(insert|update|delete) |^BEGIN$/', array_column($log, 'tag')))->toBe([])
        ->and(PayrollWorld::snapshot())->toBe($state);
});

it('refuses a total past the largest amount through stored rows and returns nothing (AC-56)', function () {
    $employee = PayrollSeed::employee('cs-overflow');
    $structure = PayrollSeed::structure('BIG');
    PayrollSeed::line($structure, PayrollSeed::component('ONE'), ['amount' => '1.0000']);
    PayrollSeed::assignment($employee, ['salary_structure_id' => $structure, 'basic_salary' => '99999999999999']);

    expect(PayrollOps::refusal(fn () => csCalculate($employee)))->toBe(['amount_too_large', 'gross', []]);
});

it('gives the same result under two timezones and a comma-decimal locale (AC-78)', function () {
    ['employee' => $employee] = csFirstExample();
    $zone = date_default_timezone_get();
    $numeric = (string) setlocale(LC_NUMERIC, '0');
    $expected = csCalculate($employee);
    $results = [];

    try {
        foreach (['Pacific/Kiritimati', 'Pacific/Pago_Pago'] as $other) {
            date_default_timezone_set($other);
            $results[] = csCalculate($employee);
        }

        $comma = setlocale(LC_NUMERIC, 'de_DE.UTF-8', 'de-DE', 'German_Germany.1252') !== false && localeconv()['decimal_point'] === ',';
        $results[] = csCalculate($employee);
    } finally {
        date_default_timezone_set($zone);
        setlocale(LC_NUMERIC, $numeric);
    }

    fwrite(STDOUT, "\ncomma-decimal locale took effect: ".($comma ? 'yes' : 'NO, that half is not verified here')."\n");

    expect($results)->toBe([$expected, $expected, $expected]);
});
