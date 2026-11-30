<?php

declare(strict_types=1);

use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Organization\SettingsRegistrySync;
use Flexipos\Hr\Leave\Settings\LeaveSettings;
use Flexipos\Organization\Exceptions\OrganizationRefused;
use Flexipos\Organization\Features\SetSetting\SetSetting;
use Flexipos\Organization\Features\SetSetting\SetSettingHandler;

/*
|--------------------------------------------------------------------------
| T-044 step 3 - the write half of AC-12
|--------------------------------------------------------------------------
|
| After the registry sync, organization's existing `SetSetting` (no new
| validation code) accepts 0 and 366 for `hr.leave.max_backdate_days` and
| refuses -1, 367, the string "7", 7.5 and `true`. HR declares the range once;
| the write path enforces it. This file lives in the host because it joins two
| packages (HR's declaration and organization's write path) that may not import
| each other. The `HrAttendanceSettingsWriteTest` shape.
|
| Each refusal is asked with the whole `settings` table snapshotted before and
| compared after, so "refused" is a statement about rows.
*/

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');
    expect(app(SettingsRegistrySync::class)->sync())->toBe([]);
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

function leaveWriteSetting(string $key, mixed $value, string $actor): void
{
    app(SetSettingHandler::class)->handle(new SetSetting(
        ['key' => $key, 'scope_type' => 'company', 'scope_id' => null, 'value' => $value],
        $actor,
    ));
}

function leaveSettingsSnapshot(): string
{
    return (string) json_encode(AccessSeed::connection()->table('settings')->orderBy('id')->get()->all());
}

it('accepts 0 and 366 and refuses one beyond each end (AC-12)', function () {
    $actor = AccessSeed::employee('settings-actor');
    $key = LeaveSettings::MAX_BACKDATE_DAYS;
    $checked = [];

    foreach ([[-1, false], [0, true], [366, true], [367, false]] as [$value, $accepted]) {
        $before = leaveSettingsSnapshot();

        try {
            leaveWriteSetting($key, $value, $actor);
            $outcome = 'accepted';
        } catch (OrganizationRefused) {
            $outcome = 'refused';
        }

        if (! $accepted) {
            expect(leaveSettingsSnapshot())->toBe($before);
        }

        $checked[$key.'='.$value] = $outcome;
    }

    expect($checked)->toBe([
        'hr.leave.max_backdate_days=-1' => 'refused',
        'hr.leave.max_backdate_days=0' => 'accepted',
        'hr.leave.max_backdate_days=366' => 'accepted',
        'hr.leave.max_backdate_days=367' => 'refused',
    ]);
});

it('refuses a wrong type: a string, a fraction and a boolean (AC-12)', function () {
    $actor = AccessSeed::employee('settings-actor');
    $before = leaveSettingsSnapshot();

    foreach ([[LeaveSettings::MAX_BACKDATE_DAYS, '7'], [LeaveSettings::MAX_BACKDATE_DAYS, 7.5], [LeaveSettings::MAX_BACKDATE_DAYS, true]] as [$key, $value]) {
        expect(fn () => leaveWriteSetting($key, $value, $actor))->toThrow(OrganizationRefused::class);
    }

    expect(leaveSettingsSnapshot())->toBe($before);

    // Control: an integer inside the range is accepted at the same scope, and replaced in place by a second write.
    leaveWriteSetting(LeaveSettings::MAX_BACKDATE_DAYS, 7, $actor);
    leaveWriteSetting(LeaveSettings::MAX_BACKDATE_DAYS, 14, $actor);

    expect(AccessSeed::connection()->table('settings')->count())->toBe(1);
});

it('refuses a key HR never declared, so the declarations are the whole vocabulary (AC-12)', function () {
    $actor = AccessSeed::employee('settings-actor');

    expect(fn () => leaveWriteSetting('hr.leave.not_declared', 1, $actor))->toThrow(OrganizationRefused::class);
});
