<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Features\UpdateEmployeeProfile;

use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Features\UpdateEmployeeProfile\UpdateEmployeeProfile;
use Flexipos\Hr\Features\UpdateEmployeeProfile\UpdateEmployeeProfileHandler;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 plan step 16 - UpdateEmployeeProfile (AC-44, AC-45, AC-46, AC-48,
| AC-49, AC-60, AC-91)
|--------------------------------------------------------------------------
|
| The update re-validates only what changes, runs the date rules on the
| MERGED result, writes nothing for a no-change request, never touches
| `employees`, and gives the audit writer the real values so that a changed
| sensitive field is named and never shown.
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/hr-fixture.php';

const UEP_NIC_A = 'SENTINEL-NIC-AAAA1111';
const UEP_NIC_B = 'SENTINEL-NIC-BBBB2222';

beforeEach(function () {
    AccessTenantFixture::boot();
    hrEnterTenant();
    app()->instance(RunnerClock::class, RunnerClock::fixedAt('2026-11-11 10:00:00.000'));
});

afterEach(function () {
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

function uepActor(): string
{
    $id = HrSeed::connection()->table('employees')->where('code', 'uep-manager')->value('id');

    return $id !== null ? (string) $id : HrSeed::actor('uep-manager', HrPermissions::EMPLOYEES_MANAGE);
}

/**
 * @param  array<array-key, mixed>  $fields
 */
function uepUpdate(string $employeeId, array $fields, ?string $actor = null): void
{
    app(UpdateEmployeeProfileHandler::class)->handle(new UpdateEmployeeProfile($employeeId, $fields, $actor ?? uepActor()));
}

/**
 * @return array<string, mixed>
 */
function uepRow(string $employeeId): array
{
    return (array) HrSeed::connection()->table('employee_profiles')->where('employee_id', $employeeId)->first();
}

function uepEmployeeHash(string $id): string
{
    return md5((string) json_encode((array) HrSeed::connection()->table('employees')->where('id', $id)->first()));
}

it('stores the change, records the actor and moves updated_at, leaving employees untouched (AC-48)', function () {
    $actor = uepActor();
    $employee = HrSeed::employee('uep-1');
    HrSeed::profile($employee, ['gender' => 'F', 'nationality' => 'LK']);
    $hash = uepEmployeeHash($employee);
    $version = AccessSeed::permVersion($employee);

    uepUpdate($employee, ['gender' => 'M', 'employment_type' => 'contract'], $actor);

    $row = uepRow($employee);
    $audit = HrSeed::onlyAuditRow();

    expect($row['gender'])->toBe('M')
        ->and($row['employment_type'])->toBe('contract')
        ->and($row['nationality'])->toBe('LK')
        ->and($row['updated_by'])->toBe($actor)
        ->and($row['updated_at'])->toBe('2026-11-11 10:00:00.000')
        ->and($row['created_at'])->toBe(HrSeed::NOW)
        ->and(uepEmployeeHash($employee))->toBe($hash)
        ->and(AccessSeed::permVersion($employee))->toBe($version)
        ->and($audit['action'])->toBe('employee_profile_updated')
        ->and($audit['subject_id'])->toBe($employee)
        ->and($audit['changed_fields'])->toBe(['employment_type', 'gender'])
        ->and($audit['before']['employment_type'])->toBe('permanent')
        ->and($audit['after']['employment_type'])->toBe('contract')
        // Gender is sensitive: named, and masked on both sides.
        ->and($audit['before']['gender'])->toBe('[redacted]')
        ->and($audit['after']['gender'])->toBe('[redacted]');
});

it('succeeds, writes nothing and leaves updated_at alone for a request that changes nothing (AC-48)', function () {
    $employee = HrSeed::employee('uep-same');
    HrSeed::profile($employee, ['gender' => 'F', 'address' => json_encode(['line1' => 'x', 'city' => 'y'])]);

    uepUpdate($employee, [
        'gender' => ' F ',
        'employment_type' => 'permanent',
        'joining_date' => '2024-01-01',
        'address' => ['line1' => 'x', 'city' => 'y'],
    ]);

    expect(uepRow($employee)['updated_at'])->toBe(HrSeed::NOW)
        ->and(uepRow($employee)['updated_by'])->toBeNull()
        ->and(HrSeed::audit())->toBe([]);
});

it('clears an optional field with null and refuses to clear a required one (AC-48)', function () {
    $employee = HrSeed::employee('uep-clear');
    HrSeed::profile($employee, ['gender' => 'F', 'notes' => 'a note']);

    uepUpdate($employee, ['gender' => null, 'notes' => '   ']);

    expect(uepRow($employee)['gender'])->toBeNull()
        ->and(uepRow($employee)['notes'])->toBeNull();

    foreach (['branch_id', 'employment_type', 'joining_date'] as $required) {
        HrRefusals::expect(HrRefusal::Validation, fn () => uepUpdate($employee, [$required => null]), $required);
    }
});

it('refuses an employee with no profile and one that is not live (AC-48, AC-49)', function () {
    $none = HrSeed::employee('uep-none');
    $gone = HrSeed::employee('uep-gone');
    HrSeed::profile($gone, ['gender' => 'F']);
    HrSeed::connection()->table('employees')->where('id', $gone)->update(['deleted_at' => HrSeed::NOW]);

    HrRefusals::expect(HrRefusal::ProfileNotFound, fn () => uepUpdate($none, ['gender' => 'F']));
    HrRefusals::expect(HrRefusal::NotFound, fn () => uepUpdate(strtoupper((string) Str::ulid()), ['gender' => 'F']));
    HrRefusals::expect(HrRefusal::NotFound, fn () => uepUpdate($gone, ['gender' => 'M']));

    // The rows are retained untouched.
    expect(uepRow($gone)['gender'])->toBe('F')
        ->and(HrSeed::audit())->toBe([]);
});

it('refuses identity and unknown fields whole (AC-42)', function () {
    $employee = HrSeed::employee('uep-ident');
    HrSeed::profile($employee);

    $identity = HrRefusals::expect(HrRefusal::NotUpdatableHere, fn () => uepUpdate($employee, ['first_name' => 'X', 'perm_version' => 9, 'gender' => 'F']));

    expect($identity->context['fields'])->toBe(['first_name', 'perm_version'])
        ->and(uepRow($employee)['gender'])->toBeNull();

    HrRefusals::expect(HrRefusal::Validation, fn () => uepUpdate($employee, ['salary' => 1]));
});

it('re-checks a reference only when the field is set to something new (AC-44)', function () {
    $employee = HrSeed::employee('uep-held');
    $department = HrSeed::department('D1');
    $designation = HrSeed::designation('G1');
    $otherDesignation = HrSeed::designation('G2');
    HrSeed::profile($employee, ['department_id' => $department, 'designation_id' => $designation]);

    // Deactivated after it was assigned.
    HrSeed::connection()->table('designations')->whereIn('id', [$designation, $otherDesignation])->update(['is_active' => false]);
    HrSeed::connection()->table('departments')->where('id', $department)->update(['is_active' => false]);

    // An unrelated update, and a request that repeats the held value, are accepted.
    uepUpdate($employee, ['gender' => 'F']);
    uepUpdate($employee, ['designation_id' => $designation, 'department_id' => $department, 'gender' => 'M']);

    expect(uepRow($employee)['gender'])->toBe('M');

    // Setting the field to an inactive, a missing or a deleted target is refused.
    HrRefusals::expect(HrRefusal::ReferenceInactive, fn () => uepUpdate($employee, ['designation_id' => $otherDesignation]));
    HrRefusals::expect(HrRefusal::ReferenceNotFound, fn () => uepUpdate($employee, ['designation_id' => strtoupper((string) Str::ulid())]));

    $inactiveDepartment = HrSeed::department('D2', ['is_active' => false]);
    HrRefusals::expect(HrRefusal::ReferenceInactive, fn () => uepUpdate($employee, ['department_id' => $inactiveDepartment]));

    // The control: an active target is accepted.
    $active = HrSeed::designation('G3');
    uepUpdate($employee, ['designation_id' => $active]);

    expect(uepRow($employee)['designation_id'])->toBe($active);
});

it('requires an active branch only when the branch changes (AC-43)', function () {
    $employee = HrSeed::employee('uep-branch');
    $branch = HrSeed::branch();
    HrSeed::profile($employee, ['branch_id' => $branch]);
    HrSeed::connection()->table('branches')->where('id', $branch)->update(['is_active' => false]);

    uepUpdate($employee, ['gender' => 'F']);

    $inactive = HrSeed::branch(false);
    HrRefusals::expect(HrRefusal::ReferenceInactive, fn () => uepUpdate($employee, ['branch_id' => $inactive]));

    $other = HrSeed::branch();
    uepUpdate($employee, ['branch_id' => $other]);

    expect(uepRow($employee)['branch_id'])->toBe($other);
});

it('refuses a loop closed by an update, accepts a longer line and clears the manager (AC-45)', function () {
    $a = HrSeed::employee('uep-a');
    $b = HrSeed::employee('uep-b');
    $c = HrSeed::employee('uep-c');
    HrSeed::profile($a);
    HrSeed::profile($b, ['reports_to_employee_id' => $a]);
    HrSeed::profile($c, ['reports_to_employee_id' => $b]);

    // a would report to c, who reports to b, who reports to a.
    HrRefusals::expect(HrRefusal::Cycle, fn () => uepUpdate($a, ['reports_to_employee_id' => $c]));
    HrRefusals::expect(HrRefusal::Cycle, fn () => uepUpdate($a, ['reports_to_employee_id' => $b]));
    HrRefusals::expect(HrRefusal::SelfReference, fn () => uepUpdate($a, ['reports_to_employee_id' => $a]));

    expect(uepRow($a)['reports_to_employee_id'])->toBeNull();

    // The control: a manager outside the line is accepted, and null clears.
    $outside = HrSeed::employee('uep-outside');
    uepUpdate($a, ['reports_to_employee_id' => $outside]);

    expect(uepRow($a)['reports_to_employee_id'])->toBe($outside);

    uepUpdate($a, ['reports_to_employee_id' => null]);

    expect(uepRow($a)['reports_to_employee_id'])->toBeNull();
});

it('refuses a reporting line longer than fifty steps on update (AC-45)', function () {
    $chain = [];

    for ($i = 1; $i <= 51; $i++) {
        $chain[$i] = HrSeed::employee("uep-c{$i}");
    }

    for ($i = 1; $i <= 51; $i++) {
        HrSeed::profile($chain[$i], ['reports_to_employee_id' => $chain[$i + 1] ?? null]);
    }

    $x = HrSeed::employee('uep-x');
    HrSeed::profile($x);

    HrRefusals::expect(HrRefusal::DepthExceeded, fn () => uepUpdate($x, ['reports_to_employee_id' => $chain[1]]));

    uepUpdate($x, ['reports_to_employee_id' => $chain[2]]);

    expect(uepRow($x)['reports_to_employee_id'])->toBe($chain[2]);
});

it('runs the date rules on the merged result, so a lone joining_date change cannot break a stored later date (AC-46, M4)', function () {
    $employee = HrSeed::employee('uep-merge');
    HrSeed::profile($employee, ['joining_date' => '2024-01-01', 'confirmation_date' => '2024-06-01']);

    $refused = HrRefusals::expect(HrRefusal::DateOrder, fn () => uepUpdate($employee, ['joining_date' => '2024-07-01']));

    expect($refused->context)->toBe(['earlier' => 'joining_date', 'later' => 'confirmation_date'])
        ->and(uepRow($employee)['joining_date'])->toBe('2024-01-01');

    // Equal is accepted; one day earlier than the joining date is refused.
    uepUpdate($employee, ['joining_date' => '2024-06-01']);
    HrRefusals::expect(HrRefusal::DateOrder, fn () => uepUpdate($employee, ['confirmation_date' => '2024-05-31']));

    // The clock bounds dob.
    HrRefusals::expect(HrRefusal::Validation, fn () => uepUpdate($employee, ['dob' => '2026-11-12']));
});

it('names a changed sensitive field and masks both sides, so no value is in the row (AC-60)', function () {
    $employee = HrSeed::employee('uep-audit');
    HrSeed::profile($employee, ['nic' => UEP_NIC_A, 'passport_no' => null, 'phone' => '0771111111']);

    uepUpdate($employee, ['nic' => UEP_NIC_B, 'passport_no' => 'SENTINEL-PASS-CCCC3333', 'phone' => null, 'employment_type' => 'contract']);

    $raw = (string) json_encode((array) HrSeed::connection()->table('audit_logs')->first());
    $audit = HrSeed::onlyAuditRow();

    expect($audit['changed_fields'])->toBe(['employment_type', 'nic', 'passport_no', 'phone'])
        // value to value: masked on both sides
        ->and($audit['before']['nic'])->toBe('[redacted]')
        ->and($audit['after']['nic'])->toBe('[redacted]')
        // null to value, and value to null
        ->and($audit['before']['passport_no'])->toBeNull()
        ->and($audit['after']['passport_no'])->toBe('[redacted]')
        ->and($audit['before']['phone'])->toBe('[redacted]')
        ->and($audit['after']['phone'])->toBeNull()
        // not sensitive: real values
        ->and($audit['before']['employment_type'])->toBe('permanent')
        ->and($audit['after']['employment_type'])->toBe('contract');

    expect($raw)->not->toContain(UEP_NIC_A);
    expect($raw)->not->toContain(UEP_NIC_B);
    expect($raw)->not->toContain('SENTINEL-PASS-CCCC3333');
    expect($raw)->not->toContain('0771111111');
});

it('names an object field whose nested value changed, and does not name an unchanged one (AC-60)', function () {
    $employee = HrSeed::employee('uep-nested');
    HrSeed::profile($employee, [
        'address' => json_encode(['line1' => 'SENTINEL-ADDR-OLD1', 'city' => 'Colombo']),
        'emergency_contact' => json_encode(['name' => 'Kim', 'phone' => '0770000000']),
    ]);

    uepUpdate($employee, ['address' => ['line1' => 'SENTINEL-ADDR-NEW2', 'city' => 'Colombo'], 'emergency_contact' => ['name' => 'Kim', 'phone' => '0770000000']]);

    $raw = (string) json_encode((array) HrSeed::connection()->table('audit_logs')->first());
    $audit = HrSeed::onlyAuditRow();

    expect($audit['changed_fields'])->toBe(['address'])
        ->and($audit['before']['address'])->toBe('[redacted]')
        ->and($audit['after']['emergency_contact'])->toBe('[redacted]');

    expect($raw)->not->toContain('SENTINEL-ADDR');
    expect($raw)->not->toContain('0770000000');
});

it('never puts a submitted value in an update refusal message (AC-59 sink 3)', function () {
    $employee = HrSeed::employee('uep-leak');
    HrSeed::profile($employee, ['joining_date' => '2024-01-01']);

    $attempts = [
        ['nic' => UEP_NIC_A, 'confirmation_date' => '2023-01-01'],
        ['nic' => UEP_NIC_A, 'work_email' => UEP_NIC_B],
        ['nic' => UEP_NIC_A, 'reports_to_employee_id' => UEP_NIC_B],
        ['nic' => UEP_NIC_A, 'address' => ['line1' => UEP_NIC_B, 'planet' => UEP_NIC_B]],
        ['nic' => UEP_NIC_A, UEP_NIC_B => 1],
        ['nic' => UEP_NIC_A, 'first_name' => UEP_NIC_B],
    ];

    foreach ($attempts as $fields) {
        $refused = HrRefusals::capture(fn () => uepUpdate($employee, $fields));
        $message = $refused->getMessage().json_encode($refused->context).($refused->field ?? '');

        expect($message)->not->toContain(UEP_NIC_A);
        expect($message)->not->toContain(UEP_NIC_B);
    }

    expect(HrSeed::audit())->toBe([]);
});

it('refuses a caller without the manage key before any state is read (AC-14)', function () {
    $employee = HrSeed::employee('uep-nokey');
    HrSeed::profile($employee);
    $viewer = HrSeed::actor('uep-viewer', HrPermissions::EMPLOYEES_VIEW);

    HrRefusals::expect(HrRefusal::NotPermitted, fn () => uepUpdate($employee, ['gender' => 'F'], $viewer));

    expect(uepRow($employee)['gender'])->toBeNull();
});
