<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Features\GetDepartment;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Features\GetDepartment\GetDepartment;
use Flexipos\Hr\Features\GetDepartment\GetDepartmentHandler;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 plan step 12 - GetDepartment (AC-26, AC-54, D-46)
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
function getDepartment(string $id, string $actor): array
{
    return app(GetDepartmentHandler::class)->handle(new GetDepartment($id, $actor));
}

it('returns the list fields plus the child count and the live profile count (AC-26)', function () {
    $actor = HrSeed::actor('viewer', HrPermissions::DEPARTMENTS_VIEW);
    $head = HrSeed::employee('head');
    $id = HrSeed::department('D1', ['manager_employee_id' => $head]);
    HrSeed::department('C1', ['parent_id' => $id]);
    HrSeed::department('C2', ['parent_id' => $id]);
    HrSeed::department('C3', ['parent_id' => $id, 'deleted_at' => HrSeed::NOW]);

    HrSeed::profile(HrSeed::employee('w1'), ['department_id' => $id]);
    HrSeed::profile(HrSeed::employee('w2'), ['department_id' => $id]);
    // A retained profile of a soft-deleted employee is not counted (D-46).
    HrSeed::profile(HrSeed::employee('w3', ['deleted_at' => HrSeed::NOW]), ['department_id' => $id]);

    $detail = getDepartment($id, $actor);

    expect(array_keys($detail))->toBe(['id', 'code', 'name', 'parent_id', 'manager_employee_id', 'branch_id', 'is_active', 'child_count', 'live_profile_count'])
        ->and($detail)->toMatchArray(['id' => $id, 'code' => 'D1', 'manager_employee_id' => $head, 'child_count' => 2, 'live_profile_count' => 2]);
});

it('finds nothing for an unknown or soft-deleted id and refuses a malformed one (AC-26)', function () {
    $actor = HrSeed::actor('viewer', HrPermissions::DEPARTMENTS_VIEW);
    $deleted = HrSeed::department('D1', ['deleted_at' => HrSeed::NOW]);

    HrRefusals::expect(HrRefusal::NotFound, fn () => getDepartment($deleted, $actor));
    HrRefusals::expect(HrRefusal::NotFound, fn () => getDepartment(strtoupper((string) Str::ulid()), $actor));
    HrRefusals::expect(HrRefusal::Validation, fn () => getDepartment('nope', $actor));
});
