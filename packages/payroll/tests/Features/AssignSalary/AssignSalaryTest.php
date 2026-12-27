<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Features\AssignSalary;

use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Salaries\PayLock;
use Flexipos\Payroll\Salaries\SalaryAssignmentRows;
use Flexipos\Payroll\Salaries\SalaryAssignmentWriter;
use Flexipos\Payroll\Support\PayrollWriteFailed;
use Flexipos\Payroll\Support\TenantConnection;
use Flexipos\Payroll\Tests\Support\PayrollOps;
use Flexipos\Payroll\Tests\Support\PayrollSeed;
use Flexipos\Payroll\Tests\Support\PayrollWorld;
use Flexipos\Payroll\Tests\Support\RecordingPayLock;
use Flexipos\Payroll\Tests\Support\SalaryStatementLog;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use PDOException;
use RuntimeException;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| T-050 step K1 - AssignSalary (T-048 AC-25 to AC-35, AC-72 to AC-75, AC-79
| construction, AC-81, AC-83 write half)
|--------------------------------------------------------------------------
|
| The lock effects are not proved here: the stand-in takes no row lock. Only the
| order of the statements is.
*/

uses(TestCase::class);

beforeEach(function () {
    PayrollWorld::boot();
});

afterEach(function () {
    PayrollWorld::forget();
});

afterAll(function () {
    AccessTenantFixture::deleteRoot();
});

function asLockedDays(): void
{
    app()->instance(PayLock::class, new class implements PayLock
    {
        public function isLocked(string $employeeId, string $date): bool
        {
            return true;
        }
    });
}

/**
 * The reason and field of a refusal, without the context.
 *
 * @param  array<string, mixed>  $body
 */
function asRefused(array $body, ?string $actor = null): ?string
{
    $refusal = PayrollOps::refusal(fn () => PayrollOps::assignSalary($body, $actor ?? PayrollWorld::salaryManager()));

    return $refusal === null ? null : $refusal[0].' '.(string) $refusal[1];
}

/**
 * Everything a refusal or a success must leave alone, or change.
 *
 * @return array<string, mixed>
 */
function asState(): array
{
    return [...PayrollWorld::snapshot(), 'employees' => PayrollSeed::rows('employees')];
}

/**
 * A rows class that misses its first look-ups by id, and its first look-ups of the latest row.
 *
 * @return SalaryAssignmentRows&object{latestLooks: int}
 */
function asMissingRows(int $idMisses, int $latestMisses): SalaryAssignmentRows
{
    return new class(app(TenantConnection::class), $idMisses, $latestMisses) extends SalaryAssignmentRows
    {
        public int $idLooks = 0;

        public int $latestLooks = 0;

        public function __construct(TenantConnection $tenant, private readonly int $idMisses, private readonly int $latestMisses)
        {
            parent::__construct($tenant);
        }

        public function byIdUnlocked(string $id): ?object
        {
            return ++$this->idLooks <= $this->idMisses ? null : parent::byIdUnlocked($id);
        }

        public function latestUnlocked(string $employeeId): ?object
        {
            // A guard against a retry without a limit: the run ends instead of hanging.
            if (++$this->latestLooks > 20) {
                throw new RuntimeException('the write was retried without a limit');
            }

            return $this->latestLooks <= $this->latestMisses ? null : parent::latestUnlocked($employeeId);
        }
    };
}

it('stores the row and one audit row, returns the view and changes nothing else (AC-25, AC-35, AC-66, AC-67)', function () {
    $actor = PayrollWorld::salaryManager();
    $employee = PayrollSeed::employee('as-employee');
    $structure = PayrollSeed::structure('OFFICE');
    $body = PayrollOps::assignmentBody($employee, ['salary_structure_id' => $structure, 'basic_salary' => '5000.25', 'reason' => '  joined  ']);
    $before = asState();

    $result = PayrollOps::assignSalary($body, $actor);

    expect($result->replayed)->toBeFalse()
        ->and($result->view->toArray())->toBe([
            'assignment_id' => $body['assignment_id'], 'employee_id' => $employee, 'effective_from' => '2026-10-01', 'revision' => 1,
            'salary_structure_id' => $structure, 'salary_structure_code' => 'OFFICE', 'basic_salary' => '5000.2500',
            'pay_frequency' => 'monthly', 'reason' => 'joined', 'superseded' => false, 'created_by' => $actor, 'created_at' => PayrollSeed::NOW,
        ]);

    $row = PayrollSeed::row('employee_salary_assignments', $body['assignment_id']);
    $row['basic_salary'] = (string) $row['basic_salary'];

    expect($row)->toEqual([
        'id' => $body['assignment_id'], 'employee_id' => $employee, 'effective_from' => '2026-10-01', 'revision' => 1,
        'salary_structure_id' => $structure, 'basic_salary' => '5000.25', 'pay_frequency' => 'monthly', 'reason' => 'joined',
        'created_by' => $actor, 'created_at' => PayrollSeed::NOW,
    ]);

    $audit = PayrollWorld::auditRows();

    expect($audit)->toHaveCount(1)
        ->and($audit[0]['action'])->toBe('salary_assigned')
        ->and($audit[0]['subject_type'])->toBe('salary_assignment')
        ->and($audit[0]['subject_id'])->toBe($body['assignment_id'])
        ->and($audit[0]['actor_id'])->toBe($actor)
        ->and(json_decode((string) $audit[0]['before'], true))->toBeNull()
        ->and(json_decode((string) $audit[0]['after'], true))->toBe([
            'assignment_id' => $body['assignment_id'], 'employee_id' => $employee, 'effective_from' => '2026-10-01',
            'revision' => 1, 'salary_structure_id' => $structure, 'pay_frequency' => 'monthly',
        ]);

    $after = asState();

    foreach (['pay_components', 'salary_structures', 'salary_structure_components', 'employee_salary_components', 'employees'] as $table) {
        expect($after[$table])->toBe($before[$table], $table);
    }
});

it('accepts a live employee of any status with no HR profile and refuses a deleted or unknown one, writing nothing (AC-28)', function () {
    $examined = 0;

    foreach (['active', 'probation', 'suspended', 'resigned', 'terminated'] as $status) {
        $employee = PayrollSeed::employee('as-'.$status, ['status' => $status]);

        expect(asRefused(PayrollOps::assignmentBody($employee)))->toBeNull($status);
        $examined++;
    }

    $deleted = PayrollSeed::employee('as-deleted', ['deleted_at' => PayrollSeed::NOW]);
    $manager = PayrollWorld::salaryManager();
    $before = asState();

    expect(asRefused(PayrollOps::assignmentBody($deleted), $manager))->toBe('employee_not_found employee_id')
        ->and(asRefused(PayrollOps::assignmentBody(PayrollOps::ulid()), $manager))->toBe('employee_not_found employee_id')
        ->and(asState())->toBe($before)
        ->and($examined)->toBe(5);
});

it('refuses a self change before any employee is read, while another holder of the key may make it (AC-28)', function () {
    $actor = PayrollWorld::salaryManager();
    $permissionOnly = PayrollWorld::capture(fn () => PayrollOps::refusal(fn () => PayrollOps::assignSalary([], $actor)));
    $self = PayrollWorld::capture(fn () => PayrollOps::refusal(fn () => PayrollOps::assignSalary(PayrollOps::assignmentBody(strtolower($actor)), $actor)));

    expect($self['result'])->toBe(['self_change_not_allowed', 'employee_id', []])
        ->and($self['statements'])->toBe($permissionOnly['statements'])
        ->and($self['begins'])->toBe(0)
        ->and(asRefused(PayrollOps::assignmentBody($actor), PayrollWorld::everything()))->toBeNull();
});

it('numbers a new date 1 and a correction of the latest date 2, refusing an earlier date with the latest one (AC-29)', function () {
    $actor = PayrollWorld::salaryManager();
    $employee = PayrollSeed::employee('as-timeline');
    $first = PayrollSeed::assignment($employee, ['effective_from' => '2026-01-01']);
    $july = PayrollSeed::assignment($employee, ['effective_from' => '2026-07-01', 'basic_salary' => '6000.0000']);
    $on = static fn (string $date, string $basic): array => PayrollOps::assignmentBody($employee, ['effective_from' => $date, 'basic_salary' => $basic]);

    $correction = PayrollOps::assignSalary($on('2026-07-01', '6100'), $actor);

    expect($correction->view->revision)->toBe(2)
        ->and((bool) ((array) app(SalaryAssignmentRows::class)->byIdUnlocked($july))['superseded'])->toBeTrue()
        ->and((string) PayrollSeed::row('employee_salary_assignments', $july)['basic_salary'])->toBe('6000')
        ->and((string) PayrollSeed::row('employee_salary_assignments', $first)['basic_salary'])->toBe('5000');

    $before = asState();

    foreach (['2026-04-01', '2025-12-31'] as $earlier) {
        expect(PayrollOps::refusal(fn () => PayrollOps::assignSalary($on($earlier, '7000'), $actor)))
            ->toBe(['backdated_before_latest', 'effective_from', ['latest_effective_from' => '2026-07-01']], $earlier);
    }

    expect(asState())->toBe($before)
        ->and(PayrollOps::assignSalary($on('2026-10-01', '7000'), $actor)->view->revision)->toBe(1)
        ->and(PayrollOps::assignSalary($on('2099-01-01', '8000'), $actor)->view->revision)->toBe(1)
        ->and(PayrollOps::assignSalary(PayrollOps::assignmentBody(PayrollSeed::employee('as-other'), ['effective_from' => '2020-01-01']), $actor)->view->revision)->toBe(1);
});

it('refuses an unknown, deleted or inactive structure, accepts none and an empty one, and accepts it again after reactivation (AC-30, AC-33)', function () {
    $actor = PayrollWorld::salaryManager();
    $employee = PayrollSeed::employee('as-structures');
    $empty = PayrollSeed::structure('EMPTY');
    $inactive = PayrollSeed::structure('OFF', ['is_active' => false]);
    $deleted = PayrollSeed::structure('GONE', ['deleted_at' => PayrollSeed::NOW]);
    $with = static fn (?string $structure): array => PayrollOps::assignmentBody($employee, ['salary_structure_id' => $structure]);
    $before = asState();

    expect(asRefused($with(PayrollOps::ulid()), $actor))->toBe('structure_not_found salary_structure_id')
        ->and(asRefused($with($deleted), $actor))->toBe('structure_not_found salary_structure_id')
        ->and(asRefused($with($inactive), $actor))->toBe('structure_inactive salary_structure_id')
        ->and(asState())->toBe($before)
        ->and(asRefused($with($empty), $actor))->toBeNull()
        ->and(PayrollOps::assignSalary([...$with(null), 'effective_from' => '2026-11-01'], $actor)->view->structureCode)->toBeNull();

    PayrollOps::reactivateStructure($inactive, PayrollWorld::definer());

    expect(asRefused([...$with($inactive), 'effective_from' => '2026-12-01'], $actor))->toBeNull();
});

it('refuses a locked day naming effective_from, after the backdating rule and before no_change (AC-32, AC-27)', function () {
    $actor = PayrollWorld::salaryManager();
    $employee = PayrollSeed::employee('as-locked');
    PayrollSeed::assignment($employee, ['effective_from' => '2026-07-01']);
    $body = PayrollOps::assignmentBody($employee, ['basic_salary' => '9000']);
    $unbound = app(PayLock::class);
    asLockedDays();
    $before = asState();

    expect(asRefused($body, $actor))->toBe('day_locked effective_from')
        ->and(asRefused([...$body, 'effective_from' => '2026-04-01'], $actor))->toBe('backdated_before_latest effective_from')
        ->and(asRefused([...$body, 'basic_salary' => '5000'], $actor))->toBe('day_locked effective_from')
        ->and(asState())->toBe($before);

    app()->instance(PayLock::class, $unbound);

    expect(asRefused($body, $actor))->toBeNull();
});

it('asks the pay lock once, for the employee and the request date, inside the transaction and after the employee lock (AC-32, AC-87, R-8)', function () {
    $actor = PayrollWorld::salaryManager();
    $employee = PayrollSeed::employee('as-asked');
    PayrollSeed::assignment($employee, ['effective_from' => '2026-07-01']);
    $body = PayrollOps::assignmentBody($employee, ['basic_salary' => '9000']);
    $lock = new RecordingPayLock;
    app()->instance(PayLock::class, $lock);

    $log = SalaryStatementLog::of(fn () => PayrollOps::assignSalary($body, $actor));

    // Actor and subject differ, and so do the request date, the clock's day and the stored row's date.
    expect($actor)->not->toBe($employee)
        ->and($body['effective_from'])->not->toBeIn([substr(PayrollSeed::NOW, 0, 10), '2026-07-01'])
        ->and($lock->calls)->toBe([[$employee, $body['effective_from'], 1]]);

    $tags = array_column($log, 'tag');
    $asked = (int) array_search('branches', $tags, true);

    // Inside the transaction and after the last employee lock.
    expect(array_keys($tags, 'branches', true))->toHaveCount(1)
        ->and($asked)->toBeGreaterThan(max(array_keys($tags, 'employees:update', true)))
        ->and($asked)->toBeGreaterThan((int) array_search('BEGIN', $tags, true));
});

it('refuses when the pay lock says yes for this employee and date only (AC-32, AC-87, R-8)', function () {
    $actor = PayrollWorld::salaryManager();
    $employee = PayrollSeed::employee('as-only');
    PayrollSeed::assignment($employee, ['effective_from' => '2026-07-01']);
    $body = PayrollOps::assignmentBody($employee, ['basic_salary' => '9000']);
    app()->instance(PayLock::class, new RecordingPayLock($employee, $body['effective_from']));

    expect(asRefused($body, $actor))->toBe('day_locked effective_from')
        ->and(asRefused([...$body, 'assignment_id' => PayrollOps::ulid(), 'effective_from' => '2026-10-02'], $actor))->toBeNull();
});

it('refuses a write that changes none of structure, basic salary and frequency, whatever the reason says (AC-34)', function () {
    $actor = PayrollWorld::salaryManager();
    $employee = PayrollSeed::employee('as-same');
    $structure = PayrollSeed::structure('OFFICE');
    $first = PayrollOps::assignmentBody($employee, ['basic_salary' => '1000.5000']);

    // The first assignment of an employee is never no_change.
    expect(asRefused($first, $actor))->toBeNull();

    $again = PayrollOps::assignmentBody($employee, ['basic_salary' => '1000.5', 'reason' => 'another reason']);
    $before = asState();

    expect(asRefused($again, $actor))->toBe('no_change effective_from')
        ->and(asRefused([...$again, 'effective_from' => '2027-01-01'], $actor))->toBe('no_change effective_from')
        ->and(asState())->toBe($before);

    foreach ([
        ['salary_structure_id' => $structure],
        ['salary_structure_id' => $structure, 'basic_salary' => '1000.6'],
        ['salary_structure_id' => $structure, 'basic_salary' => '1000.6', 'pay_frequency' => 'weekly'],
    ] as $number => $change) {
        expect(asRefused([...$again, ...$change, 'assignment_id' => PayrollOps::ulid()], $actor))->toBeNull((string) $number);
    }

    expect(PayrollSeed::count('employee_salary_assignments'))->toBe(4);
});

it('judges the replay first, then the employee, then the structure, then the date (AC-27)', function () {
    $actor = PayrollWorld::salaryManager();
    $employee = PayrollSeed::employee('as-order');
    $inactive = PayrollSeed::structure('OFF', ['is_active' => false]);
    PayrollSeed::assignment($employee, ['effective_from' => '2026-07-01']);

    expect(asRefused(PayrollOps::assignmentBody(PayrollOps::ulid(), ['salary_structure_id' => $inactive]), $actor))->toBe('employee_not_found employee_id')
        ->and(asRefused(PayrollOps::assignmentBody($employee, ['salary_structure_id' => $inactive, 'effective_from' => '2026-01-01']), $actor))->toBe('structure_inactive salary_structure_id');
});

it('answers the replay inside the transaction before it looks at the employee (AC-27, AC-72)', function () {
    $actor = PayrollWorld::salaryManager();
    $employee = PayrollSeed::employee('as-leaver');
    $body = PayrollOps::assignmentBody($employee);
    PayrollOps::assignSalary($body, $actor);
    PayrollSeed::connection()->table('employees')->where('id', $employee)->update(['deleted_at' => PayrollSeed::NOW]);

    // The look-up outside the transaction misses once, so only the re-check inside can answer.
    app()->instance(SalaryAssignmentRows::class, asMissingRows(1, 0));

    expect(PayrollOps::assignSalary($body, $actor)->replayed)->toBeTrue()
        ->and(PayrollSeed::count('employee_salary_assignments'))->toBe(1)
        ->and(PayrollWorld::auditRows())->toHaveCount(1);
});

it('replays the stored row in its present state with no transaction and no audit row (AC-33, AC-72)', function () {
    $actor = PayrollWorld::salaryManager();
    $definer = PayrollWorld::definer();
    $employee = PayrollSeed::employee('as-replay');
    $structure = PayrollSeed::structure('OFFICE');
    $body = PayrollOps::assignmentBody($employee, ['salary_structure_id' => $structure, 'basic_salary' => '1000.50']);
    PayrollOps::assignSalary($body, $actor);
    PayrollOps::deactivateStructure($structure, $definer);
    PayrollSeed::connection()->table('salary_structures')->where('id', $structure)->update(['code' => 'RENAMED']);
    $before = asState();

    $replay = PayrollWorld::capture(fn () => PayrollOps::assignSalary([...$body, 'assignment_id' => strtolower($body['assignment_id']), 'basic_salary' => '1000.5000'], $actor));

    expect($replay['result']->replayed)->toBeTrue()
        ->and($replay['result']->view->structureCode)->toBe('RENAMED')
        ->and($replay['begins'])->toBe(0)
        ->and(asState())->toBe($before);

    for ($send = 0; $send < 10; $send++) {
        PayrollOps::assignSalary($body, $actor);
    }

    expect(asState())->toBe($before)
        ->and(PayrollSeed::count('employee_salary_assignments'))->toBe(1);
});

it('refuses the same id with one different field as idempotency_conflict, naming assignment_id (AC-73)', function () {
    $actor = PayrollWorld::salaryManager();
    $employee = PayrollSeed::employee('as-conflict');
    $other = PayrollSeed::employee('as-conflict-other');
    $structure = PayrollSeed::structure('OFFICE');
    $body = PayrollOps::assignmentBody($employee, ['basic_salary' => '1000.5', 'reason' => 'why']);
    PayrollOps::assignSalary($body, $actor);
    $before = asState();
    $examined = 0;

    foreach ([
        ['employee_id' => $other], ['effective_from' => '2026-10-02'], ['salary_structure_id' => $structure],
        ['basic_salary' => '1000.6'], ['pay_frequency' => 'weekly'], ['reason' => 'why not'], ['reason' => null],
    ] as $number => $change) {
        expect(PayrollOps::refusal(fn () => PayrollOps::assignSalary([...$body, ...$change], $actor)))->toBe(['idempotency_conflict', 'assignment_id', []], (string) $number);
        $examined++;
    }

    expect($examined)->toBe(7)
        ->and(asState())->toBe($before);
});

it('refuses a caller without the key before the body is looked at, with no statement on a payroll table (AC-64, AC-81)', function () {
    $nobody = PayrollWorld::nobody();
    $refused = PayrollWorld::capture(fn () => PayrollOps::refusal(fn () => PayrollOps::assignSalary(['nonsense' => 1], $nobody)));
    $anonymous = PayrollWorld::capture(fn () => PayrollOps::refusal(fn () => PayrollOps::assignSalary(['nonsense' => 1], null)));

    expect($refused['result'])->toBe(['not_permitted', null, []])
        ->and($refused['begins'])->toBe(0)
        ->and($anonymous['statements'])->toBe([]);
});

it('answers a same-id winner as the replay, from the re-check and from the backstop (AC-72, AC-79)', function () {
    $actor = PayrollWorld::salaryManager();
    $employee = PayrollSeed::employee('as-winner');
    $body = PayrollOps::assignmentBody($employee);
    PayrollOps::assignSalary($body, $actor);
    $before = asState();

    // One miss: the re-check inside the transaction answers, so nothing reaches the latest row.
    $once = asMissingRows(1, 0);
    app()->instance(SalaryAssignmentRows::class, $once);

    expect(PayrollOps::assignSalary($body, $actor)->replayed)->toBeTrue()
        ->and($once->latestLooks)->toBe(0);

    // Two misses, and the latest row unseen as it would be for a winner not yet committed: the insert collides.
    $twice = asMissingRows(2, 1);
    app()->instance(SalaryAssignmentRows::class, $twice);

    expect(PayrollOps::assignSalary($body, $actor)->replayed)->toBeTrue()
        ->and($twice->latestLooks)->toBe(1);

    app()->instance(SalaryAssignmentRows::class, asMissingRows(2, 1));

    expect(PayrollOps::refusal(fn () => PayrollOps::assignSalary([...$body, 'basic_salary' => '6000'], $actor)))
        ->toBe(['idempotency_conflict', 'assignment_id', []])
        ->and(asState())->toBe($before);
});

it('retries the whole transaction once on a revision collision, and lets a second collision out (AC-79, D-60)', function () {
    $actor = PayrollWorld::salaryManager();
    $employee = PayrollSeed::employee('as-collision');
    PayrollSeed::assignment($employee, ['effective_from' => '2026-10-01']);

    $once = asMissingRows(0, 1);
    app()->instance(SalaryAssignmentRows::class, $once);

    $result = PayrollOps::assignSalary(PayrollOps::assignmentBody($employee, ['basic_salary' => '7000']), $actor);

    expect($result->view->revision)->toBe(2)
        ->and($once->latestLooks)->toBe(2)
        ->and(PayrollWorld::auditRows())->toHaveCount(1);

    $always = asMissingRows(0, 100);
    app()->instance(SalaryAssignmentRows::class, $always);
    $before = asState();

    try {
        PayrollOps::assignSalary(PayrollOps::assignmentBody($employee, ['basic_salary' => '8000']), $actor);
        $failure = null;
    } catch (UniqueConstraintViolationException $violation) {
        $failure = $violation;
    }

    expect($failure?->getBindings())->toBe([])
        ->and($always->latestLooks)->toBe(2)
        ->and(asState())->toBe($before);
});

it('does not retry a failure that is not a unique-key violation (AC-79, AC-80, D-60)', function (string $kind) {
    $actor = PayrollWorld::salaryManager();
    $employee = PayrollSeed::employee('as-failure');
    $driver = new PDOException('NOT NULL constraint failed');
    $driver->errorInfo = ['23000', 19, 'NOT NULL constraint failed'];
    $failure = new QueryException('tenant', 'insert into x', [], $driver);
    // The writer throws the sanitized class (a PDOException); the raw QueryException is what a catch of the wider
    // class would take.
    $thrown = $kind === 'sanitized' ? PayrollWriteFailed::from($failure, 'employee_salary_assignments', 'insert') : $failure;

    $writer = new class(app(TenantConnection::class), $thrown) extends SalaryAssignmentWriter
    {
        public int $inserts = 0;

        public function __construct(TenantConnection $tenant, private readonly PDOException $failure)
        {
            parent::__construct($tenant);
        }

        public function insert(array $row): void
        {
            $this->inserts++;

            throw $this->failure;
        }
    };
    app()->instance(SalaryAssignmentWriter::class, $writer);
    $before = asState();

    expect(fn () => PayrollOps::assignSalary(PayrollOps::assignmentBody($employee), $actor))->toThrow($thrown::class)
        ->and($writer->inserts)->toBe(1)
        ->and(asState())->toBe($before);
})->with(['sanitized', 'raw']);

it('leaves no row when the audit or a step after the insert fails (AC-74)', function () {
    $actor = PayrollWorld::salaryManager();
    $employee = PayrollSeed::employee('as-atomic');
    $before = asState();

    expect(fn () => PayrollWorld::withFailingAudit(fn () => PayrollOps::assignSalary(PayrollOps::assignmentBody($employee), $actor)))
        ->toThrow(RuntimeException::class)
        ->and(asState())->toBe($before);

    app()->instance(SalaryAssignmentWriter::class, new class(app(TenantConnection::class)) extends SalaryAssignmentWriter
    {
        public function insert(array $row): void
        {
            parent::insert($row);

            throw new RuntimeException('after the insert');
        }
    });

    expect(fn () => PayrollOps::assignSalary(PayrollOps::assignmentBody($employee), $actor))->toThrow(RuntimeException::class, 'after the insert')
        ->and(asState())->toBe($before);
});

it('locks both employees ascending, then the structure, and only then reads plainly, in either id order (AC-79, AC-81)', function (string $actorId, string $subjectId) {
    $structure = PayrollSeed::structure('OFFICE');
    PayrollSeed::employee('as-order-actor', ['id' => $actorId]);
    PayrollSeed::employee('as-order-subject', ['id' => $subjectId]);
    PayrollSeed::registerPermissions();
    AccessSeed::assign($actorId, AccessSeed::role('as-order-role', ['payroll.salaries.manage']), null);

    foreach ([$structure, null] as $number => $named) {
        $body = PayrollOps::assignmentBody($subjectId, ['salary_structure_id' => $named, 'effective_from' => '2026-1'.$number.'-01', 'basic_salary' => '50'.$number.'0']);
        $log = SalaryStatementLog::of(fn () => PayrollOps::assignSalary($body, $actorId));
        $tags = array_column($log, 'tag');
        $begin = (int) array_search('BEGIN', $tags, true);
        $inside = array_slice($tags, $begin + 1);

        // Before the transaction: the permission statements, then the replay look-up, and no lock or write.
        expect($tags[$begin - 1])->toBe('employee_salary_assignments')
            ->and(preg_grep('/:(update|shared)$|^(insert|update|delete) /', array_slice($tags, 0, $begin)))->toBe([]);

        $expected = ['employees:update', 'employees:update'];

        if ($named !== null) {
            $expected[] = 'salary_structures:shared';
        }

        $expected = [...$expected, 'employee_salary_assignments', 'employees'];

        if ($named !== null) {
            $expected[] = 'salary_structures';
        }

        $expected = [...$expected, 'employee_salary_assignments', 'insert employee_salary_assignments'];

        expect(array_slice($inside, 0, count($expected)))->toBe($expected, implode(', ', $inside))
            ->and(preg_grep('/:(update|shared)$/', array_slice($inside, count($expected))))->toBe([])
            ->and($inside)->toContain('insert audit_logs')
            ->and($tags[count($tags) - 1])->toBe('COMMIT')
            ->and([$log[$begin + 1]['bindings'][0], $log[$begin + 2]['bindings'][0]])->toBe(['01AAAAAAAAAAAAAAAAAAAAAAAA', '01BBBBBBBBBBBBBBBBBBBBBBBB']);
    }
})->with([
    'the subject below the actor' => ['01BBBBBBBBBBBBBBBBBBBBBBBB', '01AAAAAAAAAAAAAAAAAAAAAAAA'],
    'the subject above the actor' => ['01AAAAAAAAAAAAAAAAAAAAAAAA', '01BBBBBBBBBBBBBBBBBBBBBBBB'],
]);

it('issues the same number of statements with one prior row as with two hundred (AC-59)', function () {
    $actor = PayrollWorld::salaryManager();
    $few = PayrollSeed::employee('as-few');
    $many = PayrollSeed::employee('as-many');
    PayrollSeed::assignment($few);

    for ($revision = 1; $revision <= 200; $revision++) {
        PayrollSeed::assignment($many, ['revision' => $revision]);
    }

    $counts = [];

    foreach ([$few, $many] as $employee) {
        $counts[] = count(PayrollWorld::capture(fn () => PayrollOps::assignSalary(PayrollOps::assignmentBody($employee, ['basic_salary' => '9000']), $actor))['statements']);
    }

    fwrite(STDOUT, "\nassignment statements with 1 and 200 prior rows: ".implode(' / ', $counts)."\n");

    expect($counts[0])->toBe($counts[1]);
});
