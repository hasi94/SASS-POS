<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Features\GetEmployeeProfile;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Features\GetEmployeeProfile\GetEmployeeProfile;
use Flexipos\Hr\Features\GetEmployeeProfile\GetEmployeeProfileHandler;
use Flexipos\Hr\Profiles\ProfileFields;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 plan step 17 - GetEmployeeProfile (AC-52, AC-53, AC-58 profile
| cells, AC-62, AC-90, D-49)
|--------------------------------------------------------------------------
|
| The detail read: the directory shape for the view key, the sixteen
| sensitive fields only for the flag AND the second key, one audit row for a
| read that returned sensitive values and none for any other, and a flag that
| is a strict boolean.
|
| The cells (view only, view + sensitive, sensitive alone) each flag omitted,
| false, true, are printed.
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/hr-fixture.php';

const GEP_DIRECTORY = [
    'employee_id', 'code', 'first_name', 'last_name', 'display_name', 'status', 'branch_id', 'department_id',
    'designation_id', 'reports_to_employee_id', 'employment_type', 'joining_date', 'work_email',
];

const GEP_NIC = 'SENTINEL-NIC-GET5H6J7K';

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
 * An employee with a profile holding a sentinel in every kind of sensitive field.
 */
function gepSubject(string $code = 'gep-subject'): string
{
    $employee = HrSeed::employee($code, ['first_name' => 'Gia', 'last_name' => 'Pell', 'display_name' => 'Gia P']);

    HrSeed::profile($employee, [
        'dob' => '1990-05-06',
        'gender' => 'F',
        'marital_status' => 'single',
        'nationality' => 'LK',
        'nic' => GEP_NIC,
        'passport_no' => 'P1234567',
        'personal_email' => 'gia@home.example',
        'work_email' => 'gia@work.example',
        'phone' => '0771234567',
        'emergency_contact' => json_encode(['name' => 'Kim', 'phone' => '0770000000']),
        'address' => json_encode(['line1' => '1 Road', 'city' => 'Colombo']),
        'confirmation_date' => '2024-07-01',
        'probation_end_date' => '2024-06-30',
        'resignation_date' => '2026-01-01',
        'last_working_date' => '2026-02-01',
        'exit_reason' => 'moved',
        'notes' => 'a private note',
        'created_by' => $employee,
        'updated_by' => $employee,
    ]);

    return $employee;
}

/**
 * @return array<string, mixed>
 */
function gepGet(string $employeeId, mixed $flag, string $actor): array
{
    return app(GetEmployeeProfileHandler::class)->handle(new GetEmployeeProfile($employeeId, $flag, $actor));
}

it('returns the directory shape, and writes no audit row, for the view key with the flag omitted, false or true (AC-52, AC-53)', function () {
    $subject = gepSubject();
    $viewer = HrSeed::actor('gep-viewer', HrPermissions::EMPLOYEES_VIEW);

    foreach ([false, true] as $flag) {
        $result = gepGet($subject, $flag, $viewer);

        expect(array_keys($result))->toBe(GEP_DIRECTORY)
            ->and($result['employee_id'])->toBe($subject)
            ->and($result['first_name'])->toBe('Gia')
            ->and($result['work_email'])->toBe('gia@work.example');

        expect((string) json_encode($result))->not->toContain(GEP_NIC);
    }

    // Omitted: the command's default.
    $omitted = app(GetEmployeeProfileHandler::class)->handle(new GetEmployeeProfile($subject, actorId: $viewer));

    expect(array_keys($omitted))->toBe(GEP_DIRECTORY)
        ->and(HrSeed::audit())->toBe([]);
});

it('returns the directory shape, and no audit row, with both keys and the flag omitted or false (AC-53)', function () {
    $subject = gepSubject();
    $both = HrSeed::actor('gep-both', HrPermissions::EMPLOYEES_VIEW, HrPermissions::EMPLOYEES_VIEW_SENSITIVE);

    expect(array_keys(gepGet($subject, false, $both)))->toBe(GEP_DIRECTORY)
        ->and(array_keys(app(GetEmployeeProfileHandler::class)->handle(new GetEmployeeProfile($subject, actorId: $both))))->toBe(GEP_DIRECTORY)
        ->and(HrSeed::audit())->toBe([]);
});

it('returns the thirteen directory fields plus the sixteen sensitive ones, and one audit row with no value, for both keys and the flag true (AC-53, AC-90)', function () {
    $subject = gepSubject();
    $both = HrSeed::actor('gep-both', HrPermissions::EMPLOYEES_VIEW, HrPermissions::EMPLOYEES_VIEW_SENSITIVE);

    $result = gepGet($subject, true, $both);

    expect(array_keys($result))->toBe([...GEP_DIRECTORY, ...ProfileFields::SENSITIVE])
        ->and(count($result))->toBe(29)
        ->and($result['nic'])->toBe(GEP_NIC)
        ->and($result['dob'])->toBe('1990-05-06')
        ->and($result['emergency_contact'])->toBe(['name' => 'Kim', 'phone' => '0770000000'])
        ->and($result['address'])->toBe(['line1' => '1 Road', 'city' => 'Colombo'])
        ->and($result['notes'])->toBe('a private note')
        ->and($result['exit_reason'])->toBe('moved');

    // No internal column, ever.
    foreach (ProfileFields::INTERNAL as $internal) {
        expect($result)->not->toHaveKey($internal);
    }

    $row = (array) HrSeed::connection()->table('audit_logs')->first();
    $audit = HrSeed::onlyAuditRow();

    expect($audit['action'])->toBe('employee_profile_sensitive_viewed')
        ->and($audit['module'])->toBe('hr')
        ->and($audit['actor_id'])->toBe($both)
        ->and($audit['subject_type'])->toBe('employee_profile')
        ->and($audit['subject_id'])->toBe($subject)
        ->and($audit['before'])->toBeNull()
        ->and($audit['after'])->toBe(['employee_id' => $subject]);

    // The row carries no value of the profile, in any column.
    $everything = (string) json_encode($row);

    foreach ([GEP_NIC, '0771234567', 'a private note', '1990-05-06', 'gia@home.example'] as $value) {
        expect($everything)->not->toContain($value);
    }

    // Two reads write two rows.
    gepGet($subject, true, $both);

    expect(HrSeed::audit())->toHaveCount(2);
});

it('gives the directory shape, not a refusal and not an audit row, for the flag without the second key (AC-53)', function () {
    $subject = gepSubject();
    $viewer = HrSeed::actor('gep-viewer', HrPermissions::EMPLOYEES_VIEW);

    $result = gepGet($subject, true, $viewer);

    expect(array_keys($result))->toBe(GEP_DIRECTORY)
        ->and(HrSeed::audit())->toBe([]);
});

it('refuses the sensitive key alone, and writes no row (AC-53, AC-58)', function () {
    $subject = gepSubject();
    $alone = HrSeed::actor('gep-alone', HrPermissions::EMPLOYEES_VIEW_SENSITIVE);

    foreach ([false, true] as $flag) {
        HrRefusals::expect(HrRefusal::NotPermitted, fn () => gepGet($subject, $flag, $alone));
    }

    expect(HrSeed::audit())->toBe([]);
});

it('refuses a flag that is not a boolean, whatever the actor holds, and writes no row (AC-53)', function () {
    $subject = gepSubject();
    $both = HrSeed::actor('gep-both', HrPermissions::EMPLOYEES_VIEW, HrPermissions::EMPLOYEES_VIEW_SENSITIVE);

    foreach (['true', 1, null, 'yes', 0, []] as $flag) {
        $refused = HrRefusals::expect(HrRefusal::Validation, fn () => gepGet($subject, $flag, $both), var_export($flag, true));

        expect($refused->field)->toBe('include_sensitive');
    }

    expect(HrSeed::audit())->toBe([]);
});

it('prints the key cells for the profile read, each a test (AC-58)', function () {
    $subject = gepSubject();

    $actors = [
        'view' => HrSeed::actor('cell-view', HrPermissions::EMPLOYEES_VIEW),
        'view+sensitive' => HrSeed::actor('cell-both', HrPermissions::EMPLOYEES_VIEW, HrPermissions::EMPLOYEES_VIEW_SENSITIVE),
        'sensitive' => HrSeed::actor('cell-sens', HrPermissions::EMPLOYEES_VIEW_SENSITIVE),
        'documents' => HrSeed::actor('cell-docs', HrPermissions::DOCUMENTS_VIEW, HrPermissions::DOCUMENTS_VIEW_CONFIDENTIAL),
        'none' => HrSeed::nobody('cell-none'),
    ];

    $expected = [
        'view' => [false => 13, true => 13],
        'view+sensitive' => [false => 13, true => 29],
        'sensitive' => [false => 'not_permitted', true => 'not_permitted'],
        'documents' => [false => 'not_permitted', true => 'not_permitted'],
        'none' => [false => 'not_permitted', true => 'not_permitted'],
    ];

    fwrite(STDOUT, "\nprofile read matrix:\n");

    foreach ($actors as $cell => $actor) {
        foreach ([false, true] as $flag) {
            $outcome = $expected[$cell][$flag];

            try {
                $answer = count(gepGet($subject, $flag, $actor));
            } catch (HrRefused $refused) {
                $answer = $refused->reason->value;
            }

            fwrite(STDOUT, sprintf("  %-15s flag=%-5s -> %s\n", $cell, $flag ? 'true' : 'false', $answer));

            expect($answer)->toBe($outcome);
        }
    }
});

it('answers profile_not_found for an employee with no profile and not_found for an unknown or soft-deleted one (AC-52, AC-49)', function () {
    $viewer = HrSeed::actor('gep-viewer', HrPermissions::EMPLOYEES_VIEW);
    $bare = HrSeed::employee('gep-bare');
    $gone = gepSubject('gep-gone');
    HrSeed::connection()->table('employees')->where('id', $gone)->update(['deleted_at' => HrSeed::NOW]);

    HrRefusals::expect(HrRefusal::ProfileNotFound, fn () => gepGet($bare, false, $viewer));
    HrRefusals::expect(HrRefusal::NotFound, fn () => gepGet(strtoupper((string) Str::ulid()), false, $viewer));
    HrRefusals::expect(HrRefusal::NotFound, fn () => gepGet($gone, false, $viewer));

    // The sensitive route is closed too, and the retained row is untouched.
    $both = HrSeed::actor('gep-both', HrPermissions::EMPLOYEES_VIEW, HrPermissions::EMPLOYEES_VIEW_SENSITIVE);

    HrRefusals::expect(HrRefusal::NotFound, fn () => gepGet($gone, true, $both));
    HrRefusals::expect(HrRefusal::ProfileNotFound, fn () => gepGet($bare, true, $both));

    expect(HrSeed::connection()->table('employee_profiles')->where('employee_id', $gone)->value('nic'))->toBe(GEP_NIC)
        ->and(HrSeed::audit())->toBe([]);
});

it('gives an employee reading their own profile no shortcut (AC-62)', function () {
    // An employee with no HR key reading their own profile is refused.
    $bare = HrSeed::nobody('gep-self-bare');
    HrSeed::profile($bare, ['nic' => GEP_NIC]);

    HrRefusals::expect(HrRefusal::NotPermitted, fn () => gepGet($bare, false, $bare));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => gepGet($bare, true, $bare));

    // With the view key alone, their own sensitive fields stay hidden.
    $viewer = HrSeed::actor('gep-self-viewer', HrPermissions::EMPLOYEES_VIEW);
    HrSeed::profile($viewer, ['nic' => GEP_NIC]);

    expect(array_keys(gepGet($viewer, true, $viewer)))->toBe(GEP_DIRECTORY)
        ->and(HrSeed::audit())->toBe([]);
});

it('writes the audit row in the same transaction as the sensitive read (AC-90)', function () {
    $subject = gepSubject();
    $both = HrSeed::actor('gep-both', HrPermissions::EMPLOYEES_VIEW, HrPermissions::EMPLOYEES_VIEW_SENSITIVE);

    $depth = null;
    HrSeed::connection()->listen(static function ($query) use (&$depth): void {
        if (str_contains($query->sql, 'audit_logs')) {
            $depth = HrSeed::connection()->transactionLevel();
        }
    });

    gepGet($subject, true, $both);

    expect($depth)->toBeGreaterThan(0);
});
