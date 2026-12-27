<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Features\DeactivateDepartment;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Features\DeactivateDepartment\DeactivateDepartment;
use Flexipos\Hr\Features\DeactivateDepartment\DeactivateDepartmentHandler;
use Flexipos\Hr\Features\ReactivateDepartment\ReactivateDepartment;
use Flexipos\Hr\Features\ReactivateDepartment\ReactivateDepartmentHandler;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 plan step 11 - DeactivateDepartment and ReactivateDepartment (AC-24)
|--------------------------------------------------------------------------
|
| Reactivation shares this folder's file: the pair is one lifecycle and the
| second slice's own folder carries its refusals. A profile's refusal of an
| inactive department is AC-44, proved in plan step 16.
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/hr-fixture.php';

beforeEach(function () {
    AccessTenantFixture::boot();
    hrEnterTenant();
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

function lifecycleActor(): string
{
    return HrSeed::actor('lifecycle-'.uniqid(), HrPermissions::DEPARTMENTS_MANAGE, HrPermissions::DESIGNATIONS_MANAGE);
}

it('deactivates an active department, keeps its children and profiles pointing at it and writes one audit row (AC-24)', function () {
    $actor = lifecycleActor();
    $id = HrSeed::department('D1');
    $child = HrSeed::department('D2', ['parent_id' => $id]);
    $employee = HrSeed::employee('worker');
    HrSeed::profile($employee, ['department_id' => $id]);

    app(DeactivateDepartmentHandler::class)->handle(new DeactivateDepartment($id, $actor));

    $audit = HrSeed::onlyAuditRow();

    expect(HrSeed::row('departments', $id)['is_active'])->toBe(0)
        ->and(HrSeed::row('departments', $child)['parent_id'])->toBe($id)
        ->and(HrSeed::connection()->table('employee_profiles')->where('employee_id', $employee)->value('department_id'))->toBe($id)
        ->and($audit['action'])->toBe('department_deactivated')
        ->and($audit['before']['is_active'])->toBe(1)
        ->and($audit['after']['is_active'])->toBe(0);
});

it('refuses deactivating an inactive department with no second audit row (AC-24)', function () {
    $actor = lifecycleActor();
    $id = HrSeed::department('D1');

    app(DeactivateDepartmentHandler::class)->handle(new DeactivateDepartment($id, $actor));

    HrRefusals::expect(HrRefusal::AlreadyInactive, fn () => app(DeactivateDepartmentHandler::class)->handle(new DeactivateDepartment($id, $actor)));

    expect(HrSeed::audit())->toHaveCount(1);
});

it('finds nothing for an unknown or soft-deleted department (AC-24)', function () {
    $actor = lifecycleActor();
    $deleted = HrSeed::department('D1', ['deleted_at' => HrSeed::NOW, 'is_active' => false]);

    HrRefusals::expect(HrRefusal::NotFound, fn () => app(DeactivateDepartmentHandler::class)->handle(new DeactivateDepartment($deleted, $actor)));
    HrRefusals::expect(HrRefusal::NotFound, fn () => app(ReactivateDepartmentHandler::class)->handle(new ReactivateDepartment($deleted, $actor)));
    HrRefusals::expect(HrRefusal::Validation, fn () => app(DeactivateDepartmentHandler::class)->handle(new DeactivateDepartment('nope', $actor)));
});
