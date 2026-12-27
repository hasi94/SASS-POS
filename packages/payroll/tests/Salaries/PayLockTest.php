<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Salaries;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Salaries\NoPayLock;
use Flexipos\Payroll\Salaries\PayLock;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use Tests\TestCase;

uses(TestCase::class);

/*
|--------------------------------------------------------------------------
| T-050 step I1 - the pay-lock seam (AC-32 seam half, AC-87, R-8 / D-61)
|--------------------------------------------------------------------------
*/

beforeEach(function () {
    PayrollWorld::boot();
});

afterEach(function () {
    PayrollWorld::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

it('binds the default answer, which is no (AC-32, AC-87, R-8): the container resolves a NoPayLock', function () {
    expect(app(PayLock::class))->toBeInstanceOf(NoPayLock::class);
});

it('answers false for any employee and date and issues no statement', function () {
    $captured = PayrollWorld::capture(fn (): array => [
        app(PayLock::class)->isLocked(PayrollOps::ulid(), '2026-01-01'),
        app(PayLock::class)->isLocked(PayrollOps::ulid(), '2099-12-31'),
    ]);

    expect($captured['result'])->toBe([false, false])
        ->and($captured['statements'])->toBe([])
        ->and($captured['begins'])->toBe(0);
});

it('is replaced by rebinding the container, with no handler edited (AC-87)', function () {
    $locked = new class implements PayLock
    {
        public function isLocked(string $employeeId, string $date): bool
        {
            return true;
        }
    };

    app()->instance(PayLock::class, $locked);

    expect(app(PayLock::class)->isLocked(PayrollOps::ulid(), '2026-01-01'))->toBeTrue();
});
