<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Features\ReactivateDepartment;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Features\CreateDepartment\CreateDepartment;
use Flexipos\Hr\Features\CreateDepartment\CreateDepartmentHandler;
use Flexipos\Hr\Features\CreateDesignation\CreateDesignation;
use Flexipos\Hr\Features\CreateDesignation\CreateDesignationHandler;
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
| T-038 plan step 11 - ReactivateDepartment (AC-24)
|--------------------------------------------------------------------------
|
| A profile's refusal of an inactive department is AC-44, proved in plan
| step 16.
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

function reactivateActor(): string
{
    return HrSeed::actor('reactivator-'.uniqid(), HrPermissions::DEPARTMENTS_MANAGE, HrPermissions::DESIGNATIONS_MANAGE);
}

it('reactivates an inactive department and writes one audit row (AC-24)', function () {
    $actor = reactivateActor();
    $id = HrSeed::department('D1', ['is_active' => false]);

    app(ReactivateDepartmentHandler::class)->handle(new ReactivateDepartment($id, $actor));

    $audit = HrSeed::onlyAuditRow();

    expect(HrSeed::row('departments', $id)['is_active'])->toBe(1)
        ->and($audit['action'])->toBe('department_reactivated')
        ->and($audit['before']['is_active'])->toBe(0)
        ->and($audit['after']['is_active'])->toBe(1);
});

it('refuses reactivating an active department (AC-24)', function () {
    $actor = reactivateActor();
    $id = HrSeed::department('D1');

    HrRefusals::expect(HrRefusal::AlreadyActive, fn () => app(ReactivateDepartmentHandler::class)->handle(new ReactivateDepartment($id, $actor)));

    expect(HrSeed::audit())->toBe([]);
});

it('refuses reactivation under an inactive parent, and allows it once the parent is active (AC-24)', function () {
    $actor = reactivateActor();
    $parent = HrSeed::department('P', ['is_active' => false]);
    $child = HrSeed::department('C', ['parent_id' => $parent, 'is_active' => false]);

    HrRefusals::expect(HrRefusal::ReferenceInactive, fn () => app(ReactivateDepartmentHandler::class)->handle(new ReactivateDepartment($child, $actor)));

    expect(HrSeed::row('departments', $child)['is_active'])->toBe(0)
        ->and(HrSeed::audit())->toBe([]);

    app(ReactivateDepartmentHandler::class)->handle(new ReactivateDepartment($parent, $actor));
    app(ReactivateDepartmentHandler::class)->handle(new ReactivateDepartment($child, $actor));

    expect(HrSeed::row('departments', $child)['is_active'])->toBe(1)
        ->and(HrSeed::audit())->toHaveCount(2);
});

it('refuses a deactivated department as a parent and as a designation department, then allows both after reactivation (AC-24, AC-19, AC-34)', function () {
    $actor = reactivateActor();
    $id = HrSeed::department('D1');

    app(DeactivateDepartmentHandler::class)->handle(new DeactivateDepartment($id, $actor));

    $asParent = fn () => app(CreateDepartmentHandler::class)->handle(new CreateDepartment(['code' => 'C1', 'name' => 'child', 'parent_id' => $id], $actor));
    $asDesignation = fn () => app(CreateDesignationHandler::class)->handle(new CreateDesignation(['code' => 'G1', 'name' => 'Clerk', 'level' => 1, 'department_id' => $id], $actor));

    HrRefusals::expect(HrRefusal::ReferenceInactive, $asParent);
    HrRefusals::expect(HrRefusal::ReferenceInactive, $asDesignation);

    app(ReactivateDepartmentHandler::class)->handle(new ReactivateDepartment($id, $actor));

    $asParent();
    $asDesignation();

    expect(HrSeed::snapshot('departments'))->toHaveCount(2)
        ->and(HrSeed::snapshot('designations'))->toHaveCount(1);
});

it('finds nothing for an unknown or soft-deleted department (AC-24)', function () {
    $actor = reactivateActor();
    $deleted = HrSeed::department('D1', ['deleted_at' => HrSeed::NOW, 'is_active' => false]);

    HrRefusals::expect(HrRefusal::NotFound, fn () => app(ReactivateDepartmentHandler::class)->handle(new ReactivateDepartment($deleted, $actor)));
    HrRefusals::expect(HrRefusal::Validation, fn () => app(ReactivateDepartmentHandler::class)->handle(new ReactivateDepartment('nope', $actor)));
});
