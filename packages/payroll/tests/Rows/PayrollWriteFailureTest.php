<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Rows;

use Brick\Math\BigDecimal;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Components\PayComponentWriter;
use Flexipos\Payroll\Structures\SalaryStructureWriter;
use Flexipos\Payroll\Structures\StructureLineWriter;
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
| T-048 step D1 - sanitized write failures (AC-69, AC-68; the T-044
| `LeaveWriteFailureTest` shape)
|--------------------------------------------------------------------------
|
| A trigger that raises a driver message makes every writer statement fail on
| the stand-in. The bound values carry sentinels: none of them, and none of the
| driver's own text, may appear in the message, `__toString()`, the trace string,
| `errorInfo` or a previous exception.
*/

uses(TestCase::class);

const PFAIL_DRIVER_TEXT = 'DRIVERTEXT-sentinel-do-not-leak';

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
function pfailEverything(Throwable $failure): string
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

/**
 * A trigger that fails the named statement kind on a table with the driver text above.
 */
function pfailTrigger(string $table, string $event): void
{
    PayrollSeed::connection()->unprepared(sprintf(
        "create trigger pfail_%s_%s before %s on %s begin select raise(abort, '%s'); end",
        $table,
        $event,
        $event,
        $table,
        PFAIL_DRIVER_TEXT,
    ));
}

it('replaces a failed writer statement with an exception that carries no statement, binding, driver text or previous exception (AC-69)', function () {
    $component = PayrollSeed::component('MEAL');
    $structure = PayrollSeed::structure('OFFICE');
    $line = PayrollSeed::line($structure, $component);
    $other = PayrollSeed::component('OTHER');
    $sentinel = 'sentinel-structure-description 55555.5555 77.7777 987654.3210';

    $components = app(PayComponentWriter::class);
    $structures = app(SalaryStructureWriter::class);
    $lines = app(StructureLineWriter::class);

    foreach (['pay_components' => ['insert', 'update'], 'salary_structures' => ['insert', 'update'], 'salary_structure_components' => ['insert', 'delete']] as $table => $events) {
        foreach ($events as $event) {
            pfailTrigger($table, $event);
        }
    }

    $statements = [
        'pay_components insert' => fn () => $components->insert(['id' => strtoupper(str_repeat('A', 26)), 'code' => 'NEW', 'name' => $sentinel, 'kind' => 'earning', 'calculation' => 'fixed', 'is_taxable' => true, 'is_active' => true, 'created_by' => PayrollSeed::creator(), 'created_at' => PayrollSeed::NOW, 'updated_at' => PayrollSeed::NOW, 'deleted_at' => null]),
        'pay_components update' => fn () => $components->update($component, ['name' => $sentinel], PayrollSeed::NOW),
        'pay_components set_active' => fn () => $components->setActive($component, false, PayrollSeed::NOW),
        'pay_components soft_delete' => fn () => $components->softDelete($component, PayrollSeed::NOW),
        'salary_structures insert' => fn () => $structures->insert(['id' => strtoupper(str_repeat('B', 26)), 'code' => 'NEW', 'name' => 'n', 'description' => $sentinel, 'cloned_from_id' => null, 'is_active' => true, 'created_by' => PayrollSeed::creator(), 'created_at' => PayrollSeed::NOW, 'updated_at' => PayrollSeed::NOW, 'deleted_at' => null]),
        'salary_structures update' => fn () => $structures->update($structure, ['description' => $sentinel], PayrollSeed::NOW),
        'salary_structures touch' => fn () => $structures->touch($structure, PayrollSeed::NOW),
        'salary_structures set_active' => fn () => $structures->setActive($structure, false, PayrollSeed::NOW),
        'salary_structures soft_delete' => fn () => $structures->softDelete($structure, PayrollSeed::NOW),
        'lines insert' => fn () => $lines->insertLines($structure, [['component_id' => $other, 'mode' => 'amount', 'value' => BigDecimal::of('55555.5555')]]),
        'lines delete' => fn () => $lines->deleteLines($structure, [$line]),
    ];

    // The set_active, soft_delete and touch statements are updates: they fail on the same triggers.
    $examined = 0;

    foreach ($statements as $label => $statement) {
        try {
            $statement();
            $failure = null;
        } catch (Throwable $e) {
            $failure = $e;
        }

        expect($failure)->toBeInstanceOf(PayrollWriteFailed::class, $label);

        $everything = pfailEverything($failure);

        foreach (['sentinel-structure-description', '55555', '77.7777', '987654', PFAIL_DRIVER_TEXT, 'insert into', 'update "'] as $needle) {
            expect(str_contains($everything, $needle))->toBeFalse($label.' leaked '.$needle);
        }

        expect($failure->getPrevious())->toBeNull();
        $examined++;
    }

    fwrite(STDOUT, "\nwrite failures examined: {$examined}\n");

    expect($examined)->toBe(11);
});

it('keeps a duplicate key recognisable as a unique violation with no statement and no bindings (AC-69)', function () {
    PayrollSeed::component('MEAL');
    $writer = app(PayComponentWriter::class);

    try {
        $writer->insert(['id' => strtoupper(str_repeat('C', 26)), 'code' => 'MEAL', 'name' => 'sentinel-structure-description', 'kind' => 'earning', 'calculation' => 'fixed', 'is_taxable' => true, 'is_active' => true, 'created_by' => PayrollSeed::creator(), 'created_at' => PayrollSeed::NOW, 'updated_at' => PayrollSeed::NOW, 'deleted_at' => null]);
        $failure = null;
    } catch (UniqueConstraintViolationException $e) {
        $failure = $e;
    }

    expect($failure)->toBeInstanceOf(UniqueConstraintViolationException::class)
        ->and($failure?->getBindings())->toBe([])
        ->and(str_contains(pfailEverything($failure ?? new \RuntimeException), 'sentinel-structure-description'))->toBeFalse()
        ->and($failure?->getPrevious())->toBeInstanceOf(PayrollWriteFailed::class);
});

it('keeps a deadlock, a lock wait and a locked database recognisable as concurrency errors so the one retry still happens (AC-69)', function (string $sqlState, int $driverCode, string $driverMessage) {
    $pdo = new PDOException($driverMessage);
    $pdo->errorInfo = [$sqlState, $driverCode, $driverMessage];
    $original = new QueryException('tenant', 'update x set y = ?', ['sentinel-structure-description'], $pdo);

    $safe = PayrollWriteFailed::from($original, 'pay_components', 'update');

    expect((new ConcurrencyErrorDetector)->causedByConcurrencyError($safe))->toBeTrue()
        ->and(str_contains(pfailEverything($safe), 'sentinel-structure-description'))->toBeFalse()
        ->and($safe->getPrevious())->toBeNull();
})->with([
    'a deadlock' => ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'],
    'a lock wait timeout' => ['HY000', 1205, 'Lock wait timeout exceeded; try restarting transaction'],
    'a locked sqlite database' => ['HY000', 5, 'database is locked'],
]);

it('does not call an ordinary failure a concurrency error, so it is not retried (AC-69)', function () {
    $pdo = new PDOException('NOT NULL constraint failed');
    $pdo->errorInfo = ['23000', 19, 'NOT NULL constraint failed: pay_components.name'];

    $safe = PayrollWriteFailed::from(new QueryException('tenant', 'insert into x', ['v'], $pdo), 'pay_components', 'insert');

    expect((new ConcurrencyErrorDetector)->causedByConcurrencyError($safe))->toBeFalse()
        ->and($safe->table)->toBe('pay_components')
        ->and($safe->operation)->toBe('insert')
        ->and($safe->sqlState)->toBe('23000')
        ->and($safe->driverCode)->toBe(19);
});
