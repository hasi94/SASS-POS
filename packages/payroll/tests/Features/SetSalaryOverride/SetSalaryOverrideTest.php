<?php

declare(strict_types=1);

namespace Flexipos\Payroll\Tests\Features\SetSalaryOverride;

use Flexipos\Access\Tests\Support\AccessSeed;
use Flexipos\Access\Tests\Support\AccessTenantFixture;
use Flexipos\Payroll\Salaries\PayLock;
use Flexipos\Payroll\Salaries\SalaryOverrideRows;
use Flexipos\Payroll\Salaries\SalaryOverrideWriter;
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
| T-050 step K2 - SetSalaryOverride (T-048 AC-37 to AC-42, AC-72 to AC-75,
| AC-79 override half, AC-81; T-050 R-1 / D-52)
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

/**
 * One employee, a fixed component and a percentage one.
 *
 * @return array{employee: string, fixed: string, percent: string}
 */
function soWorld(): array
{
    return [
        'employee' => PayrollSeed::employee('so-employee'),
        'fixed' => PayrollSeed::component('TRANSPORT'),
        'percent' => PayrollSeed::component('EPF', ['kind' => 'deduction', 'calculation' => 'percent_of_basic', 'is_taxable' => false]),
    ];
}

/**
 * The reason and field of a refusal, without the context.
 *
 * @param  array<string, mixed>  $body
 */
function soRefused(array $body, ?string $actor = null): ?string
{
    $refusal = PayrollOps::refusal(fn () => PayrollOps::setOverride($body, $actor ?? PayrollWorld::salaryManager()));

    return $refusal === null ? null : $refusal[0].' '.(string) $refusal[1];
}

/**
 * Everything a refusal or a success must leave alone, or change.
 *
 * @return array<string, mixed>
 */
function soState(): array
{
    return [...PayrollWorld::snapshot(), 'employees' => PayrollSeed::rows('employees')];
}

function soLockedDays(): void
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
 * A rows class that misses its first look-ups by id, and its first look-ups of the key's latest row.
 *
 * @return SalaryOverrideRows&object{latestLooks: int}
 */
function soMissingRows(int $idMisses, int $latestMisses): SalaryOverrideRows
{
    return new class(app(TenantConnection::class), $idMisses, $latestMisses) extends SalaryOverrideRows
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

        public function latestOfKeyUnlocked(string $employeeId, string $componentId): ?object
        {
            // A guard against a retry without a limit: the run ends instead of hanging.
            if (++$this->latestLooks > 20) {
                throw new RuntimeException('the write was retried without a limit');
            }

            return $this->latestLooks <= $this->latestMisses ? null : parent::latestOfKeyUnlocked($employeeId, $componentId);
        }
    };
}

it('stores an amount, a percent and a clear whole, with the mode in the audit row, needing no assignment (AC-37, AC-41, AC-66, AC-67)', function () {
    $actor = PayrollWorld::salaryManager();
    ['employee' => $employee, 'fixed' => $fixed, 'percent' => $percent] = soWorld();
    $before = soState();
    $examined = 0;

    foreach ([
        'amount' => [$fixed, ['amount' => '12000.5', 'reason' => ' agreed '], '12000.5000', '12000.5', null, 'agreed', '2026-10-01', 1],
        'percent' => [$percent, ['percent' => '7.5'], '7.5000', null, '7.5', null, '2026-10-01', 1],
        'clear' => [$fixed, ['clear' => true], null, null, null, null, '2026-11-01', 1],
    ] as $mode => [$component, $value, $shown, $amount, $percentage, $reason, $date, $revision]) {
        $body = PayrollOps::overrideBody($employee, $component, ['effective_from' => $date, ...$value]);
        $result = PayrollOps::setOverride($body, $actor);

        expect($result->replayed)->toBeFalse()
            ->and($result->view->toArray())->toBe([
                'override_id' => $body['override_id'], 'employee_id' => $employee, 'component_id' => $component,
                'component_code' => $component === $fixed ? 'TRANSPORT' : 'EPF', 'effective_from' => $date, 'revision' => $revision,
                'mode' => $mode, 'value' => $shown, 'superseded' => false, 'reason' => $reason, 'created_by' => $actor, 'created_at' => PayrollSeed::NOW,
            ], $mode);

        $row = PayrollSeed::row('employee_salary_components', $body['override_id']);

        foreach (['amount', 'percent'] as $column) {
            $row[$column] = $row[$column] === null ? null : (string) $row[$column];
        }

        expect($row)->toEqual([
            'id' => $body['override_id'], 'employee_id' => $employee, 'component_id' => $component, 'effective_from' => $date,
            'revision' => $revision, 'amount' => $amount, 'percent' => $percentage, 'reason' => $reason,
            'created_by' => $actor, 'created_at' => PayrollSeed::NOW,
        ], $mode);

        $audit = PayrollWorld::auditRows()[$examined];

        expect($audit['action'])->toBe('salary_override_set')
            ->and($audit['subject_type'])->toBe('salary_override')
            ->and($audit['subject_id'])->toBe($body['override_id'])
            ->and($audit['actor_id'])->toBe($actor)
            ->and(json_decode((string) $audit['before'], true))->toBeNull()
            ->and(json_decode((string) $audit['after'], true))->toBe([
                'override_id' => $body['override_id'], 'employee_id' => $employee, 'component_id' => $component,
                'effective_from' => $date, 'revision' => $revision, 'mode' => $mode,
            ]);

        $examined++;
    }

    $after = soState();

    foreach (['pay_components', 'salary_structures', 'salary_structure_components', 'employee_salary_assignments', 'employees'] as $table) {
        expect($after[$table])->toBe($before[$table], $table);
    }

    expect($examined)->toBe(3)
        ->and(PayrollWorld::auditRows())->toHaveCount(3);
});

it('refuses the wrong field, an unknown or deleted component and an inactive one, and takes zero and a clear (AC-38, AC-39)', function () {
    $actor = PayrollWorld::salaryManager();
    ['employee' => $employee, 'fixed' => $fixed, 'percent' => $percent] = soWorld();
    $deleted = PayrollSeed::component('GONE', ['deleted_at' => PayrollSeed::NOW]);
    $inactive = PayrollSeed::component('OFF', ['is_active' => false]);
    $on = static fn (string $component, array $value): array => PayrollOps::overrideBody($employee, $component, $value);
    $before = soState();

    expect(soRefused($on($fixed, ['percent' => '5']), $actor))->toBe('value_mismatch percent')
        ->and(soRefused($on($percent, ['amount' => '5']), $actor))->toBe('value_mismatch amount')
        ->and(soRefused($on(PayrollOps::ulid(), ['amount' => '5']), $actor))->toBe('component_not_found component_id')
        ->and(soRefused($on($deleted, ['amount' => '5']), $actor))->toBe('component_not_found component_id')
        ->and(soRefused($on($inactive, ['amount' => '5']), $actor))->toBe('component_inactive component_id')
        ->and(soState())->toBe($before)
        ->and(soRefused($on($inactive, ['clear' => true]), $actor))->toBe('no_change effective_from')
        ->and(soRefused($on($fixed, ['amount' => '0']), $actor))->toBeNull()
        ->and(soRefused($on($percent, ['percent' => '0']), $actor))->toBeNull();

    PayrollOps::reactivateComponent($inactive, PayrollWorld::definer());

    expect(soRefused($on($inactive, ['amount' => '5']), $actor))->toBeNull();

    // A clear of an override in force is accepted on an inactive component, of either method (D-16).
    PayrollSeed::connection()->table('pay_components')->whereIn('id', [$inactive, $percent])->update(['is_active' => false]);

    expect(soRefused([...$on($inactive, ['clear' => true]), 'effective_from' => '2026-11-01'], $actor))->toBeNull()
        ->and(soRefused([...$on($percent, ['clear' => true]), 'effective_from' => '2026-11-01'], $actor))->toBeNull();
});

it('R-1 (AC-40, AC-22.a): names the wrong field of an inactive component before its being inactive', function () {
    $actor = PayrollWorld::salaryManager();
    $employee = PayrollSeed::employee('so-r1');
    $percentage = PayrollSeed::component('OFFPCT', ['calculation' => 'percent_of_basic', 'is_active' => false]);
    $fixed = PayrollSeed::component('OFFFIX', ['is_active' => false]);
    $on = static fn (string $component, array $value): array => PayrollOps::overrideBody($employee, $component, $value);

    expect(soRefused($on($percentage, ['amount' => '5']), $actor))->toBe('value_mismatch amount')
        ->and(soRefused($on($percentage, ['percent' => '5']), $actor))->toBe('component_inactive component_id')
        ->and(soRefused($on($fixed, ['percent' => '5']), $actor))->toBe('value_mismatch percent')
        ->and(soRefused($on($fixed, ['amount' => '5']), $actor))->toBe('component_inactive component_id');
});

it('keeps one timeline per component, independent of the others and of the assignments (AC-41)', function () {
    $actor = PayrollWorld::salaryManager();
    ['employee' => $employee, 'fixed' => $fixed, 'percent' => $percent] = soWorld();
    $on = static fn (string $component, string $date, array $value): array => PayrollOps::overrideBody($employee, $component, ['effective_from' => $date, ...$value]);

    PayrollSeed::assignment($employee, ['effective_from' => '2028-01-01']);

    expect(PayrollOps::setOverride($on($fixed, '2027-01-01', ['amount' => '12000']), $actor)->view->revision)->toBe(1)
        ->and(PayrollOps::setOverride($on($fixed, '2027-07-01', ['clear' => true]), $actor)->view->revision)->toBe(1)
        ->and(PayrollOps::setOverride($on($fixed, '2027-07-01', ['amount' => '13000']), $actor)->view->revision)->toBe(2)
        ->and(PayrollOps::refusal(fn () => PayrollOps::setOverride($on($fixed, '2027-03-01', ['amount' => '1']), $actor)))
        ->toBe(['backdated_before_latest', 'effective_from', ['latest_effective_from' => '2027-07-01']])
        ->and(PayrollOps::setOverride($on($percent, '2027-03-01', ['percent' => '8']), $actor)->view->revision)->toBe(1);
});

it('refuses a write that changes nothing in force, and pins an equal value where no override is in force (AC-42)', function () {
    $actor = PayrollWorld::salaryManager();
    ['employee' => $employee, 'fixed' => $fixed] = soWorld();
    $structure = PayrollSeed::structure('OFFICE');
    PayrollSeed::line($structure, $fixed, ['amount' => '1000.0000']);
    PayrollSeed::assignment($employee, ['salary_structure_id' => $structure]);
    $on = static fn (array $value, string $date = '2026-10-01'): array => PayrollOps::overrideBody($employee, $fixed, ['effective_from' => $date, ...$value]);

    expect(soRefused($on(['clear' => true]), $actor))->toBe('no_change effective_from')
        // The structure's own value, with no override in force, is accepted: it pins the value.
        ->and(soRefused($on(['amount' => '1000']), $actor))->toBeNull()
        ->and(soRefused($on(['amount' => '1000.0000']), $actor))->toBe('no_change effective_from')
        ->and(soRefused($on(['amount' => '1000'], '2027-01-01'), $actor))->toBe('no_change effective_from')
        // Zero is a value and never a clear: a zero and then a clear are two rows.
        ->and(soRefused($on(['amount' => '0']), $actor))->toBeNull()
        ->and(soRefused($on(['clear' => true]), $actor))->toBeNull()
        ->and(soRefused($on(['clear' => true]), $actor))->toBe('no_change effective_from')
        ->and(soRefused($on(['amount' => '0']), $actor))->toBeNull()
        ->and(PayrollSeed::count('employee_salary_components'))->toBe(4);
});

it('compares the mode as well as the value in no_change (AC-42)', function () {
    $actor = PayrollWorld::salaryManager();
    ['employee' => $employee, 'percent' => $percent] = soWorld();
    // Only raw data can hold an amount for a percentage component: no operation writes one.
    PayrollSeed::override($employee, $percent, ['effective_from' => '2026-10-01', 'amount' => '5.0000']);

    expect(soRefused(PayrollOps::overrideBody($employee, $percent, ['percent' => '5']), $actor))->toBeNull();
});

it('judges employee, component, field, activity, date, pay lock and no_change in that order (AC-40, D-52)', function () {
    $actor = PayrollWorld::salaryManager();
    ['employee' => $employee, 'fixed' => $fixed] = soWorld();
    $inactive = PayrollSeed::component('OFF', ['is_active' => false]);
    PayrollSeed::override($employee, $inactive, ['effective_from' => '2026-07-01']);
    PayrollSeed::override($employee, $fixed, ['effective_from' => '2026-07-01', 'amount' => '5.0000']);
    $on = static fn (string $who, string $component, array $value, string $date = '2026-10-01'): array => PayrollOps::overrideBody($who, $component, ['effective_from' => $date, ...$value]);
    $deleted = PayrollSeed::employee('so-deleted', ['deleted_at' => PayrollSeed::NOW]);
    $before = soState();

    expect(soRefused($on(PayrollOps::ulid(), PayrollOps::ulid(), ['amount' => '1']), $actor))->toBe('employee_not_found employee_id')
        ->and(soRefused($on($deleted, $fixed, ['amount' => '1']), $actor))->toBe('employee_not_found employee_id')
        ->and(soRefused($on($employee, PayrollOps::ulid(), ['percent' => '1']), $actor))->toBe('component_not_found component_id')
        ->and(soRefused($on($employee, $inactive, ['amount' => '1'], '2026-01-01'), $actor))->toBe('component_inactive component_id')
        ->and(soRefused($on($actor, $fixed, ['amount' => '1']), $actor))->toBe('self_change_not_allowed employee_id');

    soLockedDays();

    expect(soRefused($on($employee, $fixed, ['amount' => '1'], '2026-01-01'), $actor))->toBe('backdated_before_latest effective_from')
        ->and(soRefused($on($employee, $fixed, ['amount' => '5']), $actor))->toBe('day_locked effective_from')
        ->and(soState())->toBe($before);
});

it('asks the pay lock once, for the employee and the request date, inside the transaction and after the employee lock (AC-32, AC-87, R-8)', function () {
    $actor = PayrollWorld::salaryManager();
    ['employee' => $employee, 'fixed' => $fixed] = soWorld();
    PayrollSeed::override($employee, $fixed, ['effective_from' => '2026-07-01', 'amount' => '5.0000']);
    $body = PayrollOps::overrideBody($employee, $fixed, ['amount' => '6']);
    $lock = new RecordingPayLock;
    app()->instance(PayLock::class, $lock);

    $log = SalaryStatementLog::of(fn () => PayrollOps::setOverride($body, $actor));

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

it('refuses when the pay lock says yes for this employee and date, and takes the same request once it is unbound (AC-32, AC-87, R-8)', function () {
    $actor = PayrollWorld::salaryManager();
    ['employee' => $employee, 'fixed' => $fixed] = soWorld();
    PayrollSeed::override($employee, $fixed, ['effective_from' => '2026-07-01', 'amount' => '5.0000']);
    $body = PayrollOps::overrideBody($employee, $fixed, ['amount' => '6']);
    $unbound = app(PayLock::class);
    app()->instance(PayLock::class, new RecordingPayLock($employee, $body['effective_from']));
    $before = soState();

    expect(soRefused($body, $actor))->toBe('day_locked effective_from')
        ->and(soState())->toBe($before);

    app()->instance(PayLock::class, $unbound);

    expect(soRefused($body, $actor))->toBeNull()
        ->and(PayrollSeed::count('employee_salary_components'))->toBe(2);
});

it('answers the replay inside the transaction before it looks at the employee (AC-40, AC-72)', function () {
    $actor = PayrollWorld::salaryManager();
    ['employee' => $employee, 'fixed' => $fixed] = soWorld();
    $body = PayrollOps::overrideBody($employee, $fixed, ['amount' => '5']);
    PayrollOps::setOverride($body, $actor);
    PayrollSeed::connection()->table('employees')->where('id', $employee)->update(['deleted_at' => PayrollSeed::NOW]);

    // The look-up outside the transaction misses once, so only the re-check inside can answer.
    app()->instance(SalaryOverrideRows::class, soMissingRows(1, 0));

    expect(PayrollOps::setOverride($body, $actor)->replayed)->toBeTrue()
        ->and(PayrollSeed::count('employee_salary_components'))->toBe(1)
        ->and(PayrollWorld::auditRows())->toHaveCount(1);
});

it('replays an equal request with no transaction and refuses one different field as idempotency_conflict (AC-72, AC-73)', function () {
    $actor = PayrollWorld::salaryManager();
    ['employee' => $employee, 'fixed' => $fixed, 'percent' => $percent] = soWorld();
    $other = PayrollSeed::employee('so-other');
    $second = PayrollSeed::component('MEAL');
    $body = PayrollOps::overrideBody($employee, $fixed, ['amount' => '1000.5', 'reason' => 'why']);
    PayrollOps::setOverride($body, $actor);
    PayrollSeed::connection()->table('pay_components')->where('id', $fixed)->update(['is_active' => false]);
    $before = soState();

    $replay = PayrollWorld::capture(fn () => PayrollOps::setOverride([...$body, 'override_id' => strtolower($body['override_id']), 'amount' => '1000.5000'], $actor));

    expect($replay['result']->replayed)->toBeTrue()
        ->and($replay['result']->view->value)->toBe('1000.5000')
        ->and($replay['begins'])->toBe(0)
        ->and(soState())->toBe($before);

    $without = $body;
    unset($without['amount']);
    $examined = 0;

    foreach ([
        [...$body, 'employee_id' => $other], [...$body, 'component_id' => $second], [...$body, 'effective_from' => '2026-10-02'],
        [...$body, 'amount' => '1000.6'], [...$body, 'reason' => 'why not'], [...$body, 'reason' => null],
        [...$without, 'clear' => true], [...$without, 'component_id' => $percent, 'percent' => '1'],
        [...$without, 'percent' => '50'],
    ] as $number => $changed) {
        expect(PayrollOps::refusal(fn () => PayrollOps::setOverride($changed, $actor)))->toBe(['idempotency_conflict', 'override_id', []], (string) $number);
        $examined++;
    }

    for ($send = 0; $send < 10; $send++) {
        PayrollOps::setOverride($body, $actor);
    }

    expect($examined)->toBe(9)
        ->and(soState())->toBe($before);
});

it('refuses a caller without the key before the body is looked at (AC-64, AC-81)', function () {
    $nobody = PayrollWorld::nobody();
    $refused = PayrollWorld::capture(fn () => PayrollOps::refusal(fn () => PayrollOps::setOverride(['nonsense' => 1], $nobody)));
    $anonymous = PayrollWorld::capture(fn () => PayrollOps::refusal(fn () => PayrollOps::setOverride(['nonsense' => 1], null)));

    expect($refused['result'])->toBe(['not_permitted', null, []])
        ->and($refused['begins'])->toBe(0)
        ->and($anonymous['statements'])->toBe([]);
});

it('answers a same-id winner as the replay, from the re-check and from the backstop (AC-72, AC-79)', function () {
    $actor = PayrollWorld::salaryManager();
    ['employee' => $employee, 'fixed' => $fixed] = soWorld();
    $body = PayrollOps::overrideBody($employee, $fixed, ['amount' => '5']);
    PayrollOps::setOverride($body, $actor);
    $before = soState();

    $once = soMissingRows(1, 0);
    app()->instance(SalaryOverrideRows::class, $once);

    expect(PayrollOps::setOverride($body, $actor)->replayed)->toBeTrue()
        ->and($once->latestLooks)->toBe(0);

    // Two misses, and the key's latest row unseen as it would be for a winner not yet committed: the insert collides.
    $twice = soMissingRows(2, 1);
    app()->instance(SalaryOverrideRows::class, $twice);

    expect(PayrollOps::setOverride($body, $actor)->replayed)->toBeTrue()
        ->and($twice->latestLooks)->toBe(1);

    app()->instance(SalaryOverrideRows::class, soMissingRows(2, 1));

    expect(PayrollOps::refusal(fn () => PayrollOps::setOverride([...$body, 'amount' => '6'], $actor)))
        ->toBe(['idempotency_conflict', 'override_id', []])
        ->and(soState())->toBe($before);
});

it('retries the whole transaction once on a revision collision, and lets a second collision out (AC-79, D-60)', function () {
    $actor = PayrollWorld::salaryManager();
    ['employee' => $employee, 'fixed' => $fixed] = soWorld();
    PayrollSeed::override($employee, $fixed, ['effective_from' => '2026-10-01']);

    $once = soMissingRows(0, 1);
    app()->instance(SalaryOverrideRows::class, $once);

    $result = PayrollOps::setOverride(PayrollOps::overrideBody($employee, $fixed, ['amount' => '7']), $actor);

    expect($result->view->revision)->toBe(2)
        ->and($once->latestLooks)->toBe(2)
        ->and(PayrollWorld::auditRows())->toHaveCount(1);

    $always = soMissingRows(0, 100);
    app()->instance(SalaryOverrideRows::class, $always);
    $before = soState();

    try {
        PayrollOps::setOverride(PayrollOps::overrideBody($employee, $fixed, ['amount' => '8']), $actor);
        $failure = null;
    } catch (UniqueConstraintViolationException $violation) {
        $failure = $violation;
    }

    expect($failure?->getBindings())->toBe([])
        ->and($always->latestLooks)->toBe(2)
        ->and(soState())->toBe($before);
});

it('does not retry a failure that is not a unique-key violation (AC-79, AC-80, D-60)', function (string $kind) {
    $actor = PayrollWorld::salaryManager();
    ['employee' => $employee, 'fixed' => $fixed] = soWorld();
    $driver = new PDOException('NOT NULL constraint failed');
    $driver->errorInfo = ['23000', 19, 'NOT NULL constraint failed'];
    $failure = new QueryException('tenant', 'insert into x', [], $driver);
    // The writer throws the sanitized class (a PDOException); the raw QueryException is what a catch of the wider
    // class would take.
    $thrown = $kind === 'sanitized' ? PayrollWriteFailed::from($failure, 'employee_salary_components', 'insert') : $failure;

    $writer = new class(app(TenantConnection::class), $thrown) extends SalaryOverrideWriter
    {
        public int $inserts = 0;

        public function __construct(TenantConnection $tenant, private readonly PDOException $failure)
        {
            parent::__construct($tenant);
        }

        public function insert(array $fields): void
        {
            $this->inserts++;

            throw $this->failure;
        }
    };
    app()->instance(SalaryOverrideWriter::class, $writer);
    $before = soState();

    expect(fn () => PayrollOps::setOverride(PayrollOps::overrideBody($employee, $fixed, ['amount' => '5']), $actor))->toThrow($thrown::class)
        ->and($writer->inserts)->toBe(1)
        ->and(soState())->toBe($before);
})->with(['sanitized', 'raw']);

it('leaves no row when the audit or a step after the insert fails (AC-74)', function () {
    $actor = PayrollWorld::salaryManager();
    ['employee' => $employee, 'fixed' => $fixed] = soWorld();
    $before = soState();
    $body = static fn (): array => PayrollOps::overrideBody($employee, $fixed, ['amount' => '5']);

    expect(fn () => PayrollWorld::withFailingAudit(fn () => PayrollOps::setOverride($body(), $actor)))
        ->toThrow(RuntimeException::class)
        ->and(soState())->toBe($before);

    app()->instance(SalaryOverrideWriter::class, new class(app(TenantConnection::class)) extends SalaryOverrideWriter
    {
        public function insert(array $fields): void
        {
            parent::insert($fields);

            throw new RuntimeException('after the insert');
        }
    });

    expect(fn () => PayrollOps::setOverride($body(), $actor))->toThrow(RuntimeException::class, 'after the insert')
        ->and(soState())->toBe($before);
});

it('locks both employees ascending, then the component, and only then reads plainly, in either id order (AC-79, AC-81)', function (string $actorId, string $subjectId) {
    $component = PayrollSeed::component('TRANSPORT');
    PayrollSeed::employee('so-order-actor', ['id' => $actorId]);
    PayrollSeed::employee('so-order-subject', ['id' => $subjectId]);
    PayrollSeed::registerPermissions();
    AccessSeed::assign($actorId, AccessSeed::role('so-order-role', ['payroll.salaries.manage']), null);

    $body = PayrollOps::overrideBody($subjectId, $component, ['amount' => '5']);
    $log = SalaryStatementLog::of(fn () => PayrollOps::setOverride($body, $actorId));
    $tags = array_column($log, 'tag');
    $begin = (int) array_search('BEGIN', $tags, true);
    $inside = array_slice($tags, $begin + 1);
    $expected = [
        'employees:update', 'employees:update', 'pay_components:shared', 'employee_salary_components', 'employees',
        'pay_components', 'employee_salary_components', 'insert employee_salary_components',
    ];

    // Before the transaction: the permission statements, then the replay look-up, and no lock or write.
    expect($tags[$begin - 1])->toBe('employee_salary_components')
        ->and(preg_grep('/:(update|shared)$|^(insert|update|delete) /', array_slice($tags, 0, $begin)))->toBe([])
        ->and(array_slice($inside, 0, count($expected)))->toBe($expected, implode(', ', $inside))
        ->and(preg_grep('/:(update|shared)$/', array_slice($inside, count($expected))))->toBe([])
        ->and($inside)->toContain('insert audit_logs')
        ->and($tags[count($tags) - 1])->toBe('COMMIT')
        ->and([$log[$begin + 1]['bindings'][0], $log[$begin + 2]['bindings'][0]])->toBe(['01AAAAAAAAAAAAAAAAAAAAAAAA', '01BBBBBBBBBBBBBBBBBBBBBBBB']);
})->with([
    'the subject below the actor' => ['01BBBBBBBBBBBBBBBBBBBBBBBB', '01AAAAAAAAAAAAAAAAAAAAAAAA'],
    'the subject above the actor' => ['01AAAAAAAAAAAAAAAAAAAAAAAA', '01BBBBBBBBBBBBBBBBBBBBBBBB'],
]);

it('issues the same number of statements with one prior row as with two hundred (AC-59)', function () {
    $actor = PayrollWorld::salaryManager();
    $component = PayrollSeed::component('TRANSPORT');
    $few = PayrollSeed::employee('so-few');
    $many = PayrollSeed::employee('so-many');
    PayrollSeed::override($few, $component);

    for ($revision = 1; $revision <= 200; $revision++) {
        PayrollSeed::override($many, $component, ['revision' => $revision]);
    }

    $counts = [];

    foreach ([$few, $many] as $employee) {
        $counts[] = count(PayrollWorld::capture(fn () => PayrollOps::setOverride(PayrollOps::overrideBody($employee, $component, ['amount' => '9']), $actor))['statements']);
    }

    fwrite(STDOUT, "\noverride statements with 1 and 200 prior rows: ".implode(' / ', $counts)."\n");

    expect($counts[0])->toBe($counts[1]);
});
