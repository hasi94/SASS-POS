<?php

declare(strict_types=1);

use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Organization\SettingsRegistrySync;
use Flexipos\Hr\Attendance\Settings\AttendanceSettings;
use Flexipos\Organization\Exceptions\OrganizationRefused;
use Flexipos\Organization\Features\SetSetting\SetSetting;
use Flexipos\Organization\Features\SetSetting\SetSettingHandler;

/*
|--------------------------------------------------------------------------
| T-041 step 5 - the write half of AC-12
|--------------------------------------------------------------------------
|
| After the registry sync, organization's existing `SetSetting` (no new
| validation code) refuses a value one beyond each end of each declared range
| and accepts each end. HR declares the ranges once; the write path enforces
| them. This file lives in the host because it joins two packages (HR's
| declarations and organization's write path) that may not import each other.
|
| Each case is asked with the whole `settings` table snapshotted before and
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

function attWriteSetting(string $key, mixed $value, string $actor): void
{
    app(SetSettingHandler::class)->handle(new SetSetting(
        ['key' => $key, 'scope_type' => 'company', 'scope_id' => null, 'value' => $value],
        $actor,
    ));
}

function attSettingsSnapshot(): string
{
    return (string) json_encode(AccessSeed::connection()->table('settings')->orderBy('id')->get()->all());
}

it('accepts each end of each numeric range and refuses one beyond it (AC-12)', function () {
    $actor = AccessSeed::employee('settings-actor');
    $checked = [];

    foreach (AttendanceSettings::declarations() as $declaration) {
        $rules = $declaration->validation;

        if (! isset($rules['min'], $rules['max'])) {
            continue;
        }

        // A number-typed key (the multiplier) has integer ends here, so one beyond is the integer next to it.
        foreach ([[$rules['min'] - 1, false], [$rules['min'], true], [$rules['max'], true], [$rules['max'] + 1, false]] as [$value, $accepted]) {
            $before = attSettingsSnapshot();

            if ($accepted) {
                attWriteSetting($declaration->key, $value, $actor);
                $outcome = 'accepted';
            } else {
                try {
                    attWriteSetting($declaration->key, $value, $actor);
                    $outcome = 'accepted';
                } catch (OrganizationRefused) {
                    $outcome = 'refused';
                }

                expect(attSettingsSnapshot())->toBe($before);
            }

            $checked[$declaration->key.'='.$value] = $outcome;

            expect([$declaration->key.'='.$value => $outcome])->toBe([$declaration->key.'='.$value => $accepted ? 'accepted' : 'refused']);
        }
    }

    // Seven numeric keys, four probes each: the loop looked at something.
    expect($checked)->toHaveCount(28);
});

it('refuses a wrong type and accepts only the two break policies (AC-12)', function () {
    $actor = AccessSeed::employee('settings-actor');
    $before = attSettingsSnapshot();

    foreach ([
        [AttendanceSettings::MAX_SESSION_HOURS, '16'],
        [AttendanceSettings::MAX_SESSION_HOURS, 16.5],
        [AttendanceSettings::MAX_SESSION_HOURS, true],
        [AttendanceSettings::RATE_MULTIPLIER_NORMAL, '1.5'],
        [AttendanceSettings::BREAK_POLICY, 'none'],
        [AttendanceSettings::BREAK_POLICY, 'Recorded_Only'],
        [AttendanceSettings::BREAK_POLICY, 1],
    ] as [$key, $value]) {
        expect(fn () => attWriteSetting($key, $value, $actor))->toThrow(OrganizationRefused::class);
    }

    expect(attSettingsSnapshot())->toBe($before);

    attWriteSetting(AttendanceSettings::BREAK_POLICY, 'deduct_scheduled_when_none', $actor);
    attWriteSetting(AttendanceSettings::BREAK_POLICY, 'recorded_only', $actor);
    // A number-typed key takes a fractional value inside its range.
    attWriteSetting(AttendanceSettings::RATE_MULTIPLIER_NORMAL, 1.25, $actor);

    // Three accepted writes, two rows: the break policy was replaced in place at the same scope.
    expect(AccessSeed::connection()->table('settings')->count())->toBe(2);
});

it('refuses a key HR never declared, so the declarations are the whole vocabulary (AC-12)', function () {
    $actor = AccessSeed::employee('settings-actor');

    expect(fn () => attWriteSetting('hr.attendance.not_declared', 1, $actor))->toThrow(OrganizationRefused::class);
});
