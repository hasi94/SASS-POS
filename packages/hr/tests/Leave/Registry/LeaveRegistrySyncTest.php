<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Leave\Registry;

use Flexipos\Access\Features\SyncPermissionRegistry\SyncPermissionRegistry;
use Flexipos\Access\Features\SyncPermissionRegistry\SyncPermissionRegistryHandler;
use Flexipos\Access\Features\SyncPermissionRegistry\SyncPermissionRegistryResult;
use Flexipos\Access\Support\SystemRole;
use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Access\DeclaresPermissions;
use Flexipos\Contracts\Access\PermissionDeclaration;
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
| T-044 plan step 3 - AC-9, the six leave keys and the registry sync
|--------------------------------------------------------------------------
|
| The six keys with their attributes (exactly three branch-scoped), the owner
| holding them by data, the holders of owner bumped in the sync's own
| transaction, a second sync changing nothing, and a custom-role holder left
| alone. The `AttendanceRegistrySyncTest` shape, over the leave six. The
| declared set is read from the provider's own `permissionDeclarations()`, not
| restated.
|
| "A tenant provisioned before T-044" is reproduced by removing the six rows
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

function leaveSync(): SyncPermissionRegistryResult
{
    /** @var SyncPermissionRegistryHandler $handler */
    $handler = app(SyncPermissionRegistryHandler::class);

    return $handler->handle(new SyncPermissionRegistry);
}

function leaveOwnerRoleId(): string
{
    return (string) HrSeed::connection()->table('roles')->where('key', SystemRole::OWNER_KEY)->value('id');
}

function leaveVersion(string $employeeId): int
{
    return (int) HrSeed::connection()->table('employees')->where('id', $employeeId)->value('perm_version');
}

/**
 * The leave declarations as the provider declares them, in its order.
 *
 * @return list<PermissionDeclaration>
 */
function leaveProviderDeclarations(): array
{
    /** @var HrServiceProvider $provider */
    $provider = app()->getProvider(HrServiceProvider::class);

    return array_values(array_filter(
        $provider->permissionDeclarations(),
        static fn (PermissionDeclaration $declaration): bool => str_starts_with($declaration->key, 'hr.leave.')
    ));
}

it('declares the six keys, in module hr, group leave, with a description, and exactly three branch-scoped (AC-9)', function () {
    $declarations = LeavePermissions::declarations();

    expect(array_map(static fn ($d): string => $d->key, $declarations))->toBe([
        'hr.leave.view',
        'hr.leave.manage_types',
        'hr.leave.manage_balances',
        'hr.leave.request',
        'hr.leave.request_others',
        'hr.leave.approve',
    ])->and(LeavePermissions::KEYS)->toBe(array_map(static fn ($d): string => $d->key, $declarations));

    $scoped = [];

    foreach ($declarations as $declaration) {
        expect($declaration->module)->toBe('hr')
            ->and($declaration->group)->toBe('leave')
            ->and($declaration->description)->not->toBe('');

        if ($declaration->isBranchScoped) {
            $scoped[] = $declaration->key;
        }
    }

    // The three acts are asked at a branch; reads, types and balances are company-wide (D-17).
    expect($scoped)->toBe([
        'hr.leave.request',
        'hr.leave.request_others',
        'hr.leave.approve',
    ])->and($scoped)->toBe(LeavePermissions::BRANCH_SCOPED);
});

it('reads the declared set from the provider, in order, after T-038 and attendance, sharing no key with either (AC-9)', function () {
    /** @var HrServiceProvider $provider */
    $provider = app()->getProvider(HrServiceProvider::class);

    expect($provider)->toBeInstanceOf(DeclaresPermissions::class)
        ->and(array_map(static fn ($d): string => $d->key, $provider->permissionDeclarations()))
        ->toBe([...HrPermissions::KEYS, ...AttendancePermissions::KEYS, ...LeavePermissions::KEYS])
        ->and(array_map(static fn ($d): string => $d->key, leaveProviderDeclarations()))->toBe(LeavePermissions::KEYS)
        ->and(array_intersect(LeavePermissions::KEYS, [...HrPermissions::KEYS, ...AttendancePermissions::KEYS]))->toBe([])
        ->and($provider->permissionDeclarations())->toHaveCount(26);
});

it('is found by the registry sweep and writes the six rows with their attributes (AC-9)', function () {
    leaveSync();

    $rows = HrSeed::connection()->table('permissions')->whereIn('key', LeavePermissions::KEYS)->orderBy('key')->get();

    expect($rows)->toHaveCount(6);

    foreach (leaveProviderDeclarations() as $declaration) {
        $row = $rows->firstWhere('key', $declaration->key);

        expect($row)->not->toBeNull()
            ->and($row->module)->toBe('hr')
            ->and($row->group)->toBe('leave')
            ->and($row->description)->toBe($declaration->description)
            ->and((bool) $row->is_branch_scoped)->toBe($declaration->isBranchScoped);
    }

    // The module now holds twenty-six keys in the registry.
    expect(HrSeed::connection()->table('permissions')->where('module', 'hr')->count())->toBe(26);
});

it('gives the owner the six keys by data and bumps the holders of owner, and only them (AC-9)', function () {
    leaveSync();

    $db = HrSeed::connection();
    $owner = leaveOwnerRoleId();

    // A tenant provisioned before T-044: no leave key rows, no grants of them.
    $db->table('role_permissions')->whereIn('permission_key', LeavePermissions::KEYS)->delete();
    $db->table('permissions')->whereIn('key', LeavePermissions::KEYS)->delete();

    $holder = AccessSeed::employee('owner-holder');
    AccessSeed::assign($holder, $owner);

    $custom = AccessSeed::employee('custom-holder');
    AccessSeed::assign($custom, AccessSeed::role('custom', []));

    $roleless = AccessSeed::employee('roleless');

    $result = leaveSync();

    $held = $db->table('role_permissions')->where('role_id', $owner)->whereIn('permission_key', LeavePermissions::KEYS)->pluck('permission_key')->all();
    sort($held);
    $expected = LeavePermissions::KEYS;
    sort($expected);

    expect($held)->toBe($expected)
        ->and(array_values(array_intersect($result->ownerGranted, LeavePermissions::KEYS)))->toHaveCount(6)
        ->and(leaveVersion($holder))->toBe(2)
        // The negative half: what makes the bump attributable to owning the role.
        ->and(leaveVersion($custom))->toBe(1)
        ->and(leaveVersion($roleless))->toBe(1);

    // A second sync changes nothing.
    $again = leaveSync();

    expect($again->changedNothing())->toBeTrue()
        ->and(leaveVersion($holder))->toBe(2)
        ->and(leaveVersion($custom))->toBe(1);
});

it('never flips the scope of a stored key, so a scoped act cannot silently become company-wide', function () {
    leaveSync();

    HrSeed::connection()->table('permissions')->where('key', 'hr.leave.approve')->update(['is_branch_scoped' => false]);

    $result = leaveSync();

    expect($result->refused)->toContain('hr.leave.approve')
        ->and((bool) HrSeed::connection()->table('permissions')->where('key', 'hr.leave.approve')->value('is_branch_scoped'))->toBeFalse();
});

it('declares its audit actions in the same module as the earlier HR actions, none duplicated (AC-63)', function () {
    /** @var HrServiceProvider $provider */
    $provider = app()->getProvider(HrServiceProvider::class);
    $declared = $provider->auditActions();

    expect(array_keys($declared))->toBe(['hr'])
        ->and(LeaveAuditActions::MODULE)->toBe(HrAuditActions::MODULE)
        ->and(array_values(array_unique($declared['hr'])))->toBe($declared['hr']);

    // Every leave action is in the module's list; the list grows with each slice (twelve when the last one lands).
    expect(array_values(array_diff(LeaveAuditActions::ALL, $declared['hr'])))->toBe([]);
});
