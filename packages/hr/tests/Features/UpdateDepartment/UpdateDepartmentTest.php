<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Features\UpdateDepartment;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Features\UpdateDepartment\UpdateDepartment;
use Flexipos\Hr\Features\UpdateDepartment\UpdateDepartmentHandler;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 plan step 10 - UpdateDepartment (AC-18, AC-20, AC-21, AC-22)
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
 * @param  array<array-key, mixed>  $fields
 */
function updateDepartment(string $id, array $fields, string $actor): void
{
    app(UpdateDepartmentHandler::class)->handle(new UpdateDepartment($id, $fields, $actor));
}

it('stores a new name, head and branch, moves updated_at and writes one audit row (AC-22)', function () {
    $actor = HrSeed::actor('updater', HrPermissions::DEPARTMENTS_MANAGE);
    $id = HrSeed::department('D1');
    $head = HrSeed::employee('head');
    $branch = HrSeed::branch();

    updateDepartment($id, ['name' => ' Renamed ', 'manager_employee_id' => $head, 'branch_id' => $branch], $actor);

    $row = HrSeed::row('departments', $id);

    expect($row)->toMatchArray(['name' => 'Renamed', 'manager_employee_id' => $head, 'branch_id' => $branch])
        ->and($row['updated_at'])->not->toBe(HrSeed::NOW);

    $audit = HrSeed::onlyAuditRow();

    expect($audit['action'])->toBe('department_updated')
        ->and($audit['subject_type'])->toBe('department')
        ->and($audit['subject_id'])->toBe($id)
        ->and($audit['before']['name'])->toBe('Department D1')
        ->and($audit['after']['name'])->toBe('Renamed')
        ->and($audit['changed_fields'])->toContain('name', 'manager_employee_id', 'branch_id');
});

it('refuses each field with its own operation, whole, and stores nothing (AC-22, D-21)', function (string $field, mixed $value) {
    $actor = HrSeed::actor('updater', HrPermissions::DEPARTMENTS_MANAGE);
    $id = HrSeed::department('D1');
    $before = HrSeed::snapshot('departments');

    $refused = HrRefusals::expect(HrRefusal::NotUpdatableHere, fn () => updateDepartment($id, ['name' => 'Fine', $field => $value], $actor));

    expect($refused->context['fields'])->toBe([$field])
        ->and(HrSeed::snapshot('departments'))->toBe($before)
        ->and(HrSeed::audit())->toBe([]);
})->with([
    'code' => ['code', 'NEW'],
    'parent_id' => ['parent_id', null],
    'is_active' => ['is_active', false],
    'id' => ['id', 'X'],
    'deleted_at' => ['deleted_at', '2026-01-01'],
]);

it('refuses an unknown field as validation, and the control without it succeeds (AC-22)', function () {
    $actor = HrSeed::actor('updater', HrPermissions::DEPARTMENTS_MANAGE);
    $id = HrSeed::department('D1');

    HrRefusals::expect(HrRefusal::Validation, fn () => updateDepartment($id, ['colour' => 'red'], $actor));

    updateDepartment($id, ['name' => 'Fine'], $actor);

    expect(HrSeed::row('departments', $id)['name'])->toBe('Fine');
});

it('treats a request that changes nothing as success with no audit row and no new updated_at (AC-22)', function () {
    $actor = HrSeed::actor('updater', HrPermissions::DEPARTMENTS_MANAGE);
    $head = HrSeed::employee('head');
    $id = HrSeed::department('D1', ['manager_employee_id' => $head]);
    $before = HrSeed::row('departments', $id);

    updateDepartment($id, [], $actor);
    updateDepartment($id, ['name' => 'Department D1', 'manager_employee_id' => $head], $actor);

    expect(HrSeed::row('departments', $id))->toBe($before)
        ->and(HrSeed::audit())->toBe([]);
});

it('clears the head and the branch with null (AC-20, AC-21)', function () {
    $actor = HrSeed::actor('updater', HrPermissions::DEPARTMENTS_MANAGE);
    $id = HrSeed::department('D1', ['manager_employee_id' => HrSeed::employee('head'), 'branch_id' => HrSeed::branch()]);

    updateDepartment($id, ['manager_employee_id' => null, 'branch_id' => null], $actor);

    expect(HrSeed::row('departments', $id))->toMatchArray(['manager_employee_id' => null, 'branch_id' => null]);
});

it('checks a new head and a new branch like a create does (AC-20, AC-21)', function () {
    $actor = HrSeed::actor('updater', HrPermissions::DEPARTMENTS_MANAGE);
    $id = HrSeed::department('D1');
    $ghost = HrSeed::employee('ghost', ['deleted_at' => HrSeed::NOW]);
    $inactive = HrSeed::branch(false);

    HrRefusals::expect(HrRefusal::ReferenceNotFound, fn () => updateDepartment($id, ['manager_employee_id' => $ghost], $actor));
    HrRefusals::expect(HrRefusal::ReferenceInactive, fn () => updateDepartment($id, ['branch_id' => $inactive], $actor));

    HrSeed::connection()->table('branches')->where('id', $inactive)->update(['is_active' => true]);
    updateDepartment($id, ['branch_id' => $inactive], $actor);

    expect(HrSeed::row('departments', $id)['branch_id'])->toBe($inactive);
});

it('does not refuse a held inactive branch on an unrelated rename (only a changed field is checked)', function () {
    $actor = HrSeed::actor('updater', HrPermissions::DEPARTMENTS_MANAGE);
    $id = HrSeed::department('D1', ['branch_id' => HrSeed::branch(false)]);

    updateDepartment($id, ['name' => 'Renamed'], $actor);

    expect(HrSeed::row('departments', $id)['name'])->toBe('Renamed');
});

it('refuses a rename onto a live sibling name, but allows a re-cased own name and another parent (AC-18)', function () {
    $actor = HrSeed::actor('updater', HrPermissions::DEPARTMENTS_MANAGE);
    $top = HrSeed::department('TOP');
    $one = HrSeed::department('S1', ['name' => 'Sales', 'parent_id' => $top]);
    HrSeed::department('S2', ['name' => 'Ops', 'parent_id' => $top]);
    HrSeed::department('S3', ['name' => 'Ops']);

    HrRefusals::expect(HrRefusal::NameInUse, fn () => updateDepartment($one, ['name' => ' OPS '], $actor));

    updateDepartment($one, ['name' => 'SALES'], $actor);

    expect(HrSeed::row('departments', $one)['name'])->toBe('SALES');
});

it('finds nothing for an unknown or soft-deleted department, and refuses a malformed id (AC-22)', function () {
    $actor = HrSeed::actor('updater', HrPermissions::DEPARTMENTS_MANAGE);
    $deleted = HrSeed::department('D1', ['deleted_at' => HrSeed::NOW]);

    HrRefusals::expect(HrRefusal::NotFound, fn () => updateDepartment($deleted, ['name' => 'x'], $actor));
    HrRefusals::expect(HrRefusal::NotFound, fn () => updateDepartment(strtoupper((string) Str::ulid()), ['name' => 'x'], $actor));
    HrRefusals::expect(HrRefusal::Validation, fn () => updateDepartment('nope', ['name' => 'x'], $actor));
});
