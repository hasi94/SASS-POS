<?php

declare(strict_types=1);

namespace Flexipos\Access\Tests\Support;

use Flexipos\Access\Features\AssignRole\AssignRole;
use Flexipos\Access\Features\AssignRole\AssignRoleHandler;
use Flexipos\Access\Features\ChangeEmployeeStatus\ChangeEmployeeStatus;
use Flexipos\Access\Features\ChangeEmployeeStatus\ChangeEmployeeStatusHandler;
use Flexipos\Access\Features\CreateEmployee\CreateEmployee;
use Flexipos\Access\Features\CreateEmployee\CreateEmployeeHandler;
use Flexipos\Access\Features\DeleteEmployee\DeleteEmployee;
use Flexipos\Access\Features\DeleteEmployee\DeleteEmployeeHandler;
use Flexipos\Access\Features\UpdateEmployee\UpdateEmployee;
use Flexipos\Access\Features\UpdateEmployee\UpdateEmployeeHandler;
use Flexipos\Access\Support\ClientIp;
use Flexipos\Access\Support\EmployeeStatus;
use Flexipos\Kernel\Schema\Support\RunnerClock;
use Illuminate\Support\Str;
use Symfony\Component\Uid\Ulid;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 step 15 - the audit writer's rows, pinned before it is edited (D-42)
|--------------------------------------------------------------------------
|
| WRITTEN AND RUN GREEN ON THE BASE, BEFORE `AuditWriter` WAS TOUCHED, and
| not edited afterwards. The plan's byte-identical clause (AC-60) rests on
| it: the writer gains a masking path for HR, and every row an existing
| access operation writes must be exactly what it was.
|
| Under a frozen clock, a fixed client address and a deterministic id
| generator it runs five operations that audit (create, update, suspend and
| delete an employee, and grant a role) and pins each FULL `audit_logs`
| row: every column, with `before`, `after` and `changed_fields` as the
| stored bytes. A whole-row comparison is the shape that notices a column
| the writer starts to fill or stops filling.
*/

uses(TestCase::class);

const CHARACTERISATION_IP = '203.0.113.7';

beforeEach(function () {
    AccessTenantFixture::boot();
    AccessTenantFixture::enter('tenant-a');

    app()->instance(RunnerClock::class, RunnerClock::fixedAt('2026-11-10 09:00:00.000'));
    app()->instance(ClientIp::class, ClientIp::fixed(CHARACTERISATION_IP));

    // Fixed ids: the n-th id a test asks for is always the same, so the
    // subject and actor ids inside the pinned rows are literals.
    $next = 0;
    Str::createUlidsUsing(static function () use (&$next): Ulid {
        $next++;

        return new Ulid('01J'.str_pad((string) $next, 23, '0', STR_PAD_LEFT));
    });
});

afterEach(function () {
    Str::createUlidsNormally();
    AccessTenantFixture::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

/**
 * Run the five operations and return the rows they wrote, every column,
 * with `ip` as hex so the expectation is printable.
 *
 * @return list<array<string, mixed>>
 */
function characterisationRows(): array
{
    $key = AccessSeed::permission('fixture.a');
    $role = AccessSeed::role('shift_lead', ['fixture.a']);
    $subject = AccessSeed::employee('subject');
    $actor = AccessSeed::actorHolding('actor', [$key]);

    $created = app(CreateEmployeeHandler::class)->handle(new CreateEmployee(
        code: 'char-new',
        firstName: 'New',
        actorId: $actor,
    ))->id;

    app(UpdateEmployeeHandler::class)->handle(new UpdateEmployee($created, ['first_name' => 'Renamed'], $actor));
    app(ChangeEmployeeStatusHandler::class)->handle(new ChangeEmployeeStatus($created, EmployeeStatus::SUSPENDED, $actor));
    app(AssignRoleHandler::class)->handle(new AssignRole($subject, $role, null, $actor));
    app(DeleteEmployeeHandler::class)->handle(new DeleteEmployee($created, $actor));

    $rows = [];

    foreach (AccessSeed::connection()->table('audit_logs')->orderBy('id')->get() as $row) {
        $row = (array) $row;
        $row['ip'] = $row['ip'] === null ? null : bin2hex((string) $row['ip']);
        $rows[] = $row;
    }

    return $rows;
}

/**
 * The pinned rows: every column, as the base writer stored it.
 *
 * @return list<array<string, mixed>>
 */
function characterisationExpected(): array
{
    $row = static fn (int $id, string $action, string $subject, ?string $before, ?string $after, string $changed): array => [
        'id' => $id,
        'actor_type' => 'employee',
        'actor_id' => '01J00000000000000000000003',
        'actor_name' => 'actor',
        'branch_id' => null,
        'module' => 'access',
        'action' => $action,
        'subject_type' => 'employee',
        'subject_id' => $subject,
        'before' => $before,
        'after' => $after,
        'changed_fields' => $changed,
        'ip' => 'cb007107',
        'user_agent' => null,
        'request_id' => null,
        'created_at' => '2026-11-10 09:00:00.000',
    ];

    return [
        $row(1, 'employee_created', '01J00000000000000000000006', null, '{"code":"char-new","user_id":null,"first_name":"New","last_name":null,"display_name":"New","status":"active"}', '["code","display_name","first_name","status"]'),
        $row(2, 'employee_updated', '01J00000000000000000000006', '{"first_name":"New"}', '{"first_name":"Renamed"}', '["first_name"]'),
        $row(3, 'employee_status_changed', '01J00000000000000000000006', '{"status":"active"}', '{"status":"suspended"}', '["status"]'),
        $row(4, 'role_assigned', '01J00000000000000000000002', null, '{"role_id":"01J00000000000000000000001","branch_id":null}', '["role_id"]'),
        $row(5, 'employee_deleted', '01J00000000000000000000006', '{"deleted_at":null}', '{"deleted_at":"2026-11-10 09:00:00.000"}', '["deleted_at"]'),
    ];
}

it('writes the same whole row for each existing audited operation as it did before the redacting path existed (AC-60)', function () {
    $rows = characterisationRows();

    expect($rows)->toHaveCount(5)
        ->and($rows)->toBe(characterisationExpected());
});
