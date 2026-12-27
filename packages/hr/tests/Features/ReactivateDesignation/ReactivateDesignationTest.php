<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Features\ReactivateDesignation;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Features\CreateDesignation\CreateDesignation;
use Flexipos\Hr\Features\CreateDesignation\CreateDesignationHandler;
use Flexipos\Hr\Features\DeactivateDesignation\DeactivateDesignation;
use Flexipos\Hr\Features\DeactivateDesignation\DeactivateDesignationHandler;
use Flexipos\Hr\Features\ReactivateDesignation\ReactivateDesignation;
use Flexipos\Hr\Features\ReactivateDesignation\ReactivateDesignationHandler;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 plan step 13 - ReactivateDesignation (AC-36)
|--------------------------------------------------------------------------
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

function reactivateDesignation(string $id, string $actor): void
{
    app(ReactivateDesignationHandler::class)->handle(new ReactivateDesignation($id, $actor));
}

it('reactivates an inactive designation and writes one audit row (AC-36)', function () {
    $actor = HrSeed::actor('reactivator', HrPermissions::DESIGNATIONS_MANAGE);
    $id = HrSeed::designation('G1', ['is_active' => false]);

    reactivateDesignation($id, $actor);

    $audit = HrSeed::onlyAuditRow();

    expect(HrSeed::row('designations', $id)['is_active'])->toBe(1)
        ->and($audit['action'])->toBe('designation_reactivated')
        ->and($audit['before']['is_active'])->toBe(0)
        ->and($audit['after']['is_active'])->toBe(1);
});

it('refuses reactivating an active designation (AC-36)', function () {
    $actor = HrSeed::actor('reactivator', HrPermissions::DESIGNATIONS_MANAGE);
    $id = HrSeed::designation('G1');

    HrRefusals::expect(HrRefusal::AlreadyActive, fn () => reactivateDesignation($id, $actor));

    expect(HrSeed::audit())->toBe([]);
});

it('requires the designation department to be active, and allows it once the department is reactivated (AC-36)', function () {
    $actor = HrSeed::actor('reactivator', HrPermissions::DESIGNATIONS_MANAGE);
    $department = HrSeed::department('D1', ['is_active' => false]);
    $id = HrSeed::designation('G1', ['department_id' => $department, 'is_active' => false]);

    HrRefusals::expect(HrRefusal::ReferenceInactive, fn () => reactivateDesignation($id, $actor));

    expect(HrSeed::row('designations', $id)['is_active'])->toBe(0)
        ->and(HrSeed::audit())->toBe([]);

    HrSeed::connection()->table('departments')->where('id', $department)->update(['is_active' => true]);

    reactivateDesignation($id, $actor);

    expect(HrSeed::row('designations', $id)['is_active'])->toBe(1);
});

it('allows a designation with no department to be reactivated (AC-36)', function () {
    $actor = HrSeed::actor('reactivator', HrPermissions::DESIGNATIONS_MANAGE);
    $id = HrSeed::designation('G1', ['is_active' => false]);

    reactivateDesignation($id, $actor);

    expect(HrSeed::row('designations', $id)['is_active'])->toBe(1);
});

it('round-trips through deactivation and back, one audit row per change (AC-36)', function () {
    $actor = HrSeed::actor('manager', HrPermissions::DESIGNATIONS_MANAGE);
    $id = HrSeed::designation('G1');

    app(DeactivateDesignationHandler::class)->handle(new DeactivateDesignation($id, $actor));

    // The refusal as a profile's designation is AC-44 (plan step 16); here
    // the lifecycle's own contract is that a deactivated row is not active.
    expect(HrSeed::row('designations', $id)['is_active'])->toBe(0);

    reactivateDesignation($id, $actor);

    app(CreateDesignationHandler::class)->handle(new CreateDesignation(['code' => 'G2', 'name' => 'Other', 'level' => 1], $actor));

    expect(HrSeed::row('designations', $id)['is_active'])->toBe(1)
        ->and(HrSeed::audit())->toHaveCount(3);
});

it('finds nothing for an unknown or soft-deleted designation (AC-36)', function () {
    $actor = HrSeed::actor('reactivator', HrPermissions::DESIGNATIONS_MANAGE);
    $deleted = HrSeed::designation('G1', ['deleted_at' => HrSeed::NOW, 'is_active' => false]);

    HrRefusals::expect(HrRefusal::NotFound, fn () => reactivateDesignation($deleted, $actor));
    HrRefusals::expect(HrRefusal::Validation, fn () => reactivateDesignation('nope', $actor));
});
