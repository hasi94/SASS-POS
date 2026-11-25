<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Features\UpdateDesignation;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Features\UpdateDesignation\UpdateDesignation;
use Flexipos\Hr\Features\UpdateDesignation\UpdateDesignationHandler;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 plan step 13 - UpdateDesignation (AC-33 to AC-35)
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
function updateDesignation(string $id, array $fields, string $actor): void
{
    app(UpdateDesignationHandler::class)->handle(new UpdateDesignation($id, $fields, $actor));
}

function designationManager(): string
{
    return HrSeed::actor('updater-'.uniqid(), HrPermissions::DESIGNATIONS_MANAGE);
}

it('stores a new name, level and department with one audit row showing before and after (AC-35)', function () {
    $actor = designationManager();
    $department = HrSeed::department('D1');
    $id = HrSeed::designation('G1');

    updateDesignation($id, ['name' => ' Senior ', 'level' => 7, 'department_id' => $department], $actor);

    $audit = HrSeed::onlyAuditRow();

    expect(HrSeed::row('designations', $id))->toMatchArray(['name' => 'Senior', 'level' => 7, 'department_id' => $department])
        ->and(HrSeed::row('designations', $id)['updated_at'])->not->toBe(HrSeed::NOW)
        ->and($audit['action'])->toBe('designation_updated')
        ->and($audit['before']['level'])->toBe(1)
        ->and($audit['after']['level'])->toBe(7)
        ->and($audit['changed_fields'])->toContain('name', 'level', 'department_id');
});

it('refuses the fields with their own operation whole, and stores nothing (AC-35)', function (string $field, mixed $value) {
    $actor = designationManager();
    $id = HrSeed::designation('G1');
    $before = HrSeed::snapshot('designations');

    HrRefusals::expect(HrRefusal::NotUpdatableHere, fn () => updateDesignation($id, ['name' => 'Fine', $field => $value], $actor));

    expect(HrSeed::snapshot('designations'))->toBe($before)
        ->and(HrSeed::audit())->toBe([]);
})->with([
    'code' => ['code', 'NEW'],
    'is_active' => ['is_active', false],
    'id' => ['id', 'X'],
    'deleted_at' => ['deleted_at', '2026-01-01'],
]);

it('refuses a bad level and an unknown field as validation (AC-32, AC-35)', function (array $fields) {
    $actor = designationManager();
    $id = HrSeed::designation('G1');

    HrRefusals::expect(HrRefusal::Validation, fn () => updateDesignation($id, $fields, $actor));
})->with([
    'level 256' => [['level' => 256]],
    'level -1' => [['level' => -1]],
    'level string' => [['level' => '5']],
    'unknown' => [['colour' => 'red']],
]);

it('treats a request that changes nothing as success with no audit row and no new updated_at (AC-35)', function () {
    $actor = designationManager();
    $department = HrSeed::department('D1');
    $id = HrSeed::designation('G1', ['department_id' => $department, 'level' => 4]);
    $before = HrSeed::row('designations', $id);

    updateDesignation($id, [], $actor);
    updateDesignation($id, ['name' => 'Designation G1', 'level' => 4, 'department_id' => $department], $actor);

    expect(HrSeed::row('designations', $id))->toBe($before)
        ->and(HrSeed::audit())->toBe([]);
});

it('re-runs the name rule on a rename and on a move into another department group (AC-33)', function () {
    $actor = designationManager();
    $d1 = HrSeed::department('D1');
    $d2 = HrSeed::department('D2');
    $first = HrSeed::designation('G1', ['name' => 'Cashier', 'department_id' => $d1]);
    HrSeed::designation('G2', ['name' => 'Waiter', 'department_id' => $d1]);
    HrSeed::designation('G3', ['name' => 'Cashier', 'department_id' => $d2]);

    HrRefusals::expect(HrRefusal::NameInUse, fn () => updateDesignation($first, ['name' => ' waiter'], $actor));
    // Moving into d2 puts the same name beside G3.
    HrRefusals::expect(HrRefusal::NameInUse, fn () => updateDesignation($first, ['department_id' => $d2], $actor));
    // Re-casing its own name is fine.
    updateDesignation($first, ['name' => 'CASHIER'], $actor);

    expect(HrSeed::row('designations', $first)['name'])->toBe('CASHIER');
});

it('checks a changed department like a create, and accepts null (AC-34)', function () {
    $actor = designationManager();
    $id = HrSeed::designation('G1');
    $inactive = HrSeed::department('INACT', ['is_active' => false]);
    $deleted = HrSeed::department('DEL', ['deleted_at' => HrSeed::NOW]);

    HrRefusals::expect(HrRefusal::ReferenceNotFound, fn () => updateDesignation($id, ['department_id' => $deleted], $actor));
    HrRefusals::expect(HrRefusal::ReferenceNotFound, fn () => updateDesignation($id, ['department_id' => strtoupper((string) Str::ulid())], $actor));
    HrRefusals::expect(HrRefusal::ReferenceInactive, fn () => updateDesignation($id, ['department_id' => $inactive], $actor));

    HrSeed::connection()->table('departments')->where('id', $inactive)->update(['is_active' => true]);
    updateDesignation($id, ['department_id' => $inactive], $actor);
    updateDesignation($id, ['department_id' => null], $actor);

    expect(HrSeed::row('designations', $id)['department_id'])->toBeNull();
});

it('does not refuse a held inactive department on an unrelated rename (only a changed field is checked)', function () {
    $actor = designationManager();
    $id = HrSeed::designation('G1', ['department_id' => HrSeed::department('D1', ['is_active' => false])]);

    updateDesignation($id, ['name' => 'Renamed'], $actor);

    expect(HrSeed::row('designations', $id)['name'])->toBe('Renamed');
});

it('finds nothing for an unknown or soft-deleted designation and refuses a malformed id (AC-35)', function () {
    $actor = designationManager();
    $deleted = HrSeed::designation('G1', ['deleted_at' => HrSeed::NOW]);

    HrRefusals::expect(HrRefusal::NotFound, fn () => updateDesignation($deleted, ['name' => 'x'], $actor));
    HrRefusals::expect(HrRefusal::NotFound, fn () => updateDesignation(strtoupper((string) Str::ulid()), ['name' => 'x'], $actor));
    HrRefusals::expect(HrRefusal::Validation, fn () => updateDesignation('nope', ['name' => 'x'], $actor));
});
