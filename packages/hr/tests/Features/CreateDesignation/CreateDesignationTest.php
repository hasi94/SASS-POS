<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Features\CreateDesignation;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Designations\DesignationRows;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Features\CreateDesignation\CreateDesignation;
use Flexipos\Hr\Features\CreateDesignation\CreateDesignationHandler;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 plan step 13 - CreateDesignation (AC-31 to AC-34)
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
function createDesignation(array $fields): string
{
    return app(CreateDesignationHandler::class)->handle(
        new CreateDesignation($fields, HrSeed::actor('creator-'.uniqid(), HrPermissions::DESIGNATIONS_MANAGE)),
    )->designationId;
}

it('creates an active designation and writes one audit row (AC-31)', function () {
    $department = HrSeed::department('D1');

    $id = createDesignation(['code' => 'mgr', 'name' => ' Manager ', 'level' => 3, 'department_id' => $department]);

    $audit = HrSeed::onlyAuditRow();

    expect(HrSeed::row('designations', $id))->toMatchArray([
        'code' => 'MGR', 'name' => 'Manager', 'level' => 3, 'department_id' => $department, 'is_active' => 1, 'deleted_at' => null,
    ])
        ->and($audit['module'])->toBe('hr')
        ->and($audit['action'])->toBe('designation_created')
        ->and($audit['subject_type'])->toBe('designation')
        ->and($audit['subject_id'])->toBe($id)
        ->and($audit['before'])->toBeNull()
        ->and($audit['after']['level'])->toBe(3);
});

it('has its own code namespace: the code of a department is accepted (AC-31)', function () {
    HrSeed::department('SHARED');

    $id = createDesignation(['code' => 'shared', 'name' => 'Clerk', 'level' => 1]);

    expect(HrSeed::row('designations', $id)['code'])->toBe('SHARED');
});

it('applies the D-41 code rule and refuses invalid input, writing nothing (AC-31, AC-32)', function (array $fields) {
    HrRefusals::expect(HrRefusal::Validation, fn () => createDesignation($fields));

    expect(HrSeed::snapshot('designations'))->toBe([])
        ->and(HrSeed::audit())->toBe([]);
})->with([
    'missing code' => [['name' => 'A', 'level' => 1]],
    'blank name' => [['code' => 'A', 'name' => ' ', 'level' => 1]],
    '151-char name' => [['code' => 'A', 'name' => str_repeat('n', 151), 'level' => 1]],
    'missing level' => [['code' => 'A', 'name' => 'A']],
    'level -1' => [['code' => 'A', 'name' => 'A', 'level' => -1]],
    'level 256' => [['code' => 'A', 'name' => 'A', 'level' => 256]],
    'level as a string' => [['code' => 'A', 'name' => 'A', 'level' => '5']],
    'level as a float' => [['code' => 'A', 'name' => 'A', 'level' => 5.0]],
    'unknown field' => [['code' => 'A', 'name' => 'A', 'level' => 1, 'colour' => 'red']],
    'is_active supplied' => [['code' => 'A', 'name' => 'A', 'level' => 1, 'is_active' => true]],
    'code with a space' => [['code' => 'FIN 01', 'name' => 'A', 'level' => 1]],
    'code starting with a dot' => [['code' => '.AB', 'name' => 'A', 'level' => 1]],
    'code with a newline' => [['code' => "AB\n", 'name' => 'A', 'level' => 1]],
    '21-char code' => [['code' => str_repeat('A', 21), 'name' => 'A', 'level' => 1]],
]);

it('accepts levels 0 and 255, a 150-character name and a 20-character code (the controls of AC-32)', function () {
    $zero = createDesignation(['code' => str_repeat('a', 20), 'name' => str_repeat('n', 150), 'level' => 0]);
    $top = createDesignation(['code' => 'TOP', 'name' => 'Top', 'level' => 255]);

    expect(HrSeed::row('designations', $zero)['level'])->toBe(0)
        ->and(HrSeed::row('designations', $top)['level'])->toBe(255);
});

it('refuses a code held by a live or a soft-deleted designation (AC-31)', function () {
    HrSeed::designation('LIVE1');
    HrSeed::designation('GONE1', ['deleted_at' => HrSeed::NOW]);

    HrRefusals::expect(HrRefusal::CodeInUse, fn () => createDesignation(['code' => 'live1', 'name' => 'x', 'level' => 1]));
    HrRefusals::expect(HrRefusal::CodeInUse, fn () => createDesignation(['code' => 'GONE1', 'name' => 'x', 'level' => 1]));

    createDesignation(['code' => 'FRESH', 'name' => 'x', 'level' => 1]);

    expect(HrSeed::snapshot('designations'))->toHaveCount(3);
});

it('maps the unique index to code_in_use when a racing pre-check sees nothing (the backstop)', function () {
    HrSeed::designation('RACE1');

    app()->bind(DesignationRows::class, fn () => new class(app(TenantConnection::class)) extends DesignationRows
    {
        public function byCodeSharedLock(string $code): ?object
        {
            return null;
        }
    });

    HrRefusals::expect(HrRefusal::CodeInUse, fn () => createDesignation(['code' => 'race1', 'name' => 'x', 'level' => 1]));

    expect(HrSeed::snapshot('designations'))->toHaveCount(1)
        ->and(HrSeed::audit())->toBe([]);
});

it('keeps names unique per department group, null being a group of its own (AC-33)', function () {
    $d1 = HrSeed::department('D1');
    $d2 = HrSeed::department('D2');
    HrSeed::designation('A', ['name' => 'Cashier', 'department_id' => $d1]);
    HrSeed::designation('B', ['name' => 'Waiter']);
    HrSeed::designation('C', ['name' => 'Chef', 'department_id' => $d1, 'deleted_at' => HrSeed::NOW]);

    HrRefusals::expect(HrRefusal::NameInUse, fn () => createDesignation(['code' => 'N1', 'name' => ' cashier ', 'level' => 1, 'department_id' => $d1]));
    HrRefusals::expect(HrRefusal::NameInUse, fn () => createDesignation(['code' => 'N2', 'name' => 'WAITER', 'level' => 1]));

    // Another group, the null group against a department group, and a soft-deleted name are free.
    createDesignation(['code' => 'N3', 'name' => 'Cashier', 'level' => 1, 'department_id' => $d2]);
    createDesignation(['code' => 'N4', 'name' => 'Cashier', 'level' => 1]);
    createDesignation(['code' => 'N5', 'name' => 'Chef', 'level' => 1, 'department_id' => $d1]);

    expect(HrSeed::snapshot('designations'))->toHaveCount(6);
});

it('requires a live, active department, and succeeds once it is reactivated (AC-34)', function () {
    $inactive = HrSeed::department('INACT', ['is_active' => false]);
    $deleted = HrSeed::department('DEL', ['deleted_at' => HrSeed::NOW]);

    HrRefusals::expect(HrRefusal::ReferenceNotFound, fn () => createDesignation(['code' => 'R1', 'name' => 'a', 'level' => 1, 'department_id' => strtoupper((string) Str::ulid())]));
    HrRefusals::expect(HrRefusal::ReferenceNotFound, fn () => createDesignation(['code' => 'R2', 'name' => 'b', 'level' => 1, 'department_id' => $deleted]));
    HrRefusals::expect(HrRefusal::ReferenceInactive, fn () => createDesignation(['code' => 'R3', 'name' => 'c', 'level' => 1, 'department_id' => $inactive]));

    HrSeed::connection()->table('departments')->where('id', $inactive)->update(['is_active' => true]);

    $id = createDesignation(['code' => 'R3', 'name' => 'c', 'level' => 1, 'department_id' => $inactive]);

    expect(HrSeed::row('designations', $id)['department_id'])->toBe($inactive);
});
