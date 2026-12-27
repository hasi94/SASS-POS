<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Features\CreateEmployeeProfile;

use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Access\PermissionResolver;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Features\CreateEmployeeProfile\CreateEmployeeProfile;
use Flexipos\Hr\Features\CreateEmployeeProfile\CreateEmployeeProfileHandler;
use Flexipos\Hr\Features\DeactivateDepartment\DeactivateDepartment;
use Flexipos\Hr\Features\DeactivateDepartment\DeactivateDepartmentHandler;
use Flexipos\Hr\Features\DeactivateDesignation\DeactivateDesignation;
use Flexipos\Hr\Features\DeactivateDesignation\DeactivateDesignationHandler;
use Flexipos\Hr\Profiles\ProfileRows;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 plan step 16 - CreateEmployeeProfile (AC-39 to AC-47, AC-60, AC-91)
|--------------------------------------------------------------------------
|
| The sidecar's create: it never touches `employees`, refuses an employee
| that is not live, names its references' failures by reason, and writes an
| audit row in which every sensitive value is masked and never a value.
|
| The concurrent halves (AC-45 two loops, AC-57 two creates) are [ENGINE]
| and are step 26's; what is proved here is the pre-check, the primary-key
| backstop, and that the reads are locking reads' stand-in.
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/hr-fixture.php';

const CEP_NIC = 'SENTINEL-NIC-7QX2K9ZT';
const CEP_PHONE = 'SENTINEL-PHONE-4TR8M2LB';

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

function cepActor(): string
{
    // One manager per test: asked again, the same employee comes back.
    $id = HrSeed::connection()->table('employees')->where('code', 'cep-manager')->value('id');

    return $id !== null ? (string) $id : HrSeed::actor('cep-manager', HrPermissions::EMPLOYEES_MANAGE);
}

/**
 * @param  array<array-key, mixed>  $fields
 */
function cepCreate(string $employeeId, array $fields, ?string $actor = null): void
{
    app(CreateEmployeeProfileHandler::class)->handle(new CreateEmployeeProfile($employeeId, $fields, $actor ?? cepActor()));
}

/**
 * @param  array<array-key, mixed>  $extra
 * @return array<array-key, mixed>
 */
function cepFields(string $branch, array $extra = []): array
{
    return array_merge(['branch_id' => $branch, 'employment_type' => 'permanent', 'joining_date' => '2024-01-01'], $extra);
}

function cepEmployeeHash(string $id): string
{
    return md5((string) json_encode((array) HrSeed::connection()->table('employees')->where('id', $id)->first()));
}

/**
 * @return array<string, mixed>|null
 */
function cepProfile(string $employeeId): ?array
{
    $row = HrSeed::connection()->table('employee_profiles')->where('employee_id', $employeeId)->first();

    return $row === null ? null : (array) $row;
}

it('creates one profile, leaves the employees row byte-identical and writes one audit row (AC-39)', function () {
    $actor = cepActor();
    $employee = HrSeed::employee('cep-1');
    $branch = HrSeed::branch();
    $before = cepEmployeeHash($employee);
    $versions = array_map(AccessSeed::permVersion(...), [$employee, $actor]);

    cepCreate($employee, cepFields($branch, ['gender' => ' F ']), $actor);

    $row = cepProfile($employee);

    expect($row)->toMatchArray([
        'employee_id' => $employee,
        'branch_id' => $branch,
        'employment_type' => 'permanent',
        'joining_date' => '2024-01-01',
        'gender' => 'F',
        'department_id' => null,
        'nic' => null,
        'created_by' => $actor,
        'updated_by' => null,
        'created_at' => '2026-11-11 10:00:00.000',
        'updated_at' => '2026-11-11 10:00:00.000',
    ])
        ->and(cepEmployeeHash($employee))->toBe($before)
        // AC-91: HR confers no access, so no version moves.
        ->and(array_map(AccessSeed::permVersion(...), [$employee, $actor]))->toBe($versions);

    $audit = HrSeed::onlyAuditRow();

    expect($audit['module'])->toBe('hr')
        ->and($audit['action'])->toBe('employee_profile_created')
        ->and($audit['subject_type'])->toBe('employee_profile')
        ->and($audit['subject_id'])->toBe($employee)
        ->and($audit['actor_id'])->toBe($actor);
});

it('refuses an unknown or soft-deleted employee not_found and writes nothing (AC-40, AC-49)', function () {
    $branch = HrSeed::branch();
    $ghost = HrSeed::employee('cep-ghost', ['deleted_at' => HrSeed::NOW]);

    HrRefusals::expect(HrRefusal::NotFound, fn () => cepCreate(strtoupper((string) Str::ulid()), cepFields($branch)));
    HrRefusals::expect(HrRefusal::NotFound, fn () => cepCreate($ghost, cepFields($branch)));

    expect(HrSeed::connection()->table('employee_profiles')->count())->toBe(0)
        ->and(HrSeed::audit())->toBe([]);

    // The control: a live employee with the same fields succeeds.
    $live = HrSeed::employee('cep-live');
    cepCreate($live, cepFields($branch));

    expect(cepProfile($live))->not->toBeNull();
});

it('refuses a second profile profile_exists from the pre-check and from the primary key backstop (AC-40, AC-57 stand-in)', function () {
    $employee = HrSeed::employee('cep-twice');
    $branch = HrSeed::branch();

    cepCreate($employee, cepFields($branch, ['gender' => 'first']));

    $refused = HrRefusals::expect(HrRefusal::ProfileExists, fn () => cepCreate($employee, cepFields($branch, ['gender' => 'second'])));

    expect($refused->field)->toBe('employee_id')
        ->and(cepProfile($employee)['gender'])->toBe('first')
        ->and(HrSeed::audit())->toHaveCount(1);

    // The backstop: a pre-check blinded by a racing create finds nothing, and
    // the primary key on employee_id maps to the very same refusal.
    app()->instance(ProfileRows::class, new class(app(TenantConnection::class)) extends ProfileRows
    {
        public function forUpdate(string $employeeId): ?object
        {
            return null;
        }
    });

    HrRefusals::expect(HrRefusal::ProfileExists, fn () => cepCreate($employee, cepFields($branch, ['gender' => 'third'])));

    expect(cepProfile($employee)['gender'])->toBe('first')
        ->and(HrSeed::audit())->toHaveCount(1);
});

it('leaves an employee with no profile a valid access employee (AC-40)', function () {
    $key = AccessSeed::permission('fixture.a');
    $cashier = AccessSeed::actorHolding('cep-cashier', [$key]);

    /** @var PermissionResolver $resolver */
    $resolver = app(PermissionResolver::class);

    expect(cepProfile($cashier))->toBeNull()
        ->and($resolver->decide($cashier, 'fixture.a', null)->allowed)->toBeTrue();
});

it('refuses missing required fields and an unknown field whole, naming fields only (AC-41, AC-42)', function () {
    $employee = HrSeed::employee('cep-bad');
    $branch = HrSeed::branch();

    $missing = HrRefusals::expect(HrRefusal::Validation, fn () => cepCreate($employee, ['branch_id' => $branch]));

    expect($missing->context['fields'])->toBe(['employment_type', 'joining_date']);

    HrRefusals::expect(HrRefusal::Validation, fn () => cepCreate($employee, cepFields($branch, ['joining_date' => '2025-02-30'])));
    HrRefusals::expect(HrRefusal::Validation, fn () => cepCreate($employee, cepFields($branch, ['employment_type' => 'volunteer'])));

    $identity = HrRefusals::expect(HrRefusal::NotUpdatableHere, fn () => cepCreate($employee, cepFields($branch, ['code' => 'X', 'status' => 'active', 'pin_hash' => 'x'])));

    expect($identity->context['fields'])->toBe(['code', 'status', 'pin_hash']);

    HrRefusals::expect(HrRefusal::Validation, fn () => cepCreate($employee, cepFields($branch, ['basic_salary' => 100])));

    expect(cepProfile($employee))->toBeNull();

    // The control: the same request without the offenders succeeds.
    cepCreate($employee, cepFields($branch, ['joining_date' => '2024-02-29']));

    expect(cepProfile($employee)['joining_date'])->toBe('2024-02-29');
});

it('requires a live, active branch, and succeeds once it is reactivated (AC-43)', function () {
    $employee = HrSeed::employee('cep-branch');
    $inactive = HrSeed::branch(false);

    HrRefusals::expect(HrRefusal::ReferenceNotFound, fn () => cepCreate($employee, cepFields(strtoupper((string) Str::ulid()))));
    HrRefusals::expect(HrRefusal::ReferenceInactive, fn () => cepCreate($employee, cepFields($inactive)));

    HrSeed::connection()->table('branches')->where('id', $inactive)->update(['is_active' => true]);
    cepCreate($employee, cepFields($inactive));

    expect(cepProfile($employee)['branch_id'])->toBe($inactive);
});

it('requires a live, active department and designation, with no cross-check between them (AC-44, D-27)', function () {
    $actor = cepActor();
    $employee = HrSeed::employee('cep-refs');
    $branch = HrSeed::branch();
    $department = HrSeed::department('D1');
    $other = HrSeed::department('D2');
    $designation = HrSeed::designation('G1', ['department_id' => $other]);
    $deleted = HrSeed::department('D3', ['deleted_at' => HrSeed::NOW]);

    HrRefusals::expect(HrRefusal::ReferenceNotFound, fn () => cepCreate($employee, cepFields($branch, ['department_id' => strtoupper((string) Str::ulid())]), $actor));
    HrRefusals::expect(HrRefusal::ReferenceNotFound, fn () => cepCreate($employee, cepFields($branch, ['department_id' => $deleted]), $actor));
    HrRefusals::expect(HrRefusal::ReferenceNotFound, fn () => cepCreate($employee, cepFields($branch, ['designation_id' => strtoupper((string) Str::ulid())]), $actor));

    // Deactivated through the very operations that deactivate them.
    $admin = HrSeed::admin('cep-admin');
    app(DeactivateDepartmentHandler::class)->handle(new DeactivateDepartment($department, $admin));
    app(DeactivateDesignationHandler::class)->handle(new DeactivateDesignation($designation, $admin));

    HrRefusals::expect(HrRefusal::ReferenceInactive, fn () => cepCreate($employee, cepFields($branch, ['department_id' => $department]), $actor));
    HrRefusals::expect(HrRefusal::ReferenceInactive, fn () => cepCreate($employee, cepFields($branch, ['designation_id' => $designation]), $actor));

    expect(cepProfile($employee))->toBeNull();

    // An active department whose designation belongs to another one is accepted (D-27).
    $active = HrSeed::designation('G2', ['department_id' => $other]);
    cepCreate($employee, cepFields($branch, ['department_id' => $other, 'designation_id' => $active]), $actor);
    $second = HrSeed::employee('cep-refs-2');
    cepCreate($second, cepFields($branch, ['department_id' => HrSeed::department('D4'), 'designation_id' => $active]), $actor);

    expect(cepProfile($employee)['designation_id'])->toBe($active)
        ->and(cepProfile($second)['designation_id'])->toBe($active);
});

it('walks the reporting line: three people accepted, a suspended or profile-less manager accepted (AC-45)', function () {
    $branch = HrSeed::branch();
    $boss = HrSeed::employee('cep-boss', ['status' => 'suspended']);
    $mid = HrSeed::employee('cep-mid');
    $leaf = HrSeed::employee('cep-leaf');

    // The manager has no profile at all, and is suspended: both accepted (D-23).
    cepCreate($mid, cepFields($branch, ['reports_to_employee_id' => $boss]));
    cepCreate($leaf, cepFields($branch, ['reports_to_employee_id' => $mid]));

    expect(cepProfile($leaf)['reports_to_employee_id'])->toBe($mid)
        ->and(cepProfile($mid)['reports_to_employee_id'])->toBe($boss);
});

it('refuses a loop, a self-report, an absent manager and a line longer than fifty (AC-45)', function () {
    $branch = HrSeed::branch();
    $a = HrSeed::employee('cep-a');
    $b = HrSeed::employee('cep-b');

    // b reports to a: a profile for a that reports to b closes the loop.
    HrSeed::profile($b, ['branch_id' => $branch, 'reports_to_employee_id' => $a]);

    HrRefusals::expect(HrRefusal::Cycle, fn () => cepCreate($a, cepFields($branch, ['reports_to_employee_id' => $b])));
    HrRefusals::expect(HrRefusal::SelfReference, fn () => cepCreate($a, cepFields($branch, ['reports_to_employee_id' => $a])));
    HrRefusals::expect(HrRefusal::ReferenceNotFound, fn () => cepCreate($a, cepFields($branch, ['reports_to_employee_id' => strtoupper((string) Str::ulid())])));
    HrRefusals::expect(HrRefusal::ReferenceNotFound, fn () => cepCreate($a, cepFields($branch, ['reports_to_employee_id' => HrSeed::employee('cep-gone', ['deleted_at' => HrSeed::NOW])])));

    expect(cepProfile($a))->toBeNull();

    // A chain of 51 profiles is refused from its head, 50 are accepted.
    $chain = [];

    for ($i = 1; $i <= 51; $i++) {
        $chain[$i] = HrSeed::employee("cep-c{$i}");
    }

    for ($i = 1; $i <= 51; $i++) {
        HrSeed::profile($chain[$i], ['branch_id' => $branch, 'reports_to_employee_id' => $chain[$i + 1] ?? null]);
    }

    $x = HrSeed::employee('cep-x');

    HrRefusals::expect(HrRefusal::DepthExceeded, fn () => cepCreate($x, cepFields($branch, ['reports_to_employee_id' => $chain[1]])));

    // The control: one step shorter is accepted.
    cepCreate($x, cepFields($branch, ['reports_to_employee_id' => $chain[2]]));

    expect(cepProfile($x)['reports_to_employee_id'])->toBe($chain[2]);
});

it('checks the date order, naming the pair, and accepts equal dates; the clock bounds dob (AC-46)', function () {
    $employee = HrSeed::employee('cep-dates');
    $branch = HrSeed::branch();

    $refused = HrRefusals::expect(HrRefusal::DateOrder, fn () => cepCreate($employee, cepFields($branch, ['confirmation_date' => '2023-12-31'])));

    expect($refused->context)->toBe(['earlier' => 'joining_date', 'later' => 'confirmation_date']);

    // The frozen clock is 2026-11-11: dob tomorrow is refused, today accepted.
    HrRefusals::expect(HrRefusal::Validation, fn () => cepCreate($employee, cepFields($branch, ['dob' => '2026-11-12'])));

    cepCreate($employee, cepFields($branch, ['confirmation_date' => '2024-01-01', 'dob' => '2026-11-11']));

    expect(cepProfile($employee)['confirmation_date'])->toBe('2024-01-01');
});

it('accepts the two object shapes and refuses a malformed one (AC-47)', function () {
    $branch = HrSeed::branch();
    $good = HrSeed::employee('cep-shape');

    cepCreate($good, cepFields($branch, [
        'emergency_contact' => ['name' => 'Kim', 'phone' => '0771234567'],
        'address' => ['line1' => '1 Road', 'country' => 'LK'],
        'work_email' => ' Kim@Example.com ',
    ]));

    $row = cepProfile($good);

    expect(json_decode((string) $row['emergency_contact'], true))->toBe(['name' => 'Kim', 'phone' => '0771234567'])
        ->and(json_decode((string) $row['address'], true))->toBe(['line1' => '1 Road', 'country' => 'LK'])
        ->and($row['work_email'])->toBe('Kim@Example.com');

    $bad = HrSeed::employee('cep-shape-bad');

    HrRefusals::expect(HrRefusal::Validation, fn () => cepCreate($bad, cepFields($branch, ['emergency_contact' => ['name' => 'Kim']])));
    HrRefusals::expect(HrRefusal::Validation, fn () => cepCreate($bad, cepFields($branch, ['address' => ['line1' => 'x', 'planet' => 'y']])));
    HrRefusals::expect(HrRefusal::Validation, fn () => cepCreate($bad, cepFields($branch, ['work_email' => 'not an email'])));

    expect(cepProfile($bad))->toBeNull();
});

it('masks every supplied sensitive value in the audit row and shows null for the rest (AC-60)', function () {
    $employee = HrSeed::employee('cep-audit');
    $branch = HrSeed::branch();

    cepCreate($employee, cepFields($branch, ['nic' => CEP_NIC, 'phone' => CEP_PHONE, 'address' => ['line1' => 'SENTINEL-ADDR-1PQ9'], 'gender' => 'F']));

    $row = HrSeed::connection()->table('audit_logs')->first();
    $audit = HrSeed::onlyAuditRow();

    expect($audit['before'])->toBeNull()
        ->and($audit['after']['nic'])->toBe('[redacted]')
        ->and($audit['after']['phone'])->toBe('[redacted]')
        ->and($audit['after']['address'])->toBe('[redacted]')
        ->and($audit['after']['gender'])->toBe('[redacted]')
        // Not supplied: null, never a marker claiming a value exists.
        ->and($audit['after']['passport_no'])->toBeNull()
        ->and($audit['after']['notes'])->toBeNull()
        // The directory fields carry their real values.
        ->and($audit['after']['branch_id'])->toBe($branch)
        ->and($audit['after']['employment_type'])->toBe('permanent')
        ->and($audit['changed_fields'])->toContain('nic', 'phone', 'address', 'branch_id');

    // Whole row, every column: no sentinel anywhere.
    $everything = (string) json_encode((array) $row);

    expect($everything)->not->toContain(CEP_NIC);
    expect($everything)->not->toContain(CEP_PHONE);
    expect($everything)->not->toContain('SENTINEL-ADDR-1PQ9');
});

it('never puts a submitted value in a refusal message (AC-59 sink 3)', function () {
    $employee = HrSeed::employee('cep-leak');
    $branch = HrSeed::branch();

    $messages = [];

    $attempts = [
        cepFields($branch, ['nic' => CEP_NIC, 'confirmation_date' => '2023-01-01']),
        cepFields($branch, ['nic' => CEP_NIC, 'phone' => CEP_PHONE, 'work_email' => CEP_NIC]),
        cepFields($branch, ['nic' => CEP_NIC, 'department_id' => CEP_NIC]),
        cepFields($branch, ['nic' => CEP_NIC, 'employment_type' => CEP_PHONE]),
        cepFields($branch, ['nic' => CEP_NIC, 'dob' => CEP_PHONE]),
        cepFields($branch, ['nic' => CEP_NIC, CEP_PHONE => 'x']),
    ];

    foreach ($attempts as $fields) {
        $refused = HrRefusals::capture(fn () => cepCreate($employee, $fields));
        $messages[] = $refused->getMessage().json_encode($refused->context).($refused->field ?? '');
    }

    expect(count($messages))->toBe(6);

    foreach ($messages as $message) {
        expect($message)->not->toContain(CEP_NIC);
        expect($message)->not->toContain(CEP_PHONE);
    }
});

it('refuses a caller who lacks the manage key, before any state is read (AC-14)', function () {
    $employee = HrSeed::employee('cep-nokey');
    $branch = HrSeed::branch();
    $viewer = HrSeed::actor('cep-viewer', HrPermissions::EMPLOYEES_VIEW, HrPermissions::EMPLOYEES_VIEW_SENSITIVE);

    HrRefusals::expect(HrRefusal::NotPermitted, fn () => cepCreate($employee, cepFields($branch), $viewer));

    expect(cepProfile($employee))->toBeNull();
});
