<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Features\GetDesignation;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Features\GetDesignation\GetDesignation;
use Flexipos\Hr\Features\GetDesignation\GetDesignationHandler;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 plan step 13 - GetDesignation (AC-38, D-46)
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

/**
 * @return array<string, mixed>
 */
function getDesignation(string $id, string $actor): array
{
    return app(GetDesignationHandler::class)->handle(new GetDesignation($id, $actor));
}

it('returns the list fields plus the live profile count (AC-38, D-46)', function () {
    $actor = HrSeed::actor('viewer', HrPermissions::DESIGNATIONS_VIEW);
    $department = HrSeed::department('D1');
    $id = HrSeed::designation('G1', ['department_id' => $department, 'level' => 4]);

    HrSeed::profile(HrSeed::employee('w1'), ['designation_id' => $id]);
    HrSeed::profile(HrSeed::employee('w2', ['status' => 'suspended']), ['designation_id' => $id]);
    // A retained profile of a soft-deleted employee is not counted.
    HrSeed::profile(HrSeed::employee('w3', ['deleted_at' => HrSeed::NOW]), ['designation_id' => $id]);

    $detail = getDesignation($id, $actor);

    expect(array_keys($detail))->toBe(['id', 'code', 'name', 'department_id', 'level', 'is_active', 'live_profile_count'])
        ->and($detail)->toMatchArray(['id' => $id, 'code' => 'G1', 'department_id' => $department, 'level' => 4, 'is_active' => true, 'live_profile_count' => 2]);
});

it('finds nothing for an unknown or soft-deleted id and refuses a malformed one (AC-38)', function () {
    $actor = HrSeed::actor('viewer', HrPermissions::DESIGNATIONS_VIEW);
    $deleted = HrSeed::designation('G1', ['deleted_at' => HrSeed::NOW]);

    HrRefusals::expect(HrRefusal::NotFound, fn () => getDesignation($deleted, $actor));
    HrRefusals::expect(HrRefusal::NotFound, fn () => getDesignation(strtoupper((string) Str::ulid()), $actor));
    HrRefusals::expect(HrRefusal::Validation, fn () => getDesignation('nope', $actor));
});
