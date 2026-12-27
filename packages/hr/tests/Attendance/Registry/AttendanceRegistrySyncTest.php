<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Registry;

use Flexipos\Access\Features\SyncPermissionRegistry\SyncPermissionRegistry;
use Flexipos\Access\Features\SyncPermissionRegistry\SyncPermissionRegistryHandler;
use Flexipos\Access\Features\SyncPermissionRegistry\SyncPermissionRegistryResult;
use Flexipos\Access\Support\SystemRole;
use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Access\DeclaresPermissions;
use Flexipos\Hr\Attendance\Registry\AttendanceAuditActions;
use Flexipos\Hr\Attendance\Registry\AttendancePermissions;
use Flexipos\Hr\HrServiceProvider;
use Flexipos\Hr\Leave\Registry\LeaveAuditActions;
use Flexipos\Hr\Leave\Registry\LeavePermissions;
use Flexipos\Hr\Registry\HrAuditActions;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Tests\Support\HrSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 5 - AC-9, the ten attendance keys and the registry sync
|--------------------------------------------------------------------------
|
| The ten keys with their attributes (exactly five branch-scoped), the owner
| holding them by data, the holders of owner bumped in the sync's own
| transaction, a second sync changing nothing, and a custom-role holder left
| alone. The `HrRegistrySyncTest` shape, over the attendance ten.
|
| "A tenant provisioned before T-041" is reproduced by removing the ten rows
| (and their owner grants) and syncing again.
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

function attSync(): SyncPermissionRegistryResult
{
    /** @var SyncPermissionRegistryHandler $handler */
    $handler = app(SyncPermissionRegistryHandler::class);

    return $handler->handle(new SyncPermissionRegistry);
}

function attOwnerRoleId(): string
{
    return (string) HrSeed::connection()->table('roles')->where('key', SystemRole::OWNER_KEY)->value('id');
}

function attVersion(string $employeeId): int
{
    return (int) HrSeed::connection()->table('employees')->where('id', $employeeId)->value('perm_version');
}

it('declares the ten keys, in module hr, with a group, a description, and exactly five branch-scoped (AC-9)', function () {
    $declarations = AttendancePermissions::declarations();

    expect(array_map(static fn ($d): string => $d->key, $declarations))->toBe([
        'hr.shifts.view',
        'hr.shifts.manage',
        'hr.shifts.assign',
        'hr.attendance.view',
        'hr.attendance.recalculate',
        'hr.attendance.clock',
        'hr.attendance.clock_others',
        'hr.attendance.request_corrections',
        'hr.attendance.approve_corrections',
        'hr.attendance.approve_overtime',
    ])->and(AttendancePermissions::KEYS)->toBe(array_map(static fn ($d): string => $d->key, $declarations));

    $scoped = [];

    foreach ($declarations as $declaration) {
        expect($declaration->module)->toBe('hr')
            ->and($declaration->description)->not->toBe('')
            ->and($declaration->group)->toBe(str_starts_with($declaration->key, 'hr.shifts.') ? 'shifts' : 'attendance');

        if ($declaration->isBranchScoped) {
            $scoped[] = $declaration->key;
        }
    }

    // The five acts are asked at a branch; reads and definitions are company-wide (D-5).
    expect($scoped)->toBe([
        'hr.attendance.clock',
        'hr.attendance.clock_others',
        'hr.attendance.request_corrections',
        'hr.attendance.approve_corrections',
        'hr.attendance.approve_overtime',
    ])->and($scoped)->toBe(AttendancePermissions::BRANCH_SCOPED);
});

it('shares no key with T-038\'s ten, and the provider declares the twenty-six in order (AC-9)', function () {
    expect(array_intersect(HrPermissions::KEYS, AttendancePermissions::KEYS))->toBe([]);

    /** @var HrServiceProvider $provider */
    $provider = app()->getProvider(HrServiceProvider::class);

    expect($provider)->toBeInstanceOf(DeclaresPermissions::class)
        ->and(array_map(static fn ($d): string => $d->key, $provider->permissionDeclarations()))
        ->toBe([...HrPermissions::KEYS, ...AttendancePermissions::KEYS, ...LeavePermissions::KEYS]);
});

it('is found by the registry sweep and writes the ten rows with their attributes (AC-9)', function () {
    attSync();

    $rows = HrSeed::connection()->table('permissions')->whereIn('key', AttendancePermissions::KEYS)->orderBy('key')->get();

    expect($rows)->toHaveCount(10);

    foreach (AttendancePermissions::declarations() as $declaration) {
        $row = $rows->firstWhere('key', $declaration->key);

        expect($row)->not->toBeNull()
            ->and($row->module)->toBe('hr')
            ->and($row->group)->toBe($declaration->group)
            ->and($row->description)->toBe($declaration->description)
            ->and((bool) $row->is_branch_scoped)->toBe($declaration->isBranchScoped);
    }

    // The module now holds twenty-six keys in the registry (T-044 step 3 added leave's six to the twenty).
    expect(HrSeed::connection()->table('permissions')->where('module', 'hr')->count())->toBe(26);
});

it('gives the owner the ten keys by data and bumps the holders of owner, and only them (AC-9)', function () {
    attSync();

    $db = HrSeed::connection();
    $owner = attOwnerRoleId();

    // A tenant provisioned before T-041: no attendance key rows, no grants of them.
    $db->table('role_permissions')->whereIn('permission_key', AttendancePermissions::KEYS)->delete();
    $db->table('permissions')->whereIn('key', AttendancePermissions::KEYS)->delete();

    $holder = AccessSeed::employee('owner-holder');
    AccessSeed::assign($holder, $owner);

    $custom = AccessSeed::employee('custom-holder');
    AccessSeed::assign($custom, AccessSeed::role('custom', []));

    $roleless = AccessSeed::employee('roleless');

    $result = attSync();

    $held = $db->table('role_permissions')->where('role_id', $owner)->whereIn('permission_key', AttendancePermissions::KEYS)->pluck('permission_key')->all();
    sort($held);
    $expected = AttendancePermissions::KEYS;
    sort($expected);

    expect($held)->toBe($expected)
        ->and(array_values(array_intersect($result->ownerGranted, AttendancePermissions::KEYS)))->toHaveCount(10)
        ->and(attVersion($holder))->toBe(2)
        // The negative half: what makes the bump attributable to owning the role.
        ->and(attVersion($custom))->toBe(1)
        ->and(attVersion($roleless))->toBe(1);

    // A second sync changes nothing.
    $again = attSync();

    expect($again->changedNothing())->toBeTrue()
        ->and(attVersion($holder))->toBe(2)
        ->and(attVersion($custom))->toBe(1);
});

it('never flips the scope of a stored key, so a scoped act cannot silently become company-wide', function () {
    attSync();

    HrSeed::connection()->table('permissions')->where('key', 'hr.attendance.clock')->update(['is_branch_scoped' => false]);

    $result = attSync();

    expect($result->refused)->toContain('hr.attendance.clock')
        ->and((bool) HrSeed::connection()->table('permissions')->where('key', 'hr.attendance.clock')->value('is_branch_scoped'))->toBeFalse();
});

it('declares its audit actions in the same module as T-038\'s, none duplicated (AC-72)', function () {
    /** @var HrServiceProvider $provider */
    $provider = app()->getProvider(HrServiceProvider::class);
    $declared = $provider->auditActions();

    expect(array_keys($declared))->toBe(['hr'])
        ->and(AttendanceAuditActions::MODULE)->toBe(HrAuditActions::MODULE)
        ->and($declared['hr'])->toBe([...HrAuditActions::ALL, ...AttendanceAuditActions::ALL, ...LeaveAuditActions::ALL])
        ->and(array_values(array_unique($declared['hr'])))->toBe($declared['hr']);
});
