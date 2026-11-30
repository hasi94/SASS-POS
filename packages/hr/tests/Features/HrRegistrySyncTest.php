<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Features;

use Flexipos\Access\Features\SyncPermissionRegistry\SyncPermissionRegistry;
use Flexipos\Access\Features\SyncPermissionRegistry\SyncPermissionRegistryHandler;
use Flexipos\Access\Features\SyncPermissionRegistry\SyncPermissionRegistryResult;
use Flexipos\Access\Support\SystemRole;
use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Audit\DeclaresAuditActions;
use Flexipos\Hr\Attendance\Registry\AttendanceAuditActions;
use Flexipos\Hr\HrServiceProvider;
use Flexipos\Hr\Leave\Registry\LeaveAuditActions;
use Flexipos\Hr\Registry\HrAuditActions;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Tests\Support\HrSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 plan step 9 - AC-11 and AC-12, the registry sync
|--------------------------------------------------------------------------
|
| The ten keys with their attributes, the owner holding them by data, the
| holders of owner bumped in the sync's own transaction, a second sync
| changing nothing, and a custom-role holder left alone.
|
| The fixture tenant is built from the shipped tree, and every key is
| already declared in this process, so "a tenant provisioned before T-038"
| is reproduced by removing the ten rows (and their owner grants) and
| syncing again.
*/

uses(TestCase::class);

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

function hrSync(): SyncPermissionRegistryResult
{
    /** @var SyncPermissionRegistryHandler $handler */
    $handler = app(SyncPermissionRegistryHandler::class);

    return $handler->handle(new SyncPermissionRegistry);
}

function hrOwnerRoleId(): string
{
    return (string) HrSeed::connection()->table('roles')->where('key', SystemRole::OWNER_KEY)->value('id');
}

function hrVersion(string $employeeId): int
{
    return (int) HrSeed::connection()->table('employees')->where('id', $employeeId)->value('perm_version');
}

it('declares the ten keys, company-wide, in module hr, with a group and a description (AC-11)', function () {
    $declarations = HrPermissions::declarations();

    expect(array_map(static fn ($d): string => $d->key, $declarations))->toBe([
        'hr.employees.view',
        'hr.employees.view_sensitive',
        'hr.employees.manage',
        'hr.departments.view',
        'hr.departments.manage',
        'hr.designations.view',
        'hr.designations.manage',
        'hr.documents.view',
        'hr.documents.view_confidential',
        'hr.documents.manage',
    ])->and(HrPermissions::KEYS)->toBe(array_map(static fn ($d): string => $d->key, $declarations));

    foreach ($declarations as $declaration) {
        expect($declaration->module)->toBe('hr')
            ->and($declaration->group)->not->toBe('')
            ->and($declaration->description)->not->toBe('')
            ->and($declaration->isBranchScoped)->toBeFalse();
    }
});

it('is found by the registry sweep and writes the ten rows with their attributes (AC-11)', function () {
    hrSync();

    $rows = HrSeed::connection()->table('permissions')->where('module', 'hr')->orderBy('key')->get();

    // T-041 step 5: attendance adds ten keys to the module (10 becomes 20).
    // T-044 step 3: leave adds six (20 becomes 26).
    expect($rows)->toHaveCount(26);

    foreach (HrPermissions::declarations() as $declaration) {
        $row = $rows->firstWhere('key', $declaration->key);

        expect($row)->not->toBeNull()
            ->and($row->group)->toBe($declaration->group)
            ->and($row->description)->toBe($declaration->description)
            ->and((bool) $row->is_branch_scoped)->toBeFalse();
    }
});

it('gives the owner the ten keys by data and bumps the holders of owner, and only them (AC-12)', function () {
    hrSync();

    $db = HrSeed::connection();
    $owner = hrOwnerRoleId();

    // A tenant provisioned before T-038: no HR key rows, no HR grants.
    $db->table('role_permissions')->whereIn('permission_key', HrPermissions::KEYS)->delete();
    $db->table('permissions')->whereIn('key', HrPermissions::KEYS)->delete();

    $holder = AccessSeed::employee('owner-holder');
    AccessSeed::assign($holder, $owner);

    $custom = AccessSeed::employee('custom-holder');
    AccessSeed::assign($custom, AccessSeed::role('custom', []));

    $roleless = AccessSeed::employee('roleless');

    $result = hrSync();

    $held = $db->table('role_permissions')->where('role_id', $owner)->whereIn('permission_key', HrPermissions::KEYS)->pluck('permission_key')->all();
    sort($held);
    $expected = HrPermissions::KEYS;
    sort($expected);

    expect($held)->toBe($expected)
        ->and(array_values(array_intersect($result->ownerGranted, HrPermissions::KEYS)))->toHaveCount(10)
        ->and(hrVersion($holder))->toBe(2)
        // The negative half: what makes the bump attributable to owning the role.
        ->and(hrVersion($custom))->toBe(1)
        ->and(hrVersion($roleless))->toBe(1);

    // A second sync changes nothing.
    $again = hrSync();

    expect($again->changedNothing())->toBeTrue()
        ->and(hrVersion($holder))->toBe(2)
        ->and(hrVersion($custom))->toBe(1);
});

it('declares its audit actions to the catalogue through the provider (AC-9)', function () {
    /** @var HrServiceProvider $provider */
    $provider = app()->getProvider(HrServiceProvider::class);

    expect($provider)->toBeInstanceOf(DeclaresAuditActions::class);
    // T-041 step 5: attendance's actions follow T-038's eighteen, in the same module.
    // T-044 step 3: leave's actions follow attendance's, in the same module.
    expect($provider->auditActions())->toBe(['hr' => [...HrAuditActions::ALL, ...AttendanceAuditActions::ALL, ...LeaveAuditActions::ALL]]);
    // Grows with each slice: the plan's full set of eighteen is complete
    // when the document slices land. 11 in chunk C, 14 with the profiles,
    // 18 with the documents.
    expect(HrAuditActions::ALL)->toHaveCount(18);
});
