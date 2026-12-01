<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Features\DeleteDepartment;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Hr\HrReferrer;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Features\CreateDepartment\CreateDepartment;
use Flexipos\Hr\Features\CreateDepartment\CreateDepartmentHandler;
use Flexipos\Hr\Features\DeactivateDepartment\DeactivateDepartment;
use Flexipos\Hr\Features\DeactivateDepartment\DeactivateDepartmentHandler;
use Flexipos\Hr\Features\DeleteDepartment\DeleteDepartment;
use Flexipos\Hr\Features\DeleteDepartment\DeleteDepartmentHandler;
use Flexipos\Hr\Features\GetDepartment\GetDepartment;
use Flexipos\Hr\Features\GetDepartment\GetDepartmentHandler;
use Flexipos\Hr\Features\ListDepartments\ListDepartments;
use Flexipos\Hr\Features\ListDepartments\ListDepartmentsHandler;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Tests\Support\FakeHrReferrers;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 plan step 11 - DeleteDepartment and the referrer census
|--------------------------------------------------------------------------
|
| AC-25, AC-86, AC-87 (departments). A live profile is a profile whose
| employee is live (D-46): the row that would turn red if the census counted
| a retained profile of a soft-deleted employee (mutation M8).
*/

uses(TestCase::class);

require_once __DIR__.'/../../Support/hr-fixture.php';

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

function deleteActor(): string
{
    return HrSeed::actor('deleter-'.uniqid(), ...HrPermissions::KEYS);
}

function deleteDepartment(string $id, string $actor): void
{
    app(DeleteDepartmentHandler::class)->handle(new DeleteDepartment($id, $actor));
}

it('soft-deletes a department with no referrer, keeps the code reserved and hides it from reads (AC-25)', function () {
    $actor = deleteActor();
    $id = HrSeed::department('D1');
    HrSeed::department('D2');

    deleteDepartment($id, $actor);

    $row = HrSeed::row('departments', $id);
    $audit = HrSeed::onlyAuditRow();

    expect($row['deleted_at'])->not->toBeNull()
        ->and($audit['action'])->toBe('department_deleted')
        ->and($audit['subject_id'])->toBe($id)
        ->and($audit['before']['deleted_at'])->toBeNull()
        ->and($audit['after']['deleted_at'])->not->toBeNull();

    // Gone from the list and the detail; the code is still reserved.
    $codes = array_column(app(ListDepartmentsHandler::class)->handle(new ListDepartments([], null, null, $actor))->items, 'code');

    expect($codes)->toBe(['D2']);

    HrRefusals::expect(HrRefusal::NotFound, fn () => app(GetDepartmentHandler::class)->handle(new GetDepartment($id, $actor)));
    HrRefusals::expect(HrRefusal::CodeInUse, fn () => app(CreateDepartmentHandler::class)->handle(new CreateDepartment(['code' => 'd1', 'name' => 'again'], $actor)));
    HrRefusals::expect(HrRefusal::NotFound, fn () => deleteDepartment($id, $actor));

    // No second audit row, and the row was never hard-deleted (AC-87).
    expect(HrSeed::audit())->toHaveCount(1)
        ->and(HrSeed::connection()->table('departments')->count())->toBe(2);
});

it('refuses while a live department has it as parent, and succeeds once the child is gone (AC-25)', function () {
    $actor = deleteActor();
    $parent = HrSeed::department('P');
    $child = HrSeed::department('C', ['parent_id' => $parent]);

    HrRefusals::expect(HrRefusal::HasChildren, fn () => deleteDepartment($parent, $actor));

    expect(HrSeed::row('departments', $parent)['deleted_at'])->toBeNull()
        ->and(HrSeed::audit())->toBe([]);

    // A soft-deleted child does not block.
    HrSeed::connection()->table('departments')->where('id', $child)->update(['deleted_at' => HrSeed::NOW]);

    deleteDepartment($parent, $actor);

    expect(HrSeed::row('departments', $parent)['deleted_at'])->not->toBeNull();
});

it('refuses while a live designation names it, and succeeds after the designation is deleted (AC-25)', function () {
    $actor = deleteActor();
    $id = HrSeed::department('D1');
    $designation = HrSeed::designation('G1', ['department_id' => $id]);

    $refused = HrRefusals::expect(HrRefusal::InUse, fn () => deleteDepartment($id, $actor));

    expect($refused->context['referrers'])->toBe(['designations' => 1]);

    HrSeed::connection()->table('designations')->where('id', $designation)->update(['deleted_at' => HrSeed::NOW]);

    deleteDepartment($id, $actor);

    expect(HrSeed::row('departments', $id)['deleted_at'])->not->toBeNull();
});

it('refuses while a live profile names it, but not for a retained profile of a soft-deleted employee (AC-25, D-46)', function () {
    $actor = deleteActor();
    $id = HrSeed::department('D1');

    $live = HrSeed::employee('live-worker');
    $gone = HrSeed::employee('gone-worker', ['deleted_at' => HrSeed::NOW]);
    HrSeed::profile($live, ['department_id' => $id]);
    HrSeed::profile($gone, ['department_id' => $id]);

    $refused = HrRefusals::expect(HrRefusal::InUse, fn () => deleteDepartment($id, $actor));

    // One live profile is counted; the retained one is not.
    expect($refused->context['referrers'])->toBe(['employee_profiles' => 1]);

    // The control: after the last live profile moves away the same delete succeeds.
    HrSeed::connection()->table('employee_profiles')->where('employee_id', $live)->update(['department_id' => null]);

    deleteDepartment($id, $actor);

    expect(HrSeed::row('departments', $id)['deleted_at'])->not->toBeNull();
});

it('does not let a retained profile of a soft-deleted employee alone block the delete (D-46, the M8 row)', function () {
    $actor = deleteActor();
    $id = HrSeed::department('D1');
    $gone = HrSeed::employee('gone-worker', ['deleted_at' => HrSeed::NOW]);
    HrSeed::profile($gone, ['department_id' => $id]);

    deleteDepartment($id, $actor);

    expect(HrSeed::row('departments', $id)['deleted_at'])->not->toBeNull();
});

it('still refuses a deactivated department that has referrers (AC-25)', function () {
    $actor = deleteActor();
    $id = HrSeed::department('D1');
    HrSeed::designation('G1', ['department_id' => $id]);

    app(DeactivateDepartmentHandler::class)->handle(new DeactivateDepartment($id, $actor));

    HrRefusals::expect(HrRefusal::InUse, fn () => deleteDepartment($id, $actor));

    expect(HrSeed::row('departments', $id)['deleted_at'])->toBeNull();
});

it('refuses when a bound referrer port reports a record, and proceeds with none bound (AC-86)', function () {
    $actor = deleteActor();
    $id = HrSeed::department('D1');
    $other = HrSeed::department('D2');

    FakeHrReferrers::bind();
    FakeHrReferrers::$departments[$id] = [new HrReferrer('expense_items.department_id', 3), new HrReferrer('payroll_runs.department_id', 0)];

    $refused = HrRefusals::expect(HrRefusal::InUse, fn () => deleteDepartment($id, $actor));

    // Zero-count kinds are left out; the row is unchanged.
    expect($refused->context['referrers'])->toBe(['expense_items.department_id' => 3])
        ->and(HrSeed::row('departments', $id)['deleted_at'])->toBeNull()
        ->and(HrSeed::audit())->toBe([]);

    // The fake knows nothing of the other department: it is deleted.
    deleteDepartment($other, $actor);

    expect(HrSeed::row('departments', $other)['deleted_at'])->not->toBeNull();
});

it('deletes with no referrer port declared at all, the none default (AC-86)', function () {
    $id = HrSeed::department('D1');

    deleteDepartment($id, deleteActor());

    expect(HrSeed::row('departments', $id)['deleted_at'])->not->toBeNull();
});

it('refuses a malformed id and finds nothing for an unknown one', function () {
    $actor = deleteActor();

    HrRefusals::expect(HrRefusal::Validation, fn () => deleteDepartment('nope', $actor));
    HrRefusals::expect(HrRefusal::NotFound, fn () => deleteDepartment(strtoupper((string) Str::ulid()), $actor));
});
