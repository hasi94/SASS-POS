<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Attendance\Settings;

use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Organization\SettingsRegistrySync;
use Flexipos\Hr\Attendance\Settings\AttendancePolicy;
use Flexipos\Hr\Attendance\Settings\AttendancePolicyReader;
use Flexipos\Hr\Attendance\Settings\AttendanceSettings;
use Flexipos\Hr\Attendance\Support\BreakPolicy;
use Flexipos\Hr\Tests\Support\HrSeed;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-041 plan step 5 - AttendancePolicyReader (AC-12 read half, AC-13)
|--------------------------------------------------------------------------
|
| Branch beats company beats HR's declared default; clearing the branch value
| falls back; with no registry row HR's default applies and nothing fails; a
| stored value of the wrong type or out of range fails closed naming the key
| and never the value; nothing is cached across calls or branches.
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

function attPolicy(?string $branchId = null, ?string $terminalId = null): AttendancePolicy
{
    return app(AttendancePolicyReader::class)->at($branchId, $terminalId);
}

function attRegisterSettings(): void
{
    expect(app(SettingsRegistrySync::class)->sync())->toBe([]);
}

/**
 * An override row written directly, so a value the write path would refuse can be planted.
 */
function attOverride(string $scopeType, ?string $scopeId, string $key, mixed $value): string
{
    $id = (string) Str::ulid();

    HrSeed::connection()->table('settings')->insert([
        'id' => $id, 'scope_type' => $scopeType, 'scope_id' => $scopeId, 'key' => $key,
        'value' => json_encode($value), 'updated_by' => null,
        'created_at' => HrSeed::NOW, 'updated_at' => HrSeed::NOW,
    ]);

    return $id;
}

it('answers HR\'s declared defaults with no registry row at all', function () {
    // The fixture tenant was built from the tree and no sync has run: the registry holds no HR key.
    expect(HrSeed::connection()->table('settings_registry')->where('module', 'hr')->count())->toBe(0);

    $policy = attPolicy();

    expect($policy->futureSkewSeconds)->toBe(300)
        ->and($policy->maxOfflineAgeHours)->toBe(168)
        ->and($policy->maxSessionHours)->toBe(16)
        ->and($policy->breakPolicy)->toBe(BreakPolicy::RecordedOnly)
        ->and($policy->defaultFullDayMinutes)->toBe(480)
        ->and($policy->defaultHalfDayMinutes)->toBe(240)
        ->and($policy->defaultOvertimeAfterMinutes)->toBe(480)
        ->and($policy->rateMultiplierNormal)->toBe(1.5)
        ->and($policy->rateMultiplierText())->toBe('1.5000');
});

it('answers the same defaults after the registry sync wrote the eight rows', function () {
    attRegisterSettings();

    // The eight attendance rows and T-044's one leave row (8 becomes 9).
    expect(HrSeed::connection()->table('settings_registry')->where('module', 'hr')->count())->toBe(9);

    $policy = attPolicy();

    expect([$policy->futureSkewSeconds, $policy->maxOfflineAgeHours, $policy->maxSessionHours])->toBe([300, 168, 16])
        ->and($policy->breakPolicy)->toBe(BreakPolicy::RecordedOnly)
        ->and($policy->rateMultiplierNormal)->toBe(1.5);
});

it('takes the branch value over the company value over the default, and falls back when the nearer one is cleared (AC-13)', function () {
    attRegisterSettings();
    $x = AccessSeed::branch();
    $y = AccessSeed::branch();

    $company = attOverride('company', null, AttendanceSettings::MAX_SESSION_HOURS, 20);
    $branch = attOverride('branch', $x, AttendanceSettings::MAX_SESSION_HOURS, 24);

    expect(attPolicy($x)->maxSessionHours)->toBe(24)
        // Another branch has no row of its own: the company value applies.
        ->and(attPolicy($y)->maxSessionHours)->toBe(20)
        ->and(attPolicy()->maxSessionHours)->toBe(20);

    // Clearing the branch value falls back to the company value.
    HrSeed::connection()->table('settings')->where('id', $branch)->delete();

    expect(attPolicy($x)->maxSessionHours)->toBe(20);

    // Clearing the company value falls back to HR's declared default.
    HrSeed::connection()->table('settings')->where('id', $company)->delete();

    expect(attPolicy($x)->maxSessionHours)->toBe(16);
});

it('reads each setting by its own key, so one override moves one field (AC-13)', function () {
    attRegisterSettings();

    attOverride('company', null, AttendanceSettings::BREAK_POLICY, 'deduct_scheduled_when_none');
    attOverride('company', null, AttendanceSettings::RATE_MULTIPLIER_NORMAL, 2);
    attOverride('company', null, AttendanceSettings::FUTURE_SKEW_SECONDS, 0);

    $policy = attPolicy();

    expect($policy->breakPolicy)->toBe(BreakPolicy::DeductScheduledWhenNone)
        ->and($policy->rateMultiplierText())->toBe('2.0000')
        ->and($policy->futureSkewSeconds)->toBe(0)
        // Untouched fields keep their defaults.
        ->and([$policy->maxOfflineAgeHours, $policy->maxSessionHours, $policy->defaultFullDayMinutes])->toBe([168, 16, 480]);
});

it('uses HR\'s default for a key whose registry row is missing, and does not fail (AC-12 control)', function () {
    attRegisterSettings();
    attOverride('company', null, AttendanceSettings::DEFAULT_HALF_DAY_MINUTES, 200);

    expect(attPolicy()->defaultHalfDayMinutes)->toBe(200);

    // Remove the override and the registry row of that one key: the declared default applies.
    HrSeed::connection()->table('settings')->where('key', AttendanceSettings::DEFAULT_HALF_DAY_MINUTES)->delete();
    HrSeed::connection()->table('settings_registry')->where('key', AttendanceSettings::DEFAULT_HALF_DAY_MINUTES)->delete();

    expect(attPolicy()->defaultHalfDayMinutes)->toBe(240);
});

it('fails closed on a stored value of the wrong type or out of range, naming the key and never the value (AC-12)', function () {
    attRegisterSettings();

    $cases = [
        [AttendanceSettings::MAX_SESSION_HOURS, 999999],
        [AttendanceSettings::MAX_SESSION_HOURS, 0],
        [AttendanceSettings::MAX_SESSION_HOURS, 'sixteen'],
        [AttendanceSettings::MAX_SESSION_HOURS, 16.5],
        [AttendanceSettings::FUTURE_SKEW_SECONDS, -1],
        [AttendanceSettings::BREAK_POLICY, 'bogus-policy-value'],
        [AttendanceSettings::BREAK_POLICY, 7],
        [AttendanceSettings::RATE_MULTIPLIER_NORMAL, 0.5],
        [AttendanceSettings::RATE_MULTIPLIER_NORMAL, 'high'],
    ];

    foreach ($cases as [$key, $value]) {
        $id = attOverride('company', null, $key, $value);

        try {
            attPolicy();
            $message = '(no refusal)';
        } catch (LogicException $exception) {
            $message = $exception->getMessage();
        }

        expect([$key => str_contains($message, $key)])->toBe([$key => true])
            ->and(str_contains($message, (string) json_encode($value)) && strlen((string) json_encode($value)) > 3)->toBeFalse();

        // Control: removing the planted row makes the same read succeed.
        HrSeed::connection()->table('settings')->where('id', $id)->delete();
        expect(attPolicy())->toBeInstanceOf(AttendancePolicy::class);
    }
});

it('never echoes the stored value in a refusal', function () {
    attRegisterSettings();
    attOverride('company', null, AttendanceSettings::BREAK_POLICY, 'bogus-policy-value');

    expect(fn () => attPolicy())->toThrow(LogicException::class, AttendanceSettings::BREAK_POLICY);

    try {
        attPolicy();
    } catch (LogicException $exception) {
        expect($exception->getMessage())->not->toContain('bogus-policy-value');
    }
});

it('accepts each end of each declared range and refuses one beyond it', function () {
    foreach (AttendanceSettings::declarations() as $declaration) {
        $rules = $declaration->validation;

        if (! isset($rules['min'], $rules['max'])) {
            continue;
        }

        expect([$declaration->key => AttendanceSettings::accepts($declaration->key, $rules['min'])])->toBe([$declaration->key => true])
            ->and([$declaration->key => AttendanceSettings::accepts($declaration->key, $rules['max'])])->toBe([$declaration->key => true])
            ->and([$declaration->key => AttendanceSettings::accepts($declaration->key, $rules['min'] - 1)])->toBe([$declaration->key => false])
            ->and([$declaration->key => AttendanceSettings::accepts($declaration->key, $rules['max'] + 1)])->toBe([$declaration->key => false]);
    }

    expect(AttendanceSettings::accepts('hr.attendance.unknown', 1))->toBeFalse()
        ->and(AttendanceSettings::accepts(AttendanceSettings::BREAK_POLICY, 'recorded_only'))->toBeTrue()
        ->and(AttendanceSettings::accepts(AttendanceSettings::BREAK_POLICY, 'RECORDED_ONLY'))->toBeFalse();
});

it('reads fresh on every call and caches nothing across branches', function () {
    attRegisterSettings();
    $x = AccessSeed::branch();

    expect(attPolicy($x)->maxSessionHours)->toBe(16);

    $row = attOverride('branch', $x, AttendanceSettings::MAX_SESSION_HOURS, 30);

    expect(attPolicy($x)->maxSessionHours)->toBe(30);

    HrSeed::connection()->table('settings')->where('id', $row)->update(['value' => json_encode(31)]);

    expect(attPolicy($x)->maxSessionHours)->toBe(31);
});
