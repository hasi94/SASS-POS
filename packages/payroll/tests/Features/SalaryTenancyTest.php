<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Features;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Organization\SettingsRegistrySync;
use Flexipos\Organization\Features\SetSetting\SetSetting;
use Flexipos\Organization\Features\SetSetting\SetSettingHandler;
use Flexipos\Payroll\Registry\PayrollPermissions;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-050 step M4 - a salary operation stays inside its tenant (T-048 AC-85)
|--------------------------------------------------------------------------
|
| Two tenant databases hold the same ids, codes and dates with different figures
| and a different rounding setting.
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

const STEN_EMPLOYEE = '0STENEMPX0YEE0000000000000';

const STEN_ASSIGNMENT = '0STENASS1GNMENT00000000000';

/**
 * Enter a tenant and give it the same ids, codes and dates with its own figure and rounding places.
 *
 * @return array{actor: string, component: string}
 */
function stenSeed(string $tenant, string $basic, string $amount, int $places): array
{
    AccessTenantFixture::switchTo($tenant);
    PayrollSeed::fixClock();

    PayrollSeed::employee('sten-'.$tenant, ['id' => STEN_EMPLOYEE]);
    $component = PayrollSeed::component('MEAL', ['id' => str_pad('0STENC0MP', 26, '0')]);
    $actor = PayrollSeed::actor('sten-actor-'.$tenant, PayrollPermissions::KEYS);
    PayrollSeed::assignment(STEN_EMPLOYEE, ['id' => STEN_ASSIGNMENT, 'basic_salary' => $basic]);
    PayrollSeed::override(STEN_EMPLOYEE, $component, ['id' => str_pad('0STEN0VERR1DE', 26, '0'), 'amount' => $amount]);

    app(SettingsRegistrySync::class)->sync();
    app(SetSettingHandler::class)->handle(new SetSetting(['key' => 'payroll.rounding_places', 'scope_type' => 'company', 'scope_id' => null, 'value' => $places], $actor));

    return ['actor' => $actor, 'component' => $component];
}

/**
 * The four reads of the employee, as plain figures.
 *
 * @return list<mixed>
 */
function stenReads(string $actor): array
{
    $calculation = PayrollOps::calculate(['employee_id' => STEN_EMPLOYEE, 'date' => '2026-10-15'], $actor);

    return [
        array_map(static fn ($view): string => $view->basicSalary, PayrollOps::listAssignments(['employee_id' => STEN_EMPLOYEE], null, null, $actor)->items),
        array_map(static fn ($view): ?string => $view->value, PayrollOps::listOverrides(['employee_id' => STEN_EMPLOYEE], null, null, $actor)->items),
        PayrollOps::getInForce(['employee_id' => STEN_EMPLOYEE, 'date' => '2026-10-15'], $actor)->basicSalary,
        [$calculation->basic, $calculation->gross, $calculation->roundingPlaces],
    ];
}

it('reads A\'s rows and setting in A, leaves B row for row as it was, and reads B\'s in B (AC-85)', function () {
    $a = stenSeed('tenant-a', '1000.5500', '10.5500', 0);
    $b = stenSeed('tenant-b', '2000.5500', '20.5500', 4);
    $before = PayrollWorld::snapshot();

    AccessTenantFixture::switchTo('tenant-a');
    PayrollSeed::fixClock();

    expect(stenReads($a['actor']))->toBe([['1000.5500'], ['10.5500'], '1000.5500', ['1001.0000', '1012.0000', 0]]);

    PayrollOps::assignSalary(PayrollOps::assignmentBody(STEN_EMPLOYEE, ['effective_from' => '2026-11-01', 'basic_salary' => '1100']), $a['actor']);
    PayrollOps::setOverride(PayrollOps::overrideBody(STEN_EMPLOYEE, $a['component'], ['effective_from' => '2026-11-01', 'amount' => '11']), $a['actor']);

    AccessTenantFixture::switchTo('tenant-b');
    PayrollSeed::fixClock();

    expect(PayrollWorld::snapshot())->toBe($before)
        ->and(stenReads($b['actor']))->toBe([['2000.5500'], ['20.5500'], '2000.5500', ['2000.5500', '2021.1000', 4]]);
});
