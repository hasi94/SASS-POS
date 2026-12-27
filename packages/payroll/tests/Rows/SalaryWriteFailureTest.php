<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Rows;

use Brick\Math\BigDecimal;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Salaries\SalaryAssignmentWriter;
use Flexipos\Payroll\Salaries\SalaryOverrideWriter;
use Flexipos\Payroll\Support\PayrollWriteFailed;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use Illuminate\Database\ConcurrencyErrorDetector;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use PDOException;
use Tests\TestCase;
use Throwable;

/*
|--------------------------------------------------------------------------
| T-050 step J1 - sanitized write failures of the two salary writers (T-048
| AC-69, AC-68; the PayrollWriteFailureTest shape, own trigger prefix)
|--------------------------------------------------------------------------
|
| A trigger that raises a driver message makes each insert fail on the
| stand-in. The bound values carry sentinels: none of them, and none of the
| driver's own text, may appear in the message, `__toString()`, the trace
| string, `errorInfo` or a previous exception.
*/

uses(TestCase::class);

const SFAIL_DRIVER_TEXT = 'SALARYDRIVERTEXT-sentinel-do-not-leak';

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
 * Everything an exception shows a reader, as one string.
 */
function sfailEverything(Throwable $failure): string
{
    $text = '';

    for ($e = $failure; $e !== null; $e = $e->getPrevious()) {
        $text .= $e->getMessage()."\n".$e->__toString()."\n".$e->getTraceAsString()."\n".json_encode($e instanceof PDOException ? $e->errorInfo : null)."\n";

        if ($e instanceof QueryException) {
            $text .= $e->getSql()."\n".json_encode($e->getBindings())."\n";
        }
    }

    return $text;
}

function sfailTrigger(string $table): void
{
    PayrollSeed::connection()->unprepared(sprintf(
        "create trigger sfail_%s_insert before insert on %s begin select raise(abort, '%s'); end",
        $table,
        $table,
        SFAIL_DRIVER_TEXT,
    ));
}

/**
 * @return array<string, mixed>
 */
function sfailAssignmentRow(string $employee, string $reason = 'sentinel-salary-reason'): array
{
    return [
        'id' => strtoupper(str_repeat('A', 26)), 'employee_id' => $employee, 'effective_from' => '2026-07-01', 'revision' => 1,
        'salary_structure_id' => null, 'basic_salary' => '987654.3210', 'pay_frequency' => 'monthly', 'reason' => $reason,
        'created_by' => PayrollSeed::creator(), 'created_at' => PayrollSeed::NOW,
    ];
}

/**
 * @return array{id: string, employee_id: string, component_id: string, effective_from: string, revision: int, mode: string, value: ?BigDecimal, reason: ?string, created_by: string, created_at: string}
 */
function sfailOverrideRow(string $employee, string $component, string $mode, ?BigDecimal $value): array
{
    return [
        'id' => strtoupper(str_repeat('B', 26)), 'employee_id' => $employee, 'component_id' => $component, 'effective_from' => '2026-07-01',
        'revision' => 1, 'mode' => $mode, 'value' => $value, 'reason' => 'sentinel-salary-reason',
        'created_by' => PayrollSeed::creator(), 'created_at' => PayrollSeed::NOW,
    ];
}

it('replaces a failed insert of either salary writer with an exception that carries no statement, binding, driver text or previous exception (AC-69)', function () {
    $employee = PayrollSeed::employee('sfail-employee');
    $component = PayrollSeed::component('MEAL');

    sfailTrigger('employee_salary_assignments');
    sfailTrigger('employee_salary_components');

    $statements = [
        'assignment insert' => fn () => app(SalaryAssignmentWriter::class)->insert(sfailAssignmentRow($employee)),
        'override amount insert' => fn () => app(SalaryOverrideWriter::class)->insert(sfailOverrideRow($employee, $component, 'amount', BigDecimal::of('55555.5555'))),
        'override percent insert' => fn () => app(SalaryOverrideWriter::class)->insert(sfailOverrideRow($employee, $component, 'percent', BigDecimal::of('77.7777'))),
        'override clear insert' => fn () => app(SalaryOverrideWriter::class)->insert(sfailOverrideRow($employee, $component, 'clear', null)),
    ];

    $examined = 0;

    foreach ($statements as $label => $statement) {
        try {
            $statement();
            $failure = null;
        } catch (Throwable $e) {
            $failure = $e;
        }

        expect($failure)->toBeInstanceOf(PayrollWriteFailed::class, $label);

        $everything = sfailEverything($failure);

        foreach (['987654', '55555', '77.7777', 'sentinel-salary-reason', SFAIL_DRIVER_TEXT, 'insert into'] as $needle) {
            expect(str_contains($everything, $needle))->toBeFalse($label.' leaked '.$needle);
        }

        expect($failure->getPrevious())->toBeNull();
        $examined++;
    }

    fwrite(STDOUT, "\nsalary write failures examined: {$examined}\n");

    expect($examined)->toBe(4);
});

it('keeps a duplicate key recognisable as a unique violation with no statement and no bindings (AC-69)', function () {
    $employee = PayrollSeed::employee('sfail-duplicate');
    $row = sfailAssignmentRow($employee);
    app(SalaryAssignmentWriter::class)->insert($row);

    try {
        app(SalaryAssignmentWriter::class)->insert($row);
        $failure = null;
    } catch (UniqueConstraintViolationException $e) {
        $failure = $e;
    }

    expect($failure)->toBeInstanceOf(UniqueConstraintViolationException::class)
        ->and($failure?->getBindings())->toBe([])
        ->and(str_contains(sfailEverything($failure ?? new \RuntimeException), 'sentinel-salary-reason'))->toBeFalse()
        ->and(str_contains(sfailEverything($failure ?? new \RuntimeException), '987654'))->toBeFalse()
        ->and($failure?->getPrevious())->toBeInstanceOf(PayrollWriteFailed::class);
});

it('keeps a deadlock, a lock wait and a locked database recognisable as concurrency errors through the salary tables (AC-69)', function (string $sqlState, int $driverCode, string $driverMessage) {
    $pdo = new PDOException($driverMessage);
    $pdo->errorInfo = [$sqlState, $driverCode, $driverMessage];
    $original = new QueryException('tenant', 'insert into x values (?)', ['987654.3210'], $pdo);

    $safe = PayrollWriteFailed::from($original, 'employee_salary_assignments', 'insert');

    expect((new ConcurrencyErrorDetector)->causedByConcurrencyError($safe))->toBeTrue()
        ->and(str_contains(sfailEverything($safe), '987654'))->toBeFalse()
        ->and($safe->getPrevious())->toBeNull();
})->with([
    'a deadlock' => ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'],
    'a lock wait timeout' => ['HY000', 1205, 'Lock wait timeout exceeded; try restarting transaction'],
    'a locked sqlite database' => ['HY000', 5, 'database is locked'],
]);

it('does not call an ordinary failure a concurrency error, so it is not retried (AC-69)', function () {
    $pdo = new PDOException('NOT NULL constraint failed');
    $pdo->errorInfo = ['23000', 19, 'NOT NULL constraint failed: employee_salary_components.amount'];

    $safe = PayrollWriteFailed::from(new QueryException('tenant', 'insert into x', ['v'], $pdo), 'employee_salary_components', 'insert');

    expect((new ConcurrencyErrorDetector)->causedByConcurrencyError($safe))->toBeFalse()
        ->and($safe->table)->toBe('employee_salary_components')
        ->and($safe->operation)->toBe('insert');
});
