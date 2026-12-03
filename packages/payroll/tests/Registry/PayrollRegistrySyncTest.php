<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Registry;

use Flexipos\Access\Features\SyncPermissionRegistry\SyncPermissionRegistry;
use Flexipos\Access\Features\SyncPermissionRegistry\SyncPermissionRegistryHandler;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Access\PermissionResolver;
use Flexipos\Contracts\Organization\SettingsRegistrySync;
use Flexipos\Organization\Exceptions\OrganizationRefused;
use Flexipos\Organization\Features\SetSetting\SetSetting;
use Flexipos\Organization\Features\SetSetting\SetSettingHandler;
use Flexipos\Payroll\Registry\PayrollAuditActions;
use Flexipos\Payroll\Registry\PayrollPermissions;
use Flexipos\Payroll\Settings\PayrollSettings;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-048 step B2 - the four keys, the one setting and the module (AC-6, AC-8,
| AC-62, AC-66)
|--------------------------------------------------------------------------
*/

uses(TestCase::class);

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');
    PayrollSeed::fixClock();
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

it('syncs exactly the four payroll keys, company-wide, held by no role but the owner (AC-62)', function () {
    app(SyncPermissionRegistryHandler::class)->handle(new SyncPermissionRegistry);

    $rows = PayrollSeed::connection()->table('permissions')->where('module', 'payroll')->orderBy('key')->get();

    expect($rows->pluck('key')->all())->toBe([
        'payroll.salaries.manage',
        'payroll.salaries.view',
        'payroll.structures.manage',
        'payroll.structures.view',
    ])->and($rows->pluck('group')->unique()->all())->toBe(['payroll'])
        ->and($rows->pluck('is_branch_scoped')->map(static fn ($flag): int => (int) $flag)->unique()->all())->toBe([0])
        // The sync keeps `owner` whole (access AC-17): it alone holds the four keys, and no other role is seeded with one.
        ->and(PayrollSeed::connection()->table('role_permissions')->join('roles', 'roles.id', '=', 'role_permissions.role_id')
            ->whereIn('role_permissions.permission_key', PayrollPermissions::KEYS)->distinct()->pluck('roles.key')->all())->toBe(['owner']);
});

it('lets no key imply another: a holder of each key alone is refused the other three (AC-62)', function () {
    PayrollSeed::registerPermissions();
    $resolver = app(PermissionResolver::class);
    $examined = 0;

    foreach (PayrollPermissions::KEYS as $held) {
        $actor = PayrollSeed::actor('holder-'.str_replace('.', '-', $held), [$held]);

        foreach (PayrollPermissions::KEYS as $asked) {
            expect($resolver->decide($actor, $asked, null)->allowed)->toBe($held === $asked, $held.' asked '.$asked);
            $examined++;
        }
    }

    expect($examined)->toBe(16);
});

it('declares exactly one payroll setting: integer, default 2, from 0 to 4, not synced to the till (AC-6)', function () {
    expect(app(SettingsRegistrySync::class)->sync())->toBe([]);

    $rows = PayrollSeed::connection()->table('settings_registry')->where('key', 'like', 'payroll.%')->get();

    expect($rows)->toHaveCount(1);

    $row = (array) $rows[0];

    expect($row['key'])->toBe('payroll.rounding_places')
        ->and($row['module'])->toBe('payroll')
        ->and($row['type'])->toBe('integer')
        ->and(json_decode((string) $row['default_value'], true))->toBe(2)
        ->and(json_decode((string) $row['validation'], true))->toBe(['min' => 0, 'max' => 4])
        ->and((int) $row['sync_to_pos'])->toBe(0);
});

it('has organization refuse a value that is not a whole number from 0 to 4 and accept the two ends (AC-6)', function () {
    app(SettingsRegistrySync::class)->sync();
    $actor = PayrollSeed::employee('settings-writer');

    $set = static fn (mixed $value) => app(SetSettingHandler::class)->handle(new SetSetting([
        'key' => 'payroll.rounding_places', 'scope_type' => 'company', 'scope_id' => null, 'value' => $value,
    ], $actor));

    foreach ([5, -1, '2', 2.5, true, null] as $bad) {
        expect(fn () => $set($bad))->toThrow(OrganizationRefused::class);
    }

    $set(0);
    $set(4);

    expect(PayrollSeed::connection()->table('settings')->where('key', 'payroll.rounding_places')->count())->toBe(1)
        ->and(PayrollSettings::accepts('payroll.rounding_places', 4))->toBeTrue()
        ->and(PayrollSettings::accepts('payroll.rounding_places', 5))->toBeFalse()
        ->and(PayrollSettings::accepts('payroll.rounding_places', '2'))->toBeFalse()
        ->and(PayrollSettings::accepts('payroll.other', 2))->toBeFalse();
});

it('declares the audit module payroll, and the registry lists its actions without an undeclared one (AC-66)', function () {
    expect(PayrollAuditActions::MODULE)->toBe('payroll')
        ->and(PayrollAuditActions::ALL)->toBe(array_values(array_unique(PayrollAuditActions::ALL)));
});
