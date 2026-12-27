<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Org;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Hr\DirectReports;
use Flexipos\Contracts\Hr\OrgChart;
use Flexipos\Hr\Org\DatabaseOrgChart;
use Flexipos\Hr\Tests\Support\HrSeed;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 plan step 18 - DatabaseOrgChart (AC-82, D-18)
|--------------------------------------------------------------------------
|
| Every answer, and the flip of each when its cause is removed: clear the
| manager, soft-delete the head by a raw update. The head is not inherited,
| may be the employee asked about, and the direct-reports list is bounded at
| 1000 with a flag.
*/

uses(TestCase::class);

require_once __DIR__.'/../Support/hr-fixture.php';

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

function orgChart(): OrgChart
{
    return app(OrgChart::class);
}

function orgSoftDelete(string $table, string $key, string $id): void
{
    HrSeed::connection()->table($table)->where($key, $id)->update(['deleted_at' => HrSeed::NOW]);
}

it('is the contract HR binds to its own implementation', function () {
    expect(orgChart())->toBeInstanceOf(DatabaseOrgChart::class);
});

it('answers managerOf from the profile, and none when its cause is removed (AC-82)', function () {
    $boss = HrSeed::employee('og-boss');
    $worker = HrSeed::employee('og-worker');
    $bare = HrSeed::employee('og-bare');

    HrSeed::profile($worker, ['reports_to_employee_id' => $boss]);

    expect(orgChart()->managerOf($worker))->toBe($boss)
        // no profile: none
        ->and(orgChart()->managerOf($bare))->toBeNull()
        ->and(orgChart()->managerOf(strtoupper((string) Str::ulid())))->toBeNull();

    // The manager is soft-deleted: none.
    orgSoftDelete('employees', 'id', $boss);

    expect(orgChart()->managerOf($worker))->toBeNull();

    // The control: restoring the manager restores the answer.
    HrSeed::connection()->table('employees')->where('id', $boss)->update(['deleted_at' => null]);

    expect(orgChart()->managerOf($worker))->toBe($boss);

    // The employee is soft-deleted: none. And clearing the manager: none.
    orgSoftDelete('employees', 'id', $worker);

    expect(orgChart()->managerOf($worker))->toBeNull();

    HrSeed::connection()->table('employees')->where('id', $worker)->update(['deleted_at' => null]);
    HrSeed::connection()->table('employee_profiles')->where('employee_id', $worker)->update(['reports_to_employee_id' => null]);

    expect(orgChart()->managerOf($worker))->toBeNull();
});

it('answers departmentHeadOf for the own department only, and the head may be the employee asked about (AC-82, D-18)', function () {
    $head = HrSeed::employee('og-head');
    $member = HrSeed::employee('og-member');
    $other = HrSeed::employee('og-other');
    $noDepartment = HrSeed::employee('og-nodept');
    $noProfile = HrSeed::employee('og-noprofile');

    $parent = HrSeed::department('P', ['manager_employee_id' => $head]);
    $child = HrSeed::department('C', ['parent_id' => $parent]);

    HrSeed::profile($member, ['department_id' => $parent]);
    HrSeed::profile($head, ['department_id' => $parent]);
    HrSeed::profile($other, ['department_id' => $child]);
    HrSeed::profile($noDepartment);

    expect(orgChart()->departmentHeadOf($member))->toBe($head)
        // the head may be the employee asked about
        ->and(orgChart()->departmentHeadOf($head))->toBe($head)
        // not inherited: the child department has no head of its own
        ->and(orgChart()->departmentHeadOf($other))->toBeNull()
        ->and(orgChart()->departmentHeadOf($noDepartment))->toBeNull()
        ->and(orgChart()->departmentHeadOf($noProfile))->toBeNull();

    // Each answer flips when its cause is removed: the head is soft-deleted by a raw update.
    orgSoftDelete('employees', 'id', $head);

    expect(orgChart()->departmentHeadOf($member))->toBeNull();

    HrSeed::connection()->table('employees')->where('id', $head)->update(['deleted_at' => null]);

    expect(orgChart()->departmentHeadOf($member))->toBe($head);

    // The department is soft-deleted: none. The head is cleared: none.
    orgSoftDelete('departments', 'id', $parent);

    expect(orgChart()->departmentHeadOf($member))->toBeNull();

    HrSeed::connection()->table('departments')->where('id', $parent)->update(['deleted_at' => null, 'manager_employee_id' => null]);

    expect(orgChart()->departmentHeadOf($member))->toBeNull();

    // A suspended head is still the head (D-23).
    HrSeed::connection()->table('employees')->where('id', $head)->update(['status' => 'suspended']);
    HrSeed::connection()->table('departments')->where('id', $parent)->update(['manager_employee_id' => $head]);

    expect(orgChart()->departmentHeadOf($member))->toBe($head);

    // The employee asked about is soft-deleted: none.
    orgSoftDelete('employees', 'id', $member);

    expect(orgChart()->departmentHeadOf($member))->toBeNull();
});

it('answers departmentOf and designationOf with the id or none (AC-82)', function () {
    $worker = HrSeed::employee('og-dd');
    $bare = HrSeed::employee('og-dd-bare');
    $department = HrSeed::department('D1');
    $designation = HrSeed::designation('G1');

    HrSeed::profile($worker, ['department_id' => $department, 'designation_id' => $designation]);

    expect(orgChart()->departmentOf($worker))->toBe($department)
        ->and(orgChart()->designationOf($worker))->toBe($designation)
        ->and(orgChart()->departmentOf($bare))->toBeNull()
        ->and(orgChart()->designationOf($bare))->toBeNull();

    HrSeed::connection()->table('employee_profiles')->where('employee_id', $worker)->update(['department_id' => null, 'designation_id' => null]);

    expect(orgChart()->departmentOf($worker))->toBeNull()
        ->and(orgChart()->designationOf($worker))->toBeNull();
});

it('answers isLiveDepartment and isLiveDesignation, false for a soft-deleted or unknown row (AC-82)', function () {
    $department = HrSeed::department('D1');
    $designation = HrSeed::designation('G1');
    $inactive = HrSeed::department('D2', ['is_active' => false]);

    expect(orgChart()->isLiveDepartment($department))->toBeTrue()
        ->and(orgChart()->isLiveDesignation($designation))->toBeTrue()
        // inactive is not deleted
        ->and(orgChart()->isLiveDepartment($inactive))->toBeTrue()
        ->and(orgChart()->isLiveDepartment(strtoupper((string) Str::ulid())))->toBeFalse();

    orgSoftDelete('departments', 'id', $department);
    orgSoftDelete('designations', 'id', $designation);

    expect(orgChart()->isLiveDepartment($department))->toBeFalse()
        ->and(orgChart()->isLiveDesignation($designation))->toBeFalse();
});

it('lists the live direct reports in id order, truncated at 1000 with a flag (AC-82)', function () {
    $boss = HrSeed::employee('og-many-boss');
    $branch = HrSeed::branch();
    $connection = HrSeed::connection();
    $now = HrSeed::NOW;

    $ids = [];
    $employees = [];
    $profiles = [];

    for ($i = 0; $i < 1004; $i++) {
        $id = strtoupper((string) Str::ulid());
        $deleted = $i >= 1001;

        // The last three are soft-deleted employees whose profiles remain.
        $employees[] = ['id' => $id, 'code' => sprintf('R%05d', $i), 'first_name' => 'r', 'display_name' => 'r', 'status' => 'active', 'perm_version' => 1, 'created_at' => $now, 'updated_at' => $now, 'deleted_at' => $deleted ? $now : null];
        $profiles[] = ['employee_id' => $id, 'branch_id' => $branch, 'employment_type' => 'permanent', 'joining_date' => '2024-01-01', 'reports_to_employee_id' => $boss, 'created_at' => $now, 'updated_at' => $now];

        if (! $deleted) {
            $ids[] = $id;
        }
    }

    foreach (array_chunk($employees, 100) as $part) {
        $connection->table('employees')->insert($part);
    }

    foreach (array_chunk($profiles, 100) as $part) {
        $connection->table('employee_profiles')->insert($part);
    }

    sort($ids);

    $reports = orgChart()->directReportsOf($boss);

    fwrite(STDOUT, "\ndirectReportsOf: 1001 live reports and 3 soft-deleted: ".count($reports->ids).' returned, truncated='.var_export($reports->truncated, true)."\n");

    expect($reports->truncated)->toBeTrue()
        ->and($reports->ids)->toBe(array_slice($ids, 0, DirectReports::MAXIMUM))
        ->and(count($reports->ids))->toBe(1000);

    // One fewer live report: exactly 1000, not truncated.
    $connection->table('employees')->where('id', $ids[1000])->update(['deleted_at' => $now]);

    $exact = orgChart()->directReportsOf($boss);

    expect($exact->truncated)->toBeFalse()
        ->and(count($exact->ids))->toBe(1000)
        ->and($exact->ids)->toBe(array_slice($ids, 0, 1000));

    // No reports at all: empty, not truncated.
    $none = orgChart()->directReportsOf(HrSeed::employee('og-lonely'));

    expect($none->ids)->toBe([])
        ->and($none->truncated)->toBeFalse();
});
