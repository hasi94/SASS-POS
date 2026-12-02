<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Schema;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Support\Money;
use Flexipos\Payroll\Support\Percent;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| What the SQLite stand-in does to a money value (T-048 plan Ruling 4, step A3)
|--------------------------------------------------------------------------
|
| The stand-in keeps DECIMAL as a binary number, so a value round-trips exactly
| only up to about fifteen significant digits. Every stored-path test value in
| this task is chosen within that, and this file proves the round trip of each
| test magnitude on every money and percentage column **and reports the loss of a
| seventeen-digit value**: a positive control that the limit is real. A test that
| "passed" a seventeen-digit stored value on the stand-in would be a false proof;
| the wide values are proved on the pure core, and the stored edge is an
| `[ENGINE]` clause of `PayrollEngineTest` (NOT VERIFIED).
*/

uses(TestCase::class);

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');
    PayrollSeed::fixClock();
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * Write one value to every money column and read it back through `Money::stored`.
 *
 * @return array<string, string> column => the four-decimal text read back
 */
function proundTrip(string $money, string $percent): array
{
    $employee = PayrollSeed::employee('rt-'.uniqid());
    $component = PayrollSeed::component('RT'.random_int(1000, 9999).random_int(1000, 9999));
    $structure = PayrollSeed::structure('RT'.random_int(1000, 9999).random_int(1000, 9999));
    $line = PayrollSeed::line($structure, $component, ['amount' => $money, 'percent' => $percent]);
    $assignment = PayrollSeed::assignment($employee, ['basic_salary' => $money]);
    $override = PayrollSeed::override($employee, $component, ['amount' => $money, 'percent' => $percent]);

    $back = [];

    foreach ([['salary_structure_components', $line, 'amount'], ['employee_salary_assignments', $assignment, 'basic_salary'], ['employee_salary_components', $override, 'amount']] as [$table, $id, $column]) {
        $back[$table.'.'.$column] = Money::format(Money::stored(PayrollSeed::row($table, $id)[$column]));
    }

    $back['salary_structure_components.percent'] = Percent::format(Money::stored(PayrollSeed::row('salary_structure_components', $line)['percent']));
    $back['employee_salary_components.percent'] = Percent::format(Money::stored(PayrollSeed::row('employee_salary_components', $override)['percent']));

    return $back;
}

it('round-trips every test magnitude exactly through every money and percentage column (Ruling 4)', function (string $money, string $percent) {
    $back = proundTrip($money, $percent);

    expect($back['salary_structure_components.amount'])->toBe($money)
        ->and($back['employee_salary_assignments.basic_salary'])->toBe($money)
        ->and($back['employee_salary_components.amount'])->toBe($money)
        ->and($back['salary_structure_components.percent'])->toBe($percent)
        ->and($back['employee_salary_components.percent'])->toBe($percent);
})->with([
    'the basic salary sentinel' => ['987654.3210', '77.7777'],
    'the amount sentinel' => ['55555.5555', '77.7777'],
    'a value with a four-place tie' => ['1000.0500', '0.0001'],
    'a whole number' => ['100000.0000', '100.0000'],
    'twelve significant digits' => ['12345678.9012', '12.3456'],
    'fifteen significant digits' => ['12345678901.1234', '99.9999'],
]);

it('reports the loss of a seventeen-digit value on the stand-in, which is why the wide values are proved on the core (Ruling 4)', function () {
    $wide = '99999999999999.9999';
    $back = proundTrip($wide, '55.5555');

    // The stand-in held the value as a binary number: it differs from what was written. On a real engine
    // (`[ENGINE]`) it does not. Printed so the limit is on the record, never read as a pass of the wide value.
    fwrite(STDOUT, "\nstand-in read back ".$wide.' as '.$back['salary_structure_components.amount']."\n");

    expect($back['salary_structure_components.amount'])->not->toBe($wide)
        ->and($back['employee_salary_assignments.basic_salary'])->not->toBe($wide);
});
