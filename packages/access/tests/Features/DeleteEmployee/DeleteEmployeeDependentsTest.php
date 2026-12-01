<?php

declare(strict_types=1);

namespace Flexipos\Access\Tests\Features\DeleteEmployee;

use Flexipos\Access\Exceptions\AccessRefused;
use Flexipos\Access\Features\ChangeEmployeeStatus\ChangeEmployeeStatus;
use Flexipos\Access\Features\ChangeEmployeeStatus\ChangeEmployeeStatusHandler;
use Flexipos\Access\Features\DeleteEmployee\DeleteEmployee;
use Flexipos\Access\Features\DeleteEmployee\DeleteEmployeeHandler;
use Flexipos\Access\Support\AuditWriter;
use Flexipos\Access\Support\EmployeeDependentsCensus;
use Flexipos\Access\Support\EmployeeLookup;
use Flexipos\Access\Support\EmployeeStatus;
use Flexipos\Access\Support\LastOwner;
use Flexipos\Access\Support\TenantConnection;
use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Access\Tests\Support\FakeEmployeeDependents;
use Flexipos\Access\Tests\Support\FixtureEmployeeDependentsProvider;
use Flexipos\Contracts\Access\RefusalReason;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Foundation\Application;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 step 18 - the employee delete is guarded by who still depends on
| the employee (AC-85, D-35, D-43, D-58)
|--------------------------------------------------------------------------
|
| A NEW file: T-010's `DeleteEmployeeTest` is not edited (Q-2).
|
| Access cannot name HR, so the guard is proved against a stand-in provider
| that declares one dependents answer; HR's own answers, and the delete
| through them, are proved in HR's tests, and the HTTP body in the host's.
|
| What each refusal must leave behind is the point: no `deleted_at`, no
| version bump, no audit row, no `updated_by`. A guard that ran after the
| update would still refuse and would still have changed the row.
*/

uses(TestCase::class);

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');
});

afterEach(function () {
    FakeEmployeeDependents::$kinds = [];
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

function depDelete(string $employeeId, ?string $actor = null): void
{
    /** @var DeleteEmployeeHandler $handler */
    $handler = app(DeleteEmployeeHandler::class);

    $handler->handle(new DeleteEmployee($employeeId, $actor));
}

function depAuditCount(): int
{
    return AccessSeed::connection()->table('audit_logs')->count();
}

/**
 * @return array<string, mixed>
 */
function depRow(string $id): array
{
    return (array) AccessSeed::employeeRow($id);
}

it('refuses has_dependents with the kind in the detail and changes nothing (AC-85)', function (array $kinds) {
    $employee = AccessSeed::employee('DEP-1');
    $actor = AccessSeed::employee('DEP-ACTOR');
    FixtureEmployeeDependentsProvider::answering(app(), $kinds);

    $rowBefore = depRow($employee);
    $auditBefore = depAuditCount();

    try {
        depDelete($employee, $actor);

        expect(false)->toBeTrue('the delete was accepted');
    } catch (AccessRefused $refused) {
        expect($refused->reason)->toBe(RefusalReason::HasDependents)
            ->and($refused->detail)->toBe($kinds)
            // Kinds only: neither the message nor the detail names an id.
            ->and($refused->getMessage())->not->toContain($employee)
            ->and($refused->getMessage())->not->toContain($actor)
            ->and(implode(' ', $refused->detail))->not->toContain($employee);
    }

    // Nothing changed: not the row (deleted_at, version, updated_by), not the audit log.
    expect(depRow($employee))->toBe($rowBefore)
        ->and(depRow($employee)['deleted_at'])->toBeNull()
        ->and(depAuditCount())->toBe($auditBefore)
        ->and(FakeEmployeeDependents::$asked)->toBe([$employee]);
})->with([
    'a department head' => [['department_head']],
    'direct reports' => [['direct_reports']],
    'both' => [['department_head', 'direct_reports']],
]);

it('succeeds once the cause is removed, with the same request (the control, AC-20)', function () {
    $employee = AccessSeed::employee('DEP-2');
    FixtureEmployeeDependentsProvider::answering(app(), ['department_head']);

    try {
        depDelete($employee);

        expect(false)->toBeTrue('the delete was accepted');
    } catch (AccessRefused $refused) {
        expect($refused->reason)->toBe(RefusalReason::HasDependents);
    }

    // The head is cleared, or the reports moved: the guard now answers none.
    FakeEmployeeDependents::$kinds = [];

    depDelete($employee);

    expect(depRow($employee)['deleted_at'])->not->toBeNull()
        ->and((int) depRow($employee)['perm_version'])->toBe(2)
        ->and(depAuditCount())->toBe(1);
});

it('does not block a status change, not even to terminated (AC-85)', function () {
    $employee = AccessSeed::employee('DEP-3');
    $actor = AccessSeed::actorHolding('dep-status-actor', []);
    FixtureEmployeeDependentsProvider::answering(app(), ['department_head', 'direct_reports']);

    app(ChangeEmployeeStatusHandler::class)->handle(new ChangeEmployeeStatus($employee, EmployeeStatus::TERMINATED, $actor));

    expect(depRow($employee)['status'])->toBe('terminated')
        // The guard is the delete's alone: a status change never asked.
        ->and(FakeEmployeeDependents::$asked)->toBe([]);
});

it('deletes as before when no package declares a dependents answer (the none default)', function () {
    $employee = AccessSeed::employee('DEP-4');

    // An application whose providers declare nothing of the kind.
    $census = new EmployeeDependentsCensus(new class extends Application
    {
        public function __construct() {}

        /**
         * @return list<never>
         */
        public function getProviders($provider)
        {
            return [];
        }
    });

    expect($census->kindsOf($employee))->toBe([]);

    $handler = new DeleteEmployeeHandler(
        app(TenantConnection::class),
        app(RunnerClock::class),
        app(LastOwner::class),
        app(AuditWriter::class),
        $census,
    );

    $handler->handle(new DeleteEmployee($employee));

    expect(depRow($employee)['deleted_at'])->not->toBeNull();
});

it('sums the kinds of several declaring providers once each, in declaration order', function () {
    $employee = AccessSeed::employee('DEP-5');
    FixtureEmployeeDependentsProvider::answering(app(), ['direct_reports', 'department_head', 'direct_reports']);

    expect(app(EmployeeDependentsCensus::class)->kindsOf($employee))->toBe(['direct_reports', 'department_head']);
});

it('takes the employee row FOR UPDATE before it asks who depends on it', function () {
    $employee = AccessSeed::employee('DEP-6');
    $connection = AccessSeed::connection();

    $standIn = $connection->getQueryGrammar();
    $connection->setQueryGrammar(new MySqlGrammar($connection));

    try {
        $log = $connection->pretend(static function () use ($connection, $employee): void {
            try {
                EmployeeLookup::findLiveForUpdate($connection, $employee);
            } catch (AccessRefused) {
                // pretend() returns no rows: the refusal is expected.
            }

            try {
                EmployeeLookup::findLive($connection, $employee);
            } catch (AccessRefused) {
            }
        });
    } finally {
        $connection->setQueryGrammar($standIn);
    }

    $reads = array_values(array_map(static fn (array $entry): string => (string) $entry['query'], $log));

    expect($reads)->toHaveCount(2)
        ->and($reads[0])->toEndWith(' for update')
        // findLive is untouched: no lock.
        ->and($reads[1])->not->toContain('for update');
});

it('carries an empty detail on every other refusal, so a caller can tell what has none', function () {
    expect(AccessRefused::validation('x')->detail)->toBe([])
        ->and(AccessRefused::lastOwner('x')->detail)->toBe([])
        ->and(AccessRefused::hasDependents(['direct_reports'])->detail)->toBe(['direct_reports'])
        ->and(AccessRefused::hasDependents(['direct_reports'])->reason())->toBe(RefusalReason::HasDependents);
});
