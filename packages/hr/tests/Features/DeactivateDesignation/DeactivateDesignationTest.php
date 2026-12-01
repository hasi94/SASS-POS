<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Features\DeactivateDesignation;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Features\DeactivateDesignation\DeactivateDesignation;
use Flexipos\Hr\Features\DeactivateDesignation\DeactivateDesignationHandler;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 plan step 13 - DeactivateDesignation (AC-36)
|--------------------------------------------------------------------------
|
| A profile's refusal of an inactive designation is AC-44, proved in plan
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

function deactivateDesignation(string $id, string $actor): void
{
    app(DeactivateDesignationHandler::class)->handle(new DeactivateDesignation($id, $actor));
}

it('deactivates an active designation, keeps the profiles that hold it and writes one audit row (AC-36)', function () {
    $actor = HrSeed::actor('deactivator', HrPermissions::DESIGNATIONS_MANAGE);
    $id = HrSeed::designation('G1');
    $employee = HrSeed::employee('worker');
    HrSeed::profile($employee, ['designation_id' => $id]);

    deactivateDesignation($id, $actor);

    $audit = HrSeed::onlyAuditRow();

    expect(HrSeed::row('designations', $id)['is_active'])->toBe(0)
        ->and(HrSeed::connection()->table('employee_profiles')->where('employee_id', $employee)->value('designation_id'))->toBe($id)
        ->and($audit['action'])->toBe('designation_deactivated')
        ->and($audit['subject_type'])->toBe('designation')
        ->and($audit['before']['is_active'])->toBe(1)
        ->and($audit['after']['is_active'])->toBe(0);
});

it('refuses deactivating an inactive designation with no second audit row (AC-36)', function () {
    $actor = HrSeed::actor('deactivator', HrPermissions::DESIGNATIONS_MANAGE);
    $id = HrSeed::designation('G1');

    deactivateDesignation($id, $actor);

    HrRefusals::expect(HrRefusal::AlreadyInactive, fn () => deactivateDesignation($id, $actor));

    expect(HrSeed::audit())->toHaveCount(1);
});

it('finds nothing for an unknown or soft-deleted designation (AC-36)', function () {
    $actor = HrSeed::actor('deactivator', HrPermissions::DESIGNATIONS_MANAGE);
    $deleted = HrSeed::designation('G1', ['deleted_at' => HrSeed::NOW]);

    HrRefusals::expect(HrRefusal::NotFound, fn () => deactivateDesignation($deleted, $actor));
    HrRefusals::expect(HrRefusal::Validation, fn () => deactivateDesignation('nope', $actor));
});
