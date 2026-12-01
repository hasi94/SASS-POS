<?php

declare(strict_types=1);

namespace Flexipos\Hr\Tests\Features\CreateDepartment;

use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Hr\Departments\DepartmentReferences;
use Flexipos\Hr\Departments\DepartmentRows;
use Flexipos\Hr\Exceptions\HrRefusal;
use Flexipos\Hr\Exceptions\HrRefused;
use Flexipos\Hr\Features\CreateDepartment\CreateDepartment;
use Flexipos\Hr\Features\CreateDepartment\CreateDepartmentHandler;
use Flexipos\Hr\Registry\HrPermissions;
use Flexipos\Hr\Support\TenantConnection;
use Flexipos\Hr\Tests\Support\HrRefusals;
use Flexipos\Hr\Tests\Support\HrSeed;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-038 plan step 10 - CreateDepartment (AC-15 to AC-21)
|--------------------------------------------------------------------------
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

/**
 * @param  array<array-key, mixed>  $fields
 */
function createDepartment(array $fields, ?string $actor = null): string
{
    return app(CreateDepartmentHandler::class)->handle(
        new CreateDepartment($fields, $actor ?? HrSeed::actor('creator-'.count(HrSeed::snapshot('departments')).uniqid(), HrPermissions::DEPARTMENTS_MANAGE)),
    )->departmentId;
}

it('creates an active department with the supplied fields and writes one audit row (AC-15)', function () {
    $actor = HrSeed::actor('creator', HrPermissions::DEPARTMENTS_MANAGE);
    $branch = HrSeed::branch();
    $head = HrSeed::employee('head');

    $parent = HrSeed::department('TOP');
    $id = createDepartment(['code' => 'sales', 'name' => '  Sales  ', 'parent_id' => $parent, 'manager_employee_id' => $head, 'branch_id' => $branch], $actor);

    $row = HrSeed::row('departments', $id);

    expect($row)->toMatchArray([
        'code' => 'SALES',
        'name' => 'Sales',
        'parent_id' => $parent,
        'manager_employee_id' => $head,
        'branch_id' => $branch,
        'is_active' => 1,
        'deleted_at' => null,
    ]);

    $audit = HrSeed::onlyAuditRow();

    expect($audit['module'])->toBe('hr')
        ->and($audit['action'])->toBe('department_created')
        ->and($audit['subject_type'])->toBe('department')
        ->and($audit['subject_id'])->toBe($id)
        ->and($audit['actor_id'])->toBe($actor)
        ->and($audit['before'])->toBeNull()
        ->and($audit['after']['code'])->toBe('SALES');
});

it('defaults the optional references to null (AC-15)', function () {
    $id = createDepartment(['code' => 'A1', 'name' => 'Alpha']);

    expect(HrSeed::row('departments', $id))->toMatchArray(['parent_id' => null, 'manager_employee_id' => null, 'branch_id' => null]);
});

it('refuses invalid input, naming the field, and writes nothing (AC-16, AC-17)', function (array $fields, string $field) {
    $refused = HrRefusals::expect(HrRefusal::Validation, fn () => createDepartment($fields));

    expect($refused->field === $field || in_array($field, (array) ($refused->context['fields'] ?? []), true))->toBeTrue()
        ->and(HrSeed::snapshot('departments'))->toBe([])
        ->and(HrSeed::audit())->toBe([])
        // A refusal never echoes what was sent.
        ->and($refused->getMessage())->not->toContain('SECRET');
})->with([
    'missing code' => [['name' => 'A'], 'code'],
    'missing name' => [['code' => 'A'], 'name'],
    'blank name' => [['code' => 'A', 'name' => '   '], 'name'],
    '151-char name' => [['code' => 'A', 'name' => str_repeat('n', 151)], 'name'],
    'non-string name' => [['code' => 'A', 'name' => 5], 'name'],
    'unknown field' => [['code' => 'A', 'name' => 'A', 'bad key!' => 'SECRET'], '(invalid field name)'],
    'unknown plain field' => [['code' => 'A', 'name' => 'A', 'colour' => 'SECRET'], 'colour'],
    'is_active supplied' => [['code' => 'A', 'name' => 'A', 'is_active' => false], 'is_active'],
    'code with a space' => [['code' => 'FIN 01', 'name' => 'A'], 'code'],
    'code starting with a dot' => [['code' => '.AB', 'name' => 'A'], 'code'],
    'code starting with a dash' => [['code' => '-AB', 'name' => 'A'], 'code'],
    'code with a tab' => [['code' => "A\tB", 'name' => 'A'], 'code'],
    'code with NUL' => [['code' => "A\0B", 'name' => 'A'], 'code'],
    'code with a non-ASCII letter' => [['code' => 'AÉ', 'name' => 'A'], 'code'],
    '21-char code' => [['code' => str_repeat('A', 21), 'name' => 'A'], 'code'],
    'malformed parent id' => [['code' => 'A', 'name' => 'A', 'parent_id' => 'nope'], 'parent_id'],
]);

it('accepts a 150-character name and a 20-character code (the controls of AC-16, AC-17)', function () {
    $id = createDepartment(['code' => str_repeat('a', 20), 'name' => str_repeat('n', 150)]);

    expect(HrSeed::row('departments', $id))->toMatchArray(['code' => str_repeat('A', 20)]);
});

it('refuses a code held by a live or a soft-deleted department, and accepts a fresh one (AC-17)', function () {
    HrSeed::department('LIVE1');
    HrSeed::department('GONE1', ['deleted_at' => HrSeed::NOW]);

    HrRefusals::expect(HrRefusal::CodeInUse, fn () => createDepartment(['code' => 'live1', 'name' => 'x']));
    HrRefusals::expect(HrRefusal::CodeInUse, fn () => createDepartment(['code' => 'GONE1', 'name' => 'x']));

    expect(HrSeed::snapshot('departments'))->toHaveCount(2);

    createDepartment(['code' => 'FRESH1', 'name' => 'x']);

    expect(HrSeed::snapshot('departments'))->toHaveCount(3);
});

it('maps the unique index to code_in_use when a racing pre-check sees nothing (the backstop)', function () {
    HrSeed::department('RACE1');

    // A pre-check blind to the winner, as a concurrent create would leave it.
    app()->bind(DepartmentRows::class, fn () => new class(app(TenantConnection::class)) extends DepartmentRows
    {
        public function byCodeSharedLock(string $code): ?object
        {
            return null;
        }
    });

    HrRefusals::expect(HrRefusal::CodeInUse, fn () => createDepartment(['code' => 'race1', 'name' => 'x']));

    expect(HrSeed::snapshot('departments'))->toHaveCount(1)
        ->and(HrSeed::audit())->toBe([]);
});

it('refuses a name already used by a live sibling, case-insensitively after trimming (AC-18)', function () {
    $top = HrSeed::department('TOP', ['name' => 'Sales']);
    $other = HrSeed::department('OTH');
    HrSeed::department('GONE', ['name' => 'Ops', 'deleted_at' => HrSeed::NOW]);

    HrRefusals::expect(HrRefusal::NameInUse, fn () => createDepartment(['code' => 'N1', 'name' => ' sales ']));

    // The same name under another parent is accepted, a soft-deleted
    // department's name is free, and a child of the same name is a different group.
    createDepartment(['code' => 'N2', 'name' => 'Sales', 'parent_id' => $other]);
    createDepartment(['code' => 'N3', 'name' => 'Ops']);
    createDepartment(['code' => 'N4', 'name' => 'Sales', 'parent_id' => $top]);

    HrRefusals::expect(HrRefusal::NameInUse, fn () => createDepartment(['code' => 'N5', 'name' => 'SALES', 'parent_id' => $other]));
});

it('checks the parent in AC-19 order (AC-19)', function () {
    $inactive = HrSeed::department('INACT', ['is_active' => false]);
    $deleted = HrSeed::department('DEL', ['deleted_at' => HrSeed::NOW]);

    HrRefusals::expect(HrRefusal::ReferenceNotFound, fn () => createDepartment(['code' => 'P1', 'name' => 'x', 'parent_id' => strtoupper((string) Str::ulid())]));
    HrRefusals::expect(HrRefusal::ReferenceNotFound, fn () => createDepartment(['code' => 'P2', 'name' => 'x', 'parent_id' => $deleted]));
    HrRefusals::expect(HrRefusal::ReferenceInactive, fn () => createDepartment(['code' => 'P3', 'name' => 'x', 'parent_id' => $inactive]));

    expect(HrSeed::snapshot('departments'))->toHaveCount(2);
});

it('accepts a tree of exactly ten levels and refuses an eleventh (the control of AC-19)', function () {
    $parent = null;
    $ids = [];

    for ($level = 1; $level <= 9; $level++) {
        $parent = HrSeed::department('L'.$level, ['parent_id' => $parent]);
        $ids[$level] = $parent;
    }

    $tenth = createDepartment(['code' => 'L10', 'name' => 'ten', 'parent_id' => $ids[9]]);

    expect(HrSeed::row('departments', $tenth))->not->toBeNull();

    HrRefusals::expect(HrRefusal::DepthExceeded, fn () => createDepartment(['code' => 'L11', 'name' => 'eleven', 'parent_id' => $tenth]));

    expect(HrSeed::snapshot('departments'))->toHaveCount(10);
});

it('requires a live head, accepts a suspended one and lets one employee head two departments (AC-20)', function () {
    $ghost = HrSeed::employee('ghost', ['deleted_at' => HrSeed::NOW]);
    $suspended = HrSeed::employee('susp', ['status' => 'suspended']);

    HrRefusals::expect(HrRefusal::ReferenceNotFound, fn () => createDepartment(['code' => 'H1', 'name' => 'a', 'manager_employee_id' => strtoupper((string) Str::ulid())]));
    HrRefusals::expect(HrRefusal::ReferenceNotFound, fn () => createDepartment(['code' => 'H2', 'name' => 'b', 'manager_employee_id' => $ghost]));

    $one = createDepartment(['code' => 'H3', 'name' => 'c', 'manager_employee_id' => $suspended]);
    $two = createDepartment(['code' => 'H4', 'name' => 'd', 'manager_employee_id' => $suspended]);

    expect(HrSeed::row('departments', $one)['manager_employee_id'])->toBe($suspended)
        ->and(HrSeed::row('departments', $two)['manager_employee_id'])->toBe($suspended);
});

it('requires an existing active branch, and succeeds once the branch is reactivated (AC-21)', function () {
    $inactive = HrSeed::branch(false);

    HrRefusals::expect(HrRefusal::ReferenceNotFound, fn () => createDepartment(['code' => 'B1', 'name' => 'a', 'branch_id' => strtoupper((string) Str::ulid())]));
    HrRefusals::expect(HrRefusal::ReferenceInactive, fn () => createDepartment(['code' => 'B2', 'name' => 'b', 'branch_id' => $inactive]));

    HrSeed::connection()->table('branches')->where('id', $inactive)->update(['is_active' => true]);

    $id = createDepartment(['code' => 'B2', 'name' => 'b', 'branch_id' => $inactive]);

    expect(HrSeed::row('departments', $id)['branch_id'])->toBe($inactive);
});

it('holds the head under a shared lock for the rest of the transaction (D-48 race 2, the stand-in half)', function () {
    $head = HrSeed::employee('lock-head');
    $connection = HrSeed::connection();

    // The stand-in compiles no lock clause; with MySQL's grammar under
    // pretend() the statement the engine would be sent is logged. Nothing
    // executes, so the hold finds nobody and the check refuses: the point is
    // the statement, which is access's, inside the caller's transaction.
    $standIn = $connection->getQueryGrammar();
    $connection->setQueryGrammar(new MySqlGrammar($connection));

    try {
        $log = $connection->transaction(fn (): array => $connection->pretend(function () use ($head): void {
            try {
                app(DepartmentReferences::class)->assertHead($head);
            } catch (HrRefused) {
                // pretend() returns no rows: the refusal is expected.
            }
        }));
    } finally {
        $connection->setQueryGrammar($standIn);
    }

    $reads = array_values(array_filter(
        array_map(static fn (array $entry): string => (string) $entry['query'], $log),
        static fn (string $sql): bool => str_contains($sql, 'from `employees`'),
    ));

    expect($reads)->toHaveCount(1)
        ->and($reads[0])->toEndWith(' lock in share mode')
        ->and($reads[0])->toContain($head);
});
