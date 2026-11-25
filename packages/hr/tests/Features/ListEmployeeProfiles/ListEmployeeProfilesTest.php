<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Features\ListEmployeeProfiles;

use Flexipos\Access\Features\GetEmployee\GetEmployee;
use Flexipos\Access\Features\GetEmployee\GetEmployeeHandler;
use Flexipos\Access\Features\ListEmployees\ListEmployees;
use Flexipos\Access\Features\ListEmployees\ListEmployeesHandler;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Features\ListEmployeeProfiles\ListEmployeeProfiles;
use Flexipos\Hr\Features\ListEmployeeProfiles\ListEmployeeProfilesHandler;
use Flexipos\Hr\Profiles\ProfileFields;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Support\Cursor;
use Flexipos\Hr\Support\Page;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 plan step 17 - ListEmployeeProfiles (AC-50, AC-51, AC-55, AC-104)
|--------------------------------------------------------------------------
|
| The directory list: exactly the thirteen directory keys, never a
| sensitive or internal key (not even as null), each filter narrowing, a
| sensitive filter refused by name before any statement and without the
| value, and T-010's own employee reads unchanged by the existence of HR rows.
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/hr-fixture.php';

const LEP_DIRECTORY_KEYS = [
    'employee_id', 'code', 'first_name', 'last_name', 'display_name', 'status', 'branch_id', 'department_id',
    'designation_id', 'reports_to_employee_id', 'employment_type', 'joining_date', 'work_email',
];

const LEP_SENTINEL = 'SENTINEL-NIC-LIST9Z8Y7X';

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

function lepViewer(): string
{
    $id = HrSeed::connection()->table('employees')->where('code', 'lep-viewer')->value('id');

    return $id !== null ? (string) $id : HrSeed::actor('lep-viewer', HrPermissions::EMPLOYEES_VIEW);
}

/**
 * @param  array<array-key, mixed>  $filters
 */
function lepList(array $filters = [], mixed $size = null, mixed $cursor = null, ?string $actor = null): Page
{
    return app(ListEmployeeProfilesHandler::class)->handle(new ListEmployeeProfiles($filters, $size, $cursor, $actor ?? lepViewer()));
}

/**
 * @param  array<array-key, mixed>  $filters
 * @return list<string>
 */
function lepCodes(array $filters = []): array
{
    return array_column(lepList($filters)->items, 'code');
}

it('returns exactly the thirteen directory keys for each live employee with a profile, by code (AC-50)', function () {
    $branch = HrSeed::branch();
    $department = HrSeed::department('D1');
    $b = HrSeed::employee('B-2', ['first_name' => 'Bea', 'last_name' => 'Ray', 'display_name' => 'Bea R']);
    $a = HrSeed::employee('A-1');
    HrSeed::employee('NOPROFILE');
    $gone = HrSeed::employee('GONE', ['deleted_at' => HrSeed::NOW]);

    HrSeed::profile($b, ['branch_id' => $branch, 'department_id' => $department, 'work_email' => 'bea@example.com', 'nic' => LEP_SENTINEL, 'notes' => LEP_SENTINEL, 'created_by' => $a]);
    HrSeed::profile($a);
    HrSeed::profile($gone);

    $page = lepList();

    expect(array_column($page->items, 'code'))->toBe(['A-1', 'B-2'])
        ->and($page->nextCursor)->toBeNull();

    foreach ($page->items as $item) {
        expect(array_keys($item))->toBe(LEP_DIRECTORY_KEYS);
    }

    expect($page->items[1])->toMatchArray([
        'employee_id' => $b,
        'first_name' => 'Bea',
        'last_name' => 'Ray',
        'display_name' => 'Bea R',
        'status' => 'active',
        'branch_id' => $branch,
        'department_id' => $department,
        'employment_type' => 'permanent',
        'joining_date' => '2024-01-01',
        'work_email' => 'bea@example.com',
    ]);

    // No sensitive or internal key, not even as null, and no access secret.
    $keys = array_keys($page->items[1]);

    foreach ([...ProfileFields::SENSITIVE, ...ProfileFields::INTERNAL, 'pin_hash', 'pin_failed_attempts', 'pin_locked_until', 'perm_version', 'user_id'] as $forbidden) {
        expect($keys)->not->toContain($forbidden);
    }

    expect((string) json_encode($page->items))->not->toContain(LEP_SENTINEL);
});

it('narrows by each permitted filter and returns the intersection of a combination (AC-51)', function () {
    $branchA = HrSeed::branch();
    $branchB = HrSeed::branch();
    $dep = HrSeed::department('D1');
    $designation = HrSeed::designation('G1');
    $boss = HrSeed::employee('E-BOSS', ['first_name' => 'Zed']);
    $e1 = HrSeed::employee('E-1', ['first_name' => 'Alice', 'display_name' => 'Alice One', 'status' => 'active']);
    $e2 = HrSeed::employee('E-2', ['first_name' => 'Bob', 'display_name' => 'Bob Two', 'status' => 'suspended']);
    $e3 = HrSeed::employee('E-3', ['first_name' => 'Carol', 'last_name' => 'ALICEWORTH', 'display_name' => 'Carol Three', 'status' => 'active']);

    HrSeed::profile($boss, ['branch_id' => $branchA]);
    HrSeed::profile($e1, ['branch_id' => $branchA, 'department_id' => $dep, 'designation_id' => $designation, 'reports_to_employee_id' => $boss, 'employment_type' => 'contract']);
    HrSeed::profile($e2, ['branch_id' => $branchB, 'department_id' => $dep, 'reports_to_employee_id' => $boss]);
    HrSeed::profile($e3, ['branch_id' => $branchA, 'employment_type' => 'contract']);

    expect(lepCodes(['branch_id' => $branchA]))->toBe(['E-1', 'E-3', 'E-BOSS'])
        ->and(lepCodes(['branch_id' => $branchB]))->toBe(['E-2'])
        ->and(lepCodes(['department_id' => $dep]))->toBe(['E-1', 'E-2'])
        ->and(lepCodes(['designation_id' => $designation]))->toBe(['E-1'])
        ->and(lepCodes(['reports_to_employee_id' => $boss]))->toBe(['E-1', 'E-2'])
        ->and(lepCodes(['employment_type' => 'contract']))->toBe(['E-1', 'E-3'])
        ->and(lepCodes(['status' => 'suspended']))->toBe(['E-2'])
        // name: display_name, first_name, last_name and code, case-insensitive
        ->and(lepCodes(['name' => 'alice']))->toBe(['E-1', 'E-3'])
        ->and(lepCodes(['name' => 'e-2']))->toBe(['E-2'])
        ->and(lepCodes(['name' => 'THREE']))->toBe(['E-3'])
        // intersections
        ->and(lepCodes(['branch_id' => $branchA, 'employment_type' => 'contract']))->toBe(['E-1', 'E-3'])
        ->and(lepCodes(['branch_id' => $branchA, 'department_id' => $dep, 'name' => 'alice']))->toBe(['E-1'])
        ->and(lepCodes(['branch_id' => $branchB, 'status' => 'active']))->toBe([])
        // the unfiltered baseline, so each narrowing above is a narrowing
        ->and(lepCodes())->toBe(['E-1', 'E-2', 'E-3', 'E-BOSS']);
});

it('takes % and _ literally in the name filter', function () {
    $a = HrSeed::employee('PCT', ['first_name' => '100%']);
    $b = HrSeed::employee('ZZZ', ['first_name' => '1000']);
    HrSeed::profile($a);
    HrSeed::profile($b);

    expect(lepCodes(['name' => '100%']))->toBe(['PCT'])
        ->and(lepCodes(['name' => '1_0']))->toBe([]);
});

it('refuses a filter over a sensitive field by name, before any HR statement, never echoing the value (AC-51, AC-59 sink 6)', function () {
    $employee = HrSeed::employee('FLT');
    HrSeed::profile($employee, ['nic' => LEP_SENTINEL]);
    $actor = lepViewer();

    $hits = 0;
    HrSeed::connection()->listen(static function ($query) use (&$hits): void {
        if (preg_match('/employee_profiles|display_name/', $query->sql) === 1) {
            $hits++;
        }
    });

    foreach (['nic', 'dob', 'phone', 'passport_no', 'notes', 'address', 'personal_email'] as $field) {
        $hits = 0;
        $refused = HrRefusals::expect(HrRefusal::Validation, fn () => lepList([$field => LEP_SENTINEL], null, null, $actor), $field);

        expect($refused->getMessage())->toContain($field);
        expect($refused->getMessage())->not->toContain(LEP_SENTINEL);
        expect(json_encode($refused->context))->not->toContain(LEP_SENTINEL);

        // Whatever the permission check read, no HR table and no identity page was read.
        expect($hits)->toBe(0);
    }

    // A sort, and a sensitive term inside the name, are not filters either.
    HrRefusals::expect(HrRefusal::Validation, fn () => lepList(['sort' => 'nic'], null, null, $actor));
    expect(lepCodes(['name' => LEP_SENTINEL]))->toBe([]);

    // The control: the same request with a permitted filter succeeds.
    expect(lepCodes(['name' => 'FLT']))->toBe(['FLT']);
});

it('refuses a bad status, a bad employment type and a page size or cursor smuggled into the filters (AC-51)', function () {
    HrRefusals::expect(HrRefusal::Validation, fn () => lepList(['status' => 'retired']));
    HrRefusals::expect(HrRefusal::Validation, fn () => lepList(['employment_type' => 'volunteer']));
    HrRefusals::expect(HrRefusal::Validation, fn () => lepList(['branch_id' => 'not-a-ulid']));
    HrRefusals::expect(HrRefusal::Validation, fn () => lepList(['page_size' => 5]));
    HrRefusals::expect(HrRefusal::Validation, fn () => lepList(['cursor' => 'x']));
});

it('pages by code with a cursor round trip, refuses a bad size and a bad or foreign cursor (AC-50, AC-104)', function () {
    foreach (['P-1', 'P-2', 'P-3'] as $code) {
        HrSeed::profile(HrSeed::employee($code));
    }

    $first = lepList([], 2);

    expect(array_column($first->items, 'code'))->toBe(['P-1', 'P-2'])
        ->and($first->nextCursor)->not->toBeNull();

    $second = lepList([], 2, $first->nextCursor);

    expect(array_column($second->items, 'code'))->toBe(['P-3'])
        ->and($second->nextCursor)->toBeNull();

    // Filters travel with each page: the cursor is a position, not a query.
    expect(array_column(lepList(['name' => 'P-'], 1, $first->nextCursor)->items, 'code'))->toBe(['P-3']);

    foreach ([[0], [201], ['50'], [-1], [1.5], [true]] as [$size]) {
        HrRefusals::expect(HrRefusal::PageSizeInvalid, fn () => lepList([], $size), var_export($size, true));
    }

    expect(count(lepList([], 200)->items))->toBe(3);

    foreach (['garbage', '', 5, Cursor::encode('departments', ['P-1', 'X']), Cursor::encode('employee_profiles', ['P-1'])] as $cursor) {
        HrRefusals::expect(HrRefusal::CursorInvalid, fn () => lepList([], 2, $cursor), var_export($cursor, true));
    }
});

it('needs the view key, and the sensitive key alone is not enough (AC-14, AC-53)', function () {
    $sensitiveOnly = HrSeed::actor('lep-sens', HrPermissions::EMPLOYEES_VIEW_SENSITIVE);
    $manageOnly = HrSeed::actor('lep-manage', HrPermissions::EMPLOYEES_MANAGE);

    HrRefusals::expect(HrRefusal::NotPermitted, fn () => lepList([], null, null, $sensitiveOnly));
    HrRefusals::expect(HrRefusal::NotPermitted, fn () => lepList([], null, null, $manageOnly));
});

it('writes no audit row for a list, whatever the actor holds (AC-90)', function () {
    HrSeed::profile(HrSeed::employee('NOAUD'));
    $all = HrSeed::admin('lep-admin');

    lepList([], null, null, $all);

    expect(HrSeed::audit())->toBe([]);
});

it('leaves the T-010 employee list and detail exactly as they were once HR rows exist (AC-55)', function () {
    $a = HrSeed::employee('T10-A', ['first_name' => 'Ann']);
    $b = HrSeed::employee('T10-B');

    $capture = static function () use ($a, $b): string {
        $list = app(ListEmployeesHandler::class)->handle(new ListEmployees);

        return serialize([$list, app(GetEmployeeHandler::class)->handle(new GetEmployee($a)), app(GetEmployeeHandler::class)->handle(new GetEmployee($b))]);
    };

    $before = $capture();

    $department = HrSeed::department('D1');
    HrSeed::profile($a, ['department_id' => $department, 'nic' => LEP_SENTINEL, 'reports_to_employee_id' => $b]);
    HrSeed::profile($b);

    $after = $capture();

    expect($after)->toBe($before)
        ->and($after)->not->toContain(LEP_SENTINEL)
        ->and(strlen($before))->toBeGreaterThan(100);
});
