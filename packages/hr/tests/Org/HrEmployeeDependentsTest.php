<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Org;

use Flexipos\Access\Exceptions\AccessRefused;
use Flexipos\Access\Features\ChangeEmployeeStatus\ChangeEmployeeStatus;
use Flexipos\Access\Features\ChangeEmployeeStatus\ChangeEmployeeStatusHandler;
use Flexipos\Access\Features\DeleteEmployee\DeleteEmployee;
use Flexipos\Access\Features\DeleteEmployee\DeleteEmployeeHandler;
use Flexipos\Access\Support\EmployeeStatus;
use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Contracts\Access\RefusalReason;
use Flexipos\Hr\Org\HrEmployeeDependents;
use Flexipos\Hr\Tests\Support\HrSeed;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 plan step 18 - HR's answers to access's employee delete (AC-85,
| AC-20's control, D-35, D-46)
|--------------------------------------------------------------------------
|
| The real HR implementation, reached through the real access delete: the
| provider declares it, the census sweeps it, the delete refuses
| `has_dependents` naming kinds, and nothing changes. Access's own file,
| `DeleteEmployeeDependentsTest`, proves the guard against a stand-in; this
| proves what HR answers.
|
| Mutation M11 (count reports of soft-deleted employees) turns the liveness
| row red.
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

function hrDeleteEmployee(string $employeeId): void
{
    app(DeleteEmployeeHandler::class)->handle(new DeleteEmployee($employeeId));
}

/**
 * @return list<string>
 */
function hrDependentKinds(string $employeeId): array
{
    return app(HrEmployeeDependents::class)->dependentKindsOf($employeeId);
}

function hrDeleteRefusal(string $employeeId): AccessRefused
{
    try {
        hrDeleteEmployee($employeeId);
    } catch (AccessRefused $refused) {
        return $refused;
    }

    expect(false)->toBeTrue('the delete was accepted');

    throw new \LogicException('unreachable');
}

it('refuses the delete of the head of a live department, naming the kind and no id, and changes nothing (AC-85)', function () {
    $head = HrSeed::employee('dep-head');
    HrSeed::department('D1', ['manager_employee_id' => $head]);
    $row = (array) AccessSeed::employeeRow($head);
    $audits = HrSeed::connection()->table('audit_logs')->count();

    $refused = hrDeleteRefusal($head);

    expect($refused->reason)->toBe(RefusalReason::HasDependents)
        ->and($refused->detail)->toBe(['department_head'])
        ->and($refused->getMessage())->not->toContain($head)
        ->and((array) AccessSeed::employeeRow($head))->toBe($row)
        ->and(HrSeed::connection()->table('audit_logs')->count())->toBe($audits);
});

it('refuses the delete of the manager of a live profile of a live employee (AC-85)', function () {
    $manager = HrSeed::employee('dep-manager');
    $report = HrSeed::employee('dep-report');
    HrSeed::profile($report, ['reports_to_employee_id' => $manager]);

    $refused = hrDeleteRefusal($manager);

    expect($refused->detail)->toBe(['direct_reports'])
        ->and($refused->getMessage())->not->toContain($manager)
        ->and($refused->getMessage())->not->toContain($report)
        ->and(AccessSeed::employeeRow($manager)['deleted_at'])->toBeNull();
});

it('reports both kinds when both apply, and nothing is deleted (AC-85)', function () {
    $both = HrSeed::employee('dep-both');
    $report = HrSeed::employee('dep-both-report');
    HrSeed::department('D1', ['manager_employee_id' => $both]);
    HrSeed::profile($report, ['reports_to_employee_id' => $both]);
    $version = AccessSeed::permVersion($both);

    $refused = hrDeleteRefusal($both);

    expect($refused->detail)->toBe(['department_head', 'direct_reports'])
        ->and(AccessSeed::permVersion($both))->toBe($version)
        ->and(AccessSeed::employeeRow($both)['deleted_at'])->toBeNull();
});

it('lets the same delete succeed once the head is cleared or the reports are moved (the control, AC-20)', function () {
    $head = HrSeed::employee('dep-ctl-head');
    $manager = HrSeed::employee('dep-ctl-manager');
    $other = HrSeed::employee('dep-ctl-other');
    $report = HrSeed::employee('dep-ctl-report');
    $department = HrSeed::department('D1', ['manager_employee_id' => $head]);
    HrSeed::profile($report, ['reports_to_employee_id' => $manager]);

    expect(hrDeleteRefusal($head)->detail)->toBe(['department_head'])
        ->and(hrDeleteRefusal($manager)->detail)->toBe(['direct_reports']);

    HrSeed::connection()->table('departments')->where('id', $department)->update(['manager_employee_id' => null]);
    HrSeed::connection()->table('employee_profiles')->where('employee_id', $report)->update(['reports_to_employee_id' => $other]);

    hrDeleteEmployee($head);
    hrDeleteEmployee($manager);

    expect(AccessSeed::employeeRow($head)['deleted_at'])->not->toBeNull()
        ->and(AccessSeed::employeeRow($manager)['deleted_at'])->not->toBeNull();
});

it('is not blocked by a deleted department, or by a report who is soft-deleted (D-46, M11)', function () {
    $head = HrSeed::employee('dep-d46-head');
    $manager = HrSeed::employee('dep-d46-manager');
    $gone = HrSeed::employee('dep-d46-gone', ['deleted_at' => HrSeed::NOW]);

    HrSeed::department('D1', ['manager_employee_id' => $head, 'deleted_at' => HrSeed::NOW]);
    HrSeed::profile($gone, ['reports_to_employee_id' => $manager]);

    expect(hrDependentKinds($head))->toBe([])
        ->and(hrDependentKinds($manager))->toBe([]);

    hrDeleteEmployee($head);
    hrDeleteEmployee($manager);

    expect(AccessSeed::employeeRow($manager)['deleted_at'])->not->toBeNull();
});

it('does not block a status change, including to terminated (AC-85)', function () {
    $head = HrSeed::employee('dep-status-head');
    HrSeed::department('D1', ['manager_employee_id' => $head]);
    $actor = HrSeed::admin('dep-status-admin');

    app(ChangeEmployeeStatusHandler::class)->handle(new ChangeEmployeeStatus($head, EmployeeStatus::TERMINATED, $actor));

    expect(AccessSeed::employeeRow($head)['status'])->toBe('terminated');
});

it('counts under shared locks, so a head assignment and the delete serialise (D-48 race 2, the stand-in half)', function () {
    $employee = HrSeed::employee('dep-locks');
    $connection = HrSeed::connection();

    $standIn = $connection->getQueryGrammar();
    $connection->setQueryGrammar(new MySqlGrammar($connection));

    try {
        $log = $connection->pretend(static fn (): array => hrDependentKinds($employee));
    } finally {
        $connection->setQueryGrammar($standIn);
    }

    $reads = array_values(array_filter(
        array_map(static fn (array $entry): string => (string) $entry['query'], $log),
        static fn (string $sql): bool => str_contains($sql, '`departments`') || str_contains($sql, '`employee_profiles`'),
    ));

    expect($reads)->toHaveCount(2);

    foreach ($reads as $sql) {
        expect($sql)->toEndWith(' lock in share mode');
    }
});
